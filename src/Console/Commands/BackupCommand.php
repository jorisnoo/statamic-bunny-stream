<?php

namespace Noo\BunnyStream\Console\Commands;

use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\NoLock;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Noo\BunnyStream\BunnyClient;
use RuntimeException;
use Throwable;

class BackupCommand extends Command
{
    protected $signature = 'bunny-stream:backup
        {--force : Re-download all videos, even if they already exist on disk}
        {--cleanup : Remove local files for videos that no longer exist in Bunny Stream}';

    protected $description = 'Download all Bunny Stream videos to the configured backup disk';

    public function handle(BunnyClient $bunny): int
    {
        $diskName = config('statamic.bunny-stream.backup_disk');

        if (! $diskName) {
            $this->error('No backup disk configured. Set BUNNY_STREAM_BACKUP_DISK in your .env file.');

            return self::FAILURE;
        }

        if (! config("filesystems.disks.{$diskName}")) {
            $this->error("Disk '{$diskName}' is not configured in filesystems.disks.");

            return self::FAILURE;
        }

        // Cleanup and publication share the same directory, even across libraries.
        $lock = Cache::lock("bunny-stream:backup:{$diskName}", 86400);
        if ($lock instanceof ArrayLock || $lock instanceof NoLock || ! is_callable([$lock, 'isOwnedByCurrentProcess'])) {
            $this->error('Configure a Laravel cache with shared locks before backing up videos.');

            return self::FAILURE;
        }
        if (! $lock->get()) {
            $this->error("Another Bunny backup is running on disk '{$diskName}'.");

            return self::FAILURE;
        }

        try {
            return $this->backup($bunny, Storage::disk($diskName), $lock);
        } finally {
            $lock->release();
        }
    }

    private function backup(BunnyClient $bunny, $storage, Lock $lock): int
    {
        $videos = $this->fetchAllVideos($bunny);

        if ($videos === null) {
            return self::FAILURE;
        }

        // Finished videos only; 5 and 6 are failed uploads/encodes with nothing to download.
        $readyVideos = array_filter($videos, fn (array $video) => in_array((int) ($video['status'] ?? -1), [4, 8], true));

        $this->info(sprintf('Found %d videos (%d ready).', count($videos), count($readyVideos)));

        $downloaded = 0;
        $skipped = 0;
        $failed = 0;
        $force = $this->option('force');

        $bar = $this->output->createProgressBar(count($readyVideos));
        $bar->start();

        foreach ($readyVideos as $video) {
            $guid = $video['guid'];
            $base = "bunny-stream/{$guid}";

            try {
                if (! $force && $storage->exists("$base.mp4") && $storage->exists("$base.json")
                    && $storage->size("$base.mp4") > 0 && $storage->size("$base.json") > 0) {
                    $skipped++;
                } else {
                    $this->backupVideo($bunny, $storage, $video, $base, $lock);
                    $downloaded++;
                }
            } catch (Throwable $e) {
                $this->newLine();
                $this->warn("Failed to back up {$guid}: {$e->getMessage()}");
                Log::warning("Bunny backup failed for {$guid}: {$e->getMessage()}");

                $failed++;
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $cleaned = 0;

        if ($this->option('cleanup') && $failed === 0) {
            // Compare against every remote video, so backups of videos being re-encoded survive.
            try {
                $cleaned = $this->cleanup($storage, $videos, $lock);
            } catch (Throwable $e) {
                $this->error("Backup cleanup failed: {$e->getMessage()}");

                return self::FAILURE;
            }
        }

        $this->info(sprintf(
            'Backup complete: %d downloaded, %d skipped, %d failed%s.',
            $downloaded,
            $skipped,
            $failed,
            $this->option('cleanup') ? ", {$cleaned} cleaned up" : '',
        ));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function fetchAllVideos(BunnyClient $bunny): ?array
    {
        $videos = [];
        $total = null;
        $this->info('Fetching video list from Bunny Stream...');

        try {
            for ($page = 1; ; $page++) {
                $data = $bunny->videos(page: $page);
                $total ??= $data['totalItems'] ?? null;
                $items = $data['items'] ?? null;
                if (! is_int($total) || $total < 0 || ($data['totalItems'] ?? null) !== $total
                    || ! is_array($items) || ! array_is_list($items) || (! $items && $total > 0)) {
                    throw new RuntimeException('Incomplete or inconsistent video listing.');
                }

                foreach ($items as $video) {
                    $guid = $video['guid'] ?? null;
                    if (! is_string($guid) || ! preg_match('/^[a-zA-Z0-9_-]+$/D', $guid) || isset($videos[$guid])) {
                        throw new RuntimeException('Missing, invalid or repeated video ID.');
                    }
                    $videos[$guid] = $video;
                }
                if (count($videos) > $total) {
                    throw new RuntimeException('Video count exceeds the reported total.');
                }
                if (count($videos) === $total) {
                    return $videos;
                }
            }
        } catch (Throwable $e) {
            $this->error("Failed to fetch video list (page {$page}): {$e->getMessage()}");

            return null;
        }
    }

    private function backupVideo(BunnyClient $bunny, $storage, array $video, string $base, Lock $lock): void
    {
        $stage = $base.'.'.bin2hex(random_bytes(8));
        $tempPath = tempnam(sys_get_temp_dir(), 'bunny_backup_');
        if ($tempPath === false) {
            throw new RuntimeException('Cannot create a temporary download.');
        }

        $stream = null;
        try {
            $bunny->downloadSource($video['guid'], $tempPath, $video);
            clearstatcache(true, $tempPath);
            $size = filesize($tempPath);
            $stream = fopen($tempPath, 'rb');
            if (! $size || ! $stream || ! $storage->writeStream("$stage.mp4.new", $stream)
                || $storage->size("$stage.mp4.new") !== $size) {
                throw new RuntimeException('Incomplete media write.');
            }
            $metadata = $this->metadata($video);
            if (! $storage->put("$stage.json.new", $metadata) || $storage->size("$stage.json.new") !== strlen($metadata)) {
                throw new RuntimeException('Incomplete metadata write.');
            }

            $this->requireLock($lock);
            $this->publish($storage, $stage, $base);
        } catch (Throwable $error) {
            // A secondary cleanup error must not hide the failed download or write.
            try {
                $this->deleteTemporaryFiles($storage, ["$stage.mp4.new", "$stage.json.new"]);
            } catch (Throwable $cleanup) {
                $this->warn($cleanup->getMessage());
                Log::warning($cleanup->getMessage());
            }

            throw $error;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            @unlink($tempPath);
        }
    }

    private function requireLock(Lock $lock): void
    {
        if (! $lock->isOwnedByCurrentProcess()) {
            throw new RuntimeException('The backup lock expired. Run the backup again.');
        }
    }

    private function deleteTemporaryFiles($storage, array $paths): void
    {
        try {
            if ($storage->delete($paths)) {
                return;
            }
        } catch (Throwable $e) {
            throw new RuntimeException('Cannot remove temporary files '.implode(', ', $paths).': '.$e->getMessage(), 0, $e);
        }

        throw new RuntimeException('Cannot remove temporary files '.implode(', ', $paths));
    }

    private function publish($storage, string $stage, string $base): void
    {
        // Retire BOTH originals before publishing either replacement. Even a
        // process killed between moves leaves an incomplete pair that cannot be skipped.
        $previous = [];
        $attempted = [];
        try {
            foreach (['mp4', 'json'] as $ext) {
                $path = "$base.$ext";
                if ($storage->exists($path)) {
                    $old = "$stage.$ext.old";
                    if (! $storage->move($path, $old)) {
                        throw new RuntimeException("Cannot retain $path.");
                    }
                    $previous[$path] = $old;
                }
            }

            foreach (['mp4', 'json'] as $ext) {
                $path = "$base.$ext";
                $attempted[] = $path;
                if (! $storage->move("$stage.$ext.new", $path)) {
                    throw new RuntimeException("Cannot publish $path.");
                }
            }
        } catch (Throwable $error) {
            // Restore files already retired even when retirement itself failed.
            foreach (array_unique([...$attempted, ...array_keys($previous)]) as $path) {
                try {
                    $ok = isset($previous[$path])
                        ? $storage->move($previous[$path], $path)
                        : $storage->delete($path);
                    if (! $ok) {
                        throw new RuntimeException("Cannot restore $path.");
                    }
                } catch (Throwable $rollback) {
                    $this->error("Rollback failed for $path. Inspect $stage.*.old. {$rollback->getMessage()}");
                }
            }
            throw $error;
        }

        if ($previous) {
            $this->deleteTemporaryFiles($storage, array_values($previous));
        }
    }

    private function metadata(array $video): string
    {
        $metadata = [
            'guid' => $video['guid'],
            'title' => $video['title'] ?? null,
            'dateUploaded' => $video['dateUploaded'] ?? null,
            'storageSize' => $video['storageSize'] ?? null,
            'length' => $video['length'] ?? null,
            'width' => $video['width'] ?? null,
            'height' => $video['height'] ?? null,
            'status' => $video['status'] ?? null,
            'thumbnailFileName' => $video['thumbnailFileName'] ?? null,
        ];

        return json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function cleanup($storage, array $videos, Lock $lock): int
    {
        $files = $storage->files('bunny-stream');
        $cleaned = 0;

        foreach ($files as $file) {
            if (! str_ends_with($file, '.mp4')) {
                continue;
            }

            $guid = pathinfo($file, PATHINFO_FILENAME);

            if (isset($videos[$guid])) {
                continue;
            }

            $this->requireLock($lock);
            if (! $storage->delete(["bunny-stream/{$guid}.json", $file])) {
                throw new RuntimeException("Could not remove backup for $guid.");
            }
            $cleaned++;

            $this->line("Removed orphaned backup: {$guid}");
        }

        return $cleaned;
    }
}
