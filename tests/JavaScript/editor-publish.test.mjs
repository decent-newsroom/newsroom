import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { createContext, SourceTextModule } from 'node:vm';

const articleUrl = '/p/npub1author/d/article';
const savedMessage = 'Saved locally. Relay acceptance could not be confirmed.';
const dependencies = {
    '@hotwired/stimulus': 'export class Controller {}',
    codemirror: 'export const EditorView = null, basicSetup = null;',
    '@codemirror/lang-json': 'export const json = null;',
    '../../typescript/nostr-utils.ts': 'export const npubToHex = null, extractNostrTags = null, decodeNip19 = null;',
    './signer_manager.js': `
        export const getSigner = async () => window.nostr;
        export const getRemoteSignerSession = () => null;
        export const resendPendingRelayAuthChallenges = async () => {};
    `,
    '../nostr/signer_manager.js': 'export const getSigner = async () => window.nostr;',
};

async function publish(controllerPath, result, run) {
    const source = await readFile(new URL(`../../assets/controllers/${controllerPath}`, import.meta.url), 'utf8');
    const location = { href: '/editor' };
    const timers = [];
    const messages = [];
    const context = createContext({
        Event,
        window: { location, nostr: { getPublicKey: async () => 'author', signEvent: async (event) => event } },
        fetch: async () => ({ ok: true, json: async () => result }),
        setTimeout: (callback) => timers.push(callback),
    });
    const module = new SourceTextModule(source, { context });
    await module.link((specifier) => new SourceTextModule(dependencies[specifier], { context }));
    await module.evaluate();

    const controller = Object.assign(new module.namespace.default(), {
        element: {
            dataset: { nostrNostrSingleSignPublishUrlValue: '/api/article/publish' },
            querySelector: () => null,
        },
        targets: { has: () => false },
        publishUrlValue: '/api/article/publish',
        showStatus() {},
        showSuccess: (message) => messages.push(message),
        showError: (message) => assert.fail(message),
        displayRelayResults: () => assert.fail('Displayed unverified relay results'),
    });
    await run(controller);
    for (const callback of timers) callback();
    return { messages, url: location.href };
}

const runExtension = (controller) => Object.assign(controller, {
    publishButtonTarget: { disabled: false },
    collectFormData: () => ({}),
    createNostrEvent: async () => ({}),
}).publish();
const runRemoteSigner = (controller) => controller.signAndPublishEvent({ content: 'Article' });
const runTranslation = (controller) => Object.assign(controller, {
    originalEvent: {},
    publishButtonTarget: { disabled: false },
    translationLanguageTarget: { value: 'en' },
    translationSlugTarget: { value: 'article' },
    buildTranslationEvent: () => ({}),
}).publish();

const locallySaved = {
    localCommit: true,
    relayConfirmationUnverified: true,
    message: savedMessage,
    relayResults: [{ success: false }],
};

for (const [flow, controllerPath, run] of [
    ['browser signer', 'nostr/nostr_publish_controller.js', runExtension],
    ['remote signer handoff', 'nostr/nostr_single_sign_controller.js', runRemoteSigner],
    ['translation helper', 'editor/translation_helper_controller.js', runTranslation],
]) {
    test(`${flow} opens the locally saved article with relay acceptance unverified`, async () => {
        const result = await publish(controllerPath, { ...locallySaved, isDraft: false, redirectUrl: articleUrl }, run);
        assert.deepEqual(result, { messages: [savedMessage], url: articleUrl });
    });

    if (flow !== 'translation helper') {
        test(`${flow} stays in the editor after a draft save`, async () => {
            const result = await publish(controllerPath, { ...locallySaved, isDraft: true, redirectUrl: null }, run);
            assert.deepEqual(result, { messages: [savedMessage], url: '/editor' });
        });
    }
}
