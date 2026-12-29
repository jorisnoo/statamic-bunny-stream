import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { setImmediate } from 'node:timers/promises';
import { runInNewContext } from 'node:vm';
import { parse } from 'vue/compiler-sfc';

// Exercise the component's load event without mounting the Statamic control panel.
const source = readFileSync(new URL('../resources/js/components/MediaBrowser.vue', import.meta.url), 'utf8');
const script = parse(source).descriptor.script.content.replace(/^import .*$/gm, '').replace('export default', 'component =');

function browser(get) {
    const component = runInNewContext(script, {
        api: { get }, URLSearchParams, debounce: fn => fn,
        SpinnerIcon: {}, VideoCard: {}, VideoDetailStack: {}, Button: {}, Input: {},
    });
    return { ...component.data(), ...component.methods, bunnyEndpoint: 'https://example.test/videos' };
}

for (const count of [11, 21]) {
    test(`deleting the last of ${count} videos loads the previous page`, async () => {
        const pages = [];
        const videos = Array.from({ length: count }, (_, guid) => ({ guid }));
        const vm = browser(async url => {
            const params = new URL(url).searchParams;
            const page = Number(params.get('page'));
            pages.push(page);
            const end = page * 10;
            return { totalItems: videos.length, items: videos.slice(end - 10, end) };
        });
        const last = Math.ceil(count / 10);
        vm.onLoad({ page: last });
        await setImmediate();
        assert.equal(vm.result.items.length, 1);
        videos.pop();
        vm.onLoad();
        await setImmediate();
        assert.deepEqual(pages, [last, last, last - 1]);
        assert.equal(vm.page, last - 1);
        assert.equal(vm.maxPage, vm.page);
        assert.deepEqual(vm.result.items, videos.slice(-10));
        assert.equal(vm.loading, false);
    });
}

test('an empty library stays on page one', async () => {
    const vm = browser(async () => ({ totalItems: 0, items: [] }));
    vm.onLoad();
    await setImmediate();
    assert.equal(vm.page, 1);
    assert.equal(vm.request, 1);
    assert.equal(vm.result.totalItems, 0);
});

test('a newer search wins while the previous page reloads', async () => {
    let finish;
    const vm = browser(async url => {
        const params = new URL(url).searchParams;
        if (params.has('search')) return { totalItems: 1, items: [{ guid: 'match' }] };
        if (params.get('page') === '3') return { totalItems: 20, items: [] };
        return new Promise(resolve => { finish = resolve; });
    });
    vm.onLoad({ page: 3 });
    await setImmediate();
    assert.equal(vm.loading, true);
    vm.search = 'match';
    vm.onLoad({ page: 1 });
    await setImmediate();
    finish({ totalItems: 20, items: [{ guid: 'obsolete' }] });
    await setImmediate();
    assert.equal(vm.result.items[0].guid, 'match');
    assert.equal(vm.maxPage, 1);
});
