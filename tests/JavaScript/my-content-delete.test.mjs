import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { SourceTextModule, SyntheticModule, createContext } from 'node:vm';

const source = await readFile(new URL('../../assets/controllers/content/my_content_delete_controller.js', import.meta.url), 'utf8');

test('signs and submits a deletion request that names the published article kind', async () => {
    const eventId = 'a'.repeat(64);
    const pubkey = 'b'.repeat(64);
    const coordinate = `30023:${pubkey}:article`;
    let signed;
    let published;
    const context = createContext({
        console,
        window: {},
        async fetch(url, { body }) {
            assert.equal(url, '/api/settings/event/publish');
            published = JSON.parse(body).event;
            return { ok: true, json: async () => ({ success: true }) };
        },
    });
    const signer = {
        getPublicKey: async () => pubkey,
        async signEvent(event) {
            signed = JSON.parse(JSON.stringify(event));
            return { ...signed, id: 'c'.repeat(64), sig: 'd'.repeat(128) };
        },
    };
    const module = new SourceTextModule(source, { context });
    await module.link(specifier => specifier === '@hotwired/stimulus'
        ? new SourceTextModule('export class Controller {}', { context })
        : new SyntheticModule(['getSigner'], function () {
            this.setExport('getSigner', async () => signer);
        }, { context }));
    await module.evaluate();

    const controller = new module.namespace.default();
    Object.assign(controller, {
        trigger: { setAttribute() {}, removeAttribute() {}, querySelector: () => null },
        eventId, coordinate, articleTitle: 'Article',
        contentTemplateValue: 'Delete request for __TITLE__',
        publishUrlValue: '/api/settings/event/publish',
        dialogTarget: { close() {} },
        confirmTarget: {},
    });

    await controller.confirm({ preventDefault() {} });

    assert.equal(signed.kind, 5);
    assert.deepEqual(signed.tags, [['e', eventId], ['a', coordinate], ['k', '30023']]);
    assert.deepEqual(published.tags, signed.tags);
});
