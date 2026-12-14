import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { createContext, SourceTextModule } from 'node:vm';

const author = 'a'.repeat(64);
const highlightId = 'b'.repeat(64);
const relay = 'wss://relay.example.test';
const coordinate = `30023:${author}:article`;

async function controller(filename, context) {
    const url = new URL(`../../assets/controllers/ui/${filename}_controller.js`, import.meta.url);
    const module = new SourceTextModule(await readFile(url, 'utf8'), { context });
    await module.link(specifier => new SourceTextModule(specifier === '@hotwired/stimulus'
        ? 'export class Controller {}'
        : 'export const getSigner = async () => globalThis.signer;', { context }));
    await module.evaluate();
    return new module.namespace.default();
}

for (const kind of [30023, 9802, 20, 21, 22, 34235, 34236]) {
    test(`shared toolbar signs and bookmarks kind ${kind} using the rendered identity`, async () => {
        const published = [];
        const context = createContext({
            window: {},
            signer: { getPublicKey: async () => author, signEvent: async event => event },
        });
        const social = await controller('article_social_actions', context);
        const bookmark = await controller('card_bookmark', context);
        const exact = kind !== 30023;
        const target = exact
            ? { hasEventIdValue: true, eventIdValue: highlightId, relayHintValue: relay, articleKindValue: kind }
            : { hasEventIdValue: false, coordinateValue: coordinate, articleKindValue: 30023 };
        if (kind === 34235 || kind === 34236) {
            target.coordinateValue = `${kind}:${author}:film`;
            target.hasCoordinateValue = true;
        }
        Object.assign(social, target, {
            authorPubkeyValue: author,
            hasReactionPublishUrlValue: true,
            postJSON: async (_url, { event }) => { published.push(event); return { count: 1 }; },
        });
        Object.assign(bookmark, target);
        const click = { preventDefault() {} };
        await social.publishLike(click);
        await social.publishRepost(click);
        assert.deepEqual(published.map(event => event.kind), exact ? [7, 16] : [7]);
        const ref = exact ? ['e', highlightId, relay, author] : ['a', coordinate];
        const tags = [ref, ['p', author], ['k', String(kind)]];
        if (target.hasCoordinateValue) tags.push(['a', target.coordinateValue, relay]);
        for (const event of published) {
            assert.deepEqual(Array.from(event.tags, tag => Array.from(tag)), tags);
        }
        assert.deepEqual([bookmark.referenceType, bookmark.referenceValue], ref.slice(0, 2));
    });
}
