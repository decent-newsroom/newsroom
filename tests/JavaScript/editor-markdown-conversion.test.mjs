import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { SourceTextModule, createContext } from 'node:vm';
import test from 'node:test';

const context = createContext({});
const source = await readFile(new URL('../../assets/controllers/editor/conversion.js', import.meta.url), 'utf8');
const conversion = new SourceTextModule(source, { context });
await conversion.link(async () => {
    const delta = new SourceTextModule('export default class Delta { constructor(ops) { this.ops = ops; } }', { context });
    await delta.link(() => {});
    return delta;
});
await conversion.evaluate();
const { deltaToMarkdown, markdownToDelta } = conversion.namespace;

const publishingSource = await readFile(new URL('../../assets/controllers/publishing/quill_controller.js', import.meta.url), 'utf8');
const start = publishingSource.indexOf('function escapeUnderscoresInTeXForPosting');
const end = publishingSource.indexOf('// Make deltaToMarkdown globally available', start);
assert.ok(start >= 0 && end > start);
const publishing = new SourceTextModule(`${publishingSource.slice(start, end)}\nexport { deltaToMarkdown };`, { context });
await publishing.link(() => {});
await publishing.evaluate();

const delta = (ops) => ({ ops });
const line = (text, attributes) => [
    ...(text ? [{ insert: text }] : []),
    { insert: '\n', ...(attributes ? { attributes } : {}) },
];

for (const [name, convert] of [
    ['article editor', deltaToMarkdown],
    ['publishing editor', publishing.namespace.deltaToMarkdown],
]) {
    test(`${name} separates paragraphs and headings`, () => {
        const input = delta([
            ...line('First paragraph'),
            ...line('Second paragraph'),
            ...line('Heading', { header: 2 }),
            ...line('Another heading', { header: 3 }),
            ...line('Final paragraph'),
        ]);
        assert.equal(convert(input), 'First paragraph\n\nSecond paragraph\n\n## Heading\n\n### Another heading\n\nFinal paragraph');
    });

    test(`${name} separates headings from adjacent lists and quotes without splitting list items`, () => {
        const input = delta([
            ...line('One', { list: 'bullet' }),
            ...line('Two', { list: 'bullet' }),
            ...line('Heading', { header: 1 }),
            ...line('Quoted', { blockquote: true }),
            ...line('Next', { header: 2 }),
        ]);
        assert.equal(convert(input), '- One\n- Two\n\n# Heading\n\n> Quoted\n\n## Next');
    });
}

test('article editor preserves explicit empty paragraphs across repeated conversions', () => {
    const input = delta([
        ...line('First'),
        ...line(''),
        ...line('Heading', { header: 2 }),
        ...line('Last'),
    ]);
    const markdown = deltaToMarkdown(input);
    assert.equal(markdown, 'First\n\n\n## Heading\n\nLast');
    const restored = markdownToDelta(markdown);
    assert.deepEqual(JSON.parse(JSON.stringify(restored.ops)), input.ops);
    assert.equal(deltaToMarkdown(restored), markdown);
});

test('article editor keeps code blocks, lists and display math intact on round trip', () => {
    const input = delta([
        ...line('Before'),
        ...line('code', { 'code-block': true }),
        ...line('', { 'code-block': true }),
        ...line('more', { 'code-block': true }),
        ...line('Item', { list: 'bullet' }),
        ...line('Second', { list: 'bullet' }),
        { insert: { formula: 'x+y' } }, { insert: '\n' },
        ...line('After'),
    ]);
    const markdown = deltaToMarkdown(input);
    assert.equal(markdown, 'Before\n\n```\ncode\n\nmore\n```\n\n- Item\n- Second\n\n$$\nx+y\n$$\nAfter');
    const restored = markdownToDelta(markdown);
    assert.deepEqual(JSON.parse(JSON.stringify(restored.ops)), input.ops);
    assert.equal(deltaToMarkdown(restored), markdown);
});
