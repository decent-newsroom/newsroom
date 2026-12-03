import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { SourceTextModule, createContext } from 'node:vm';
import test from 'node:test';

const source = await readFile(new URL('../../assets/controllers/editor/translation_helper_controller.js', import.meta.url), 'utf8');
const template = await readFile(new URL('../../templates/editor/translation_helper.html.twig', import.meta.url), 'utf8');

test('import shows the translated local lookup status and server error', async () => {
    let respond;
    const pending = new Promise((resolve) => { respond = resolve; });
    const context = createContext({ fetch: () => pending });
    const module = new SourceTextModule(source, { context });
    await module.link(async (specifier) => {
        const code = specifier === '@hotwired/stimulus'
            ? 'export class Controller {}'
            : 'export function getSigner() {}';
        const dependency = new SourceTextModule(code, { context });
        await dependency.link(() => {});
        return dependency;
    });
    await module.evaluate();
    const controller = new module.namespace.default();
    Object.assign(controller, {
        importInputTarget: { value: '30023:author:slug' },
        importButtonTarget: { disabled: false },
        statusTarget: { textContent: '', className: '' },
        hasStatusTarget: true,
        fetchUrlValue: '/api/translation/fetch-article',
        lookingLocallyValue: 'lokal suchen',
    });
    const importing = controller.importArticle();
    assert.equal(controller.statusTarget.textContent, 'lokal suchen');
    assert.equal(controller.importButtonTarget.disabled, true);
    respond({ ok: false, json: async () => ({ error: 'lokal nicht verfügbar' }) });
    await importing;
    assert.equal(controller.statusTarget.textContent, 'lokal nicht verfügbar');
    assert.equal(controller.importButtonTarget.disabled, false);
    assert.match(template, /data-editor--translation-helper-looking-locally-value="{{ 'translation_helper\.looking_locally'\|trans }}"/);
    assert.match(template, /{{ 'translation_helper\.description'\|trans }}/);
});
