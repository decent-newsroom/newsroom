import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { SourceTextModule, SyntheticModule, createContext } from 'node:vm';

const source = await readFile(new URL('../../assets/controllers/content/reading_nook_tabs_controller.js', import.meta.url), 'utf8');

async function fixture() {
    const urls = [];
    const context = createContext({ URL, history: { state: {}, replaceState: (_state, _title, url) => urls.push(url.href) } });
    const module = new SourceTextModule(source, { context });
    await module.link(() => new SyntheticModule(['Controller'], function () {
        this.setExport('Controller', class {});
    }, { context }));
    await module.evaluate();
    const panel = { childNodes: [{ title: 'All page 2' }], append(fragment) {
        this.childNodes.push(...fragment.nodes);
        fragment.nodes = [];
    } };
    const snapshot = (section, page, nodes) => ({
        dataset: { section, page },
        content: { nodes, append(...children) { this.nodes.push(...children); panel.childNodes = []; } },
    });
    const tab = section => ({
        dataset: { section }, href: `https://newsroom.test/reading-nook?section=${section}&q=story`,
        setAttribute(name, value) { this[name] = value; }, removeAttribute(name) { delete this[name]; },
    });
    const all = tab('all'), bookmarks = tab('bookmarks');
    const controller = new module.namespace.default();
    Object.assign(controller, {
        sectionValue: 'all', pageValue: 2, panelTarget: panel, sectionTarget: { value: 'all' },
        snapshotTargets: [snapshot('all', '2', []), snapshot('bookmarks', '1', [{ title: 'Bookmark page 1' }])],
        tabTargets: [all, bookmarks], filterLinkTargets: [{ href: 'https://newsroom.test/reading-nook?section=all&tag=nostr' }],
    });
    const click = (target, modifiers = {}) => {
        let prevented = false;
        controller.switch({ button: 0, currentTarget: target, preventDefault() { prevented = true; }, ...modifiers });
        return prevented;
    };
    return { controller, panel, urls, all, bookmarks, click };
}

test('switches from the known inventory without requests and restores the previous page', async () => {
    const f = await fixture();
    assert.equal(f.click(f.bookmarks), true);
    assert.equal(f.panel.childNodes[0].title, 'Bookmark page 1');
    assert.equal(f.controller.sectionTarget.value, 'bookmarks');
    assert.equal(f.bookmarks['aria-current'], 'page');
    assert.match(f.controller.filterLinkTargets[0].href, /section=bookmarks/);
    assert.equal(f.click(f.all), true);
    assert.equal(f.panel.childNodes[0].title, 'All page 2');
    assert.match(f.urls[1], /page=2/);
    assert.match(f.urls[1], /q=story/);
});

test('modified clicks and unavailable snapshots retain ordinary navigation', async () => {
    const f = await fixture();
    assert.equal(f.click(f.bookmarks, { ctrlKey: true }), false);
    f.controller.snapshotTargets = [];
    assert.equal(f.click(f.bookmarks), false);
    assert.equal(f.panel.childNodes[0].title, 'All page 2');
});
