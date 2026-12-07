// assets/controllers/editor/conversion.js
//
// Canonical Delta <-> Markdown conversion for QuillJS.
//
// Canonical delta contract (enforced by markdownToDelta; assumed by deltaToMarkdown):
// - Newlines are standalone ops: { insert: '\n', attributes?: { ...blockAttrs } }
// - Block attrs live only on newline ops: header, blockquote, list, indent, code-block
// - Inline attrs live on text ops: bold, italic, strike, code, link
// - Text ops do not contain embedded '\n' (deltaToMarkdown tolerates splitting, but no block attrs from text ops)
//
// Markdown subset supported:
// - #..###### headings (ATX-style)
// - Setext-style headings (underlined with === for H1, --- for H2)
// - > blockquote (single-line)
// - ordered lists ("1. item") and bullet lists ("- item" or "* item") with indentation by leading spaces
// - fenced code blocks ```
// - inline: `code`, **bold**, *italic*, ~~strike~~, [label](url), ![alt](url)
//
// Underline intentionally unsupported.

import Delta from '../../vendor/quill-delta/quill-delta.index.js';

// ---------------------------
// Delta -> Markdown
// ---------------------------

export function deltaToMarkdown(delta, opts = {}) {
  const options = {
    strict: false, // if true, throw on non-canonical deltas
    fence: '```',
    orderedListStyle: 'increment', // 'one' | 'increment'
    embedToMarkdown: (embed) => {
      if (!embed || typeof embed !== 'object') return '';
      if (embed.formula) return `$${embed.formula}$`;
      if (embed.nostrMention) return `nostr:${embed.nostrMention.npub || ''}`;
      if (embed.imageAlt) return `![${embed.imageAlt.alt || ''}](${String(embed.imageAlt.src || '')})`;
      if (embed.image) return `![](${String(embed.image)})`;
      if (embed.video) return String(embed.video);
      if (embed.nostr) return String(embed.nostr);
      return '';
    },
    ...opts,
  };

  if (!delta || !Array.isArray(delta.ops)) return '';
  if (options.strict) assertCanonicalDelta(delta);

  let md = '';
  let line = '';

  // Block state
  let inCodeBlock = false;
  let inList = null; // 'ordered' | 'bullet' | null
  let listCounter = 1;

  const closeList = () => {
    if (inList) {
      md += '\n';
      inList = null;
      listCounter = 1;
    }
  };

  const openFence = () => {
    if (!inCodeBlock) {
      closeList();
      md += `${options.fence}\n`;
      inCodeBlock = true;
    }
  };

  const closeFence = () => {
    if (inCodeBlock) {
      md += `${options.fence}\n\n`;
      inCodeBlock = false;
    }
  };

  const escapeText = (s) => {
    // No escaping needed - markdown only interprets special chars in specific patterns
    // Our parser is smart enough to handle unpaired/mismatched chars literally
    return String(s);
  };

  const escapeLinkText = (s) => String(s);

  const escapeLinkUrl = (s) => String(s).replace(/\s/g, '%20');

  function renderInline(text, attrs = {}) {
    if (!text) return '';

    if (attrs.code) {
      // Only need to escape backticks inside inline code
      return `\`${String(text).replace(/`/g, '\\`')}\``;
    }

    let out = escapeText(text);

    if (attrs.link) {
      out = `[${escapeLinkText(out)}](${escapeLinkUrl(attrs.link)})`;
    }

    // Stable wrapper order
    if (attrs.strike) out = `~~${out}~~`;
    if (attrs.bold) out = `**${out}**`;
    if (attrs.italic) out = `*${out}*`;

    return out;
  }

  function flushLine(blockAttrs = {}) {
    const attrs = blockAttrs || {};

    // code-block line
    if (attrs['code-block']) {
      openFence();
      md += `${line}\n`; // raw content
      line = '';
      return;
    }

    // leaving code block?
    closeFence();

    // Display math promotion: if line is only `$…$` with optional whitespace, promote to $$…$$
    const displayMatch = line.match(/^\s*\$([^$]+)\$\s*$/);
    if (displayMatch && !attrs.header && !attrs.blockquote && !attrs.list) {
      // Check there's no other content (e.g. not inside a heading)
      closeList();
      md += `$$\n${displayMatch[1]}\n$$\n`;
      line = '';
      return;
    }

    const indent = Number.isFinite(attrs.indent) ? attrs.indent : 0;
    const indentPrefix = indent > 0 ? '  '.repeat(indent) : '';

    // list line
    if (attrs.list === 'ordered' || attrs.list === 'bullet') {
      const newType = attrs.list;

      if (inList && inList !== newType) md += '\n';
      if (!inList) listCounter = 1;

      inList = newType;

      const marker =
        newType === 'ordered'
          ? (options.orderedListStyle === 'increment' ? `${listCounter++}. ` : '1. ')
          : '- ';

      md += `${indentPrefix}${marker}${line}\n`;
      line = '';
      return;
    }

    // not list anymore
    closeList();

    // blockquote
    if (attrs.blockquote) {
      md += line.length ? `> ${line}\n` : '>\n';
      line = '';
      return;
    }

    // header
    if (attrs.header) {
      const level = clampInt(attrs.header, 1, 6);
      if (md && !md.endsWith('\n\n')) md += '\n';
      md += `${'#'.repeat(level)} ${line}\n\n`;
      line = '';
      return;
    }

    // normal / blank line
    if (!line.length) {
      md += '\n';
      return;
    }

    md += `${line}\n\n`;
    line = '';
  }

  for (const op of delta.ops) {
    // embed
    if (op.insert && typeof op.insert === 'object') {
      const embedMd = options.embedToMarkdown(op.insert);
      if (embedMd) line += embedMd;
      continue;
    }

    // newline (block attrs live here)
    if (op.insert === '\n') {
      flushLine(op.attributes || {});
      continue;
    }

    // text
    if (typeof op.insert === 'string') {
      // Tolerate embedded newlines (no block attrs here).
      if (op.insert.includes('\n')) {
        const parts = op.insert.split('\n');
        for (let p = 0; p < parts.length; p++) {
          if (parts[p]) line += inCodeBlock ? parts[p] : renderInline(parts[p], op.attributes || {});
          if (p < parts.length - 1) flushLine({});
        }
      } else {
        line += inCodeBlock ? op.insert : renderInline(op.insert, op.attributes || {});
      }
    }
  }

  // finalize
  if (line.length) {
    closeFence();
    closeList();
    md += `${line}\n`;
    line = '';
  }

  closeFence();
  closeList();

  md = md.replace(/\n{4,}/g, '\n\n\n');
  return md.replace(/[ \t]+\n/g, '\n').replace(/\s+$/, '');
}

function assertCanonicalDelta(delta) {
  const blockKeys = ['header', 'blockquote', 'list', 'indent', 'code-block'];

  for (const op of delta.ops) {
    if (op.insert && typeof op.insert === 'object') continue;

    if (typeof op.insert === 'string') {
      const isNewline = op.insert === '\n';

      if (!isNewline && op.insert.includes('\n')) {
        throw new Error('Non-canonical delta: text op contains embedded \\n');
      }

      if (!isNewline && op.attributes) {
        for (const k of blockKeys) {
          if (k in op.attributes) {
            throw new Error(`Non-canonical delta: block attr "${k}" found on text op`);
          }
        }
      }
    }
  }
}

// ---------------------------
// Markdown -> Delta (canonical)
// ---------------------------

export function markdownToDelta(md, opts = {}) {
  const options = {
    fence: '```',
    indentSize: 2, // leading spaces per list indent level
    mentionNames: {}, // npub → display name cache for mention blots
    ...opts,
  };

  if (!md) return new Delta([{ insert: '\n' }]);

  const lines = md.replace(/\r\n/g, '\n').split('\n');
  const ops = [];
  let inCodeBlock = false;
  let skipNextLine = false; // Track if we should skip the next line (underline)

  for (let lineIdx = 0; lineIdx < lines.length; lineIdx++) {
    const line = lines[lineIdx];

    // Skip lines that were already processed as underlines
    if (skipNextLine) {
      skipNextLine = false;
      continue;
    }

    // fence toggle
    if (line.trim().startsWith(options.fence)) {
      inCodeBlock = !inCodeBlock;
      continue;
    }

    // code-block content: canonical Quill style (attrs on newline per line)
    if (inCodeBlock) {
      if (line.length) ops.push({ insert: line });
      ops.push({ insert: '\n', attributes: { 'code-block': true } });
      continue;
    }

    // blank line
    if (line.trim() === '') {
      // One blank line separates Markdown blocks rather than creating an empty Quill paragraph.
      if (lineIdx > 0 && lines[lineIdx - 1].trim() !== '') continue;
      ops.push({ insert: '\n' });
      continue;
    }

    // Display math: single-line $$…$$
    const displayMathSingle = line.match(/^\s*\$\$(.+)\$\$\s*$/);
    if (displayMathSingle) {
      ops.push({ insert: { formula: displayMathSingle[1].trim() } });
      ops.push({ insert: '\n' });
      continue;
    }

    // Display math: multi-line $$ opener
    if (line.trim() === '$$') {
      let mathContent = '';
      lineIdx++;
      while (lineIdx < lines.length && lines[lineIdx].trim() !== '$$') {
        mathContent += (mathContent ? '\n' : '') + lines[lineIdx];
        lineIdx++;
      }
      // lineIdx now points at closing $$ (or end of input)
      ops.push({ insert: { formula: mathContent.trim() } });
      ops.push({ insert: '\n' });
      continue;
    }

    // Display math: \[…\] on a single line
    const displayMathBracket = line.match(/^\s*\\\[(.+)\\]\s*$/);
    if (displayMathBracket) {
      ops.push({ insert: { formula: displayMathBracket[1].trim() } });
      ops.push({ insert: '\n' });
      continue;
    }

    // Check for setext-style headers (underlined with === or ---)
    // Look ahead to see if the next line is an underline
    const nextLine = lineIdx + 1 < lines.length ? lines[lineIdx + 1] : null;
    if (nextLine && !inCodeBlock) {
      const isH1Underline = /^=+\s*$/.test(nextLine.trim());
      const isH2Underline = /^-+\s*$/.test(nextLine.trim());

      if (isH1Underline || isH2Underline) {
        const level = isH1Underline ? 1 : 2;
        const content = line.trim();
        ops.push(...inlineMarkdownToOps(content, options.mentionNames));
        ops.push({ insert: '\n', attributes: { header: level } });
        skipNextLine = true; // Skip the underline on the next iteration
        continue;
      }
    }

    // header (ATX-style: # ## ### etc.)
    const headerMatch = line.match(/^(#{1,6})\s+(.*)$/);
    if (headerMatch) {
      const level = headerMatch[1].length;
      const content = headerMatch[2] ?? '';
      ops.push(...inlineMarkdownToOps(content, options.mentionNames));
      ops.push({ insert: '\n', attributes: { header: level } });
      continue;
    }

    // blockquote
    const quoteMatch = line.match(/^>\s?(.*)$/);
    if (quoteMatch) {
      const content = quoteMatch[1] ?? '';
      ops.push(...inlineMarkdownToOps(content, options.mentionNames));
      ops.push({ insert: '\n', attributes: { blockquote: true } });
      continue;
    }

    // list indent by leading spaces (tabs treated as 4 spaces)
    const leadingSpaces = (line.match(/^(\s*)/)?.[1] ?? '').replace(/\t/g, '    ').length;
    const indent = Math.floor(leadingSpaces / options.indentSize);
    const trimmed = line.trimStart();

    // ordered list
    const olMatch = trimmed.match(/^\d+\.\s+(.*)$/);
    if (olMatch) {
      const content = olMatch[1] ?? '';
      ops.push(...inlineMarkdownToOps(content, options.mentionNames));
      ops.push({ insert: '\n', attributes: { list: 'ordered', ...(indent ? { indent } : {}) } });
      continue;
    }

    // bullet list
    const ulMatch = trimmed.match(/^[-*]\s+(.*)$/);
    if (ulMatch) {
      const content = ulMatch[1] ?? '';
      ops.push(...inlineMarkdownToOps(content, options.mentionNames));
      ops.push({ insert: '\n', attributes: { list: 'bullet', ...(indent ? { indent } : {}) } });
      continue;
    }

    // paragraph
    ops.push(...inlineMarkdownToOps(line, options.mentionNames));
    ops.push({ insert: '\n' });
  }

  // ensure trailing newline
  if (ops.length === 0 || ops[ops.length - 1].insert !== '\n') {
    ops.push({ insert: '\n' });
  }

  return new Delta(ops);
}

// ---------------------------
// Inline markdown parsing (subset)
// ---------------------------

function inlineMarkdownToOps(text, mentionNames) {
  const ops = [];
  let i = 0;
  const names = mentionNames || {};
  const maxIterations = (text?.length || 0) * 4 + 100;
  let iterations = 0;

  const pushText = (t) => { if (t) ops.push({ insert: t }); };

  while (i < text.length) {
    iterations += 1;
    if (iterations > maxIterations) {
      // Safety valve: avoid pathological parser loops from freezing the UI.
      pushText(text.slice(i));
      break;
    }
    const startIndex = i;

    // nostr mention: nostr:npub1...
    if (text.startsWith('nostr:', i)) {
      const NOSTR_RE = /^nostr:(npub1[a-z0-9]+)/i;
      const m = text.slice(i).match(NOSTR_RE);
      if (m) {
        const npub = m[1];
        // Look up cached name first, fall back to truncated npub
        const cachedName = names[npub];
        const displayName = cachedName || (npub.slice(0, 9) + '…' + npub.slice(-4));
        ops.push({ insert: { nostrMention: { npub, name: displayName } } });
        i += m[0].length;
        continue;
      }
      // Not an npub — consume the whole nostr:token as plain text
      const tokenMatch = text.slice(i).match(/^nostr:\S+/);
      if (tokenMatch) {
        pushText(tokenMatch[0]); i += tokenMatch[0].length; continue;
      }
      pushText('nostr:'); i += 6; continue;
    }

    // inline math: \(…\)
    if (text[i] === '\\' && text[i + 1] === '(') {
      const closeIdx = text.indexOf('\\)', i + 2);
      if (closeIdx !== -1) {
        const tex = text.slice(i + 2, closeIdx);
        if (tex) ops.push({ insert: { formula: tex } });
        i = closeIdx + 2;
        continue;
      }
    }

    // inline math: $…$ (not $$, not currency)
    if (text[i] === '$' && text[i + 1] !== '$') {
      const end = text.indexOf('$', i + 1);
      if (end !== -1 && end > i + 1) {
        const tex = text.slice(i + 1, end);
        // TeX whitespace rule: no leading/trailing space
        if (tex[0] !== ' ' && tex[tex.length - 1] !== ' ' && !/^\s*[\d.,]+\s*$/.test(tex)) {
          ops.push({ insert: { formula: tex } });
          i = end + 1;
          continue;
        }
      }
      pushText('$'); i += 1; continue;
    }

    // backslash escape: \` \\ \* \[ \! \~ → emit the literal character
    // This must come before the inline-code check so that \`nostr:...\`
    // is not mis-parsed as a code span that starts at the backslash.
    if (text[i] === '\\' && i + 1 < text.length) {
      const escaped = text[i + 1];
      if (escaped === '`' || escaped === '\\' || escaped === '*' || escaped === '[' || escaped === '!' || escaped === '~') {
        pushText(escaped);
        i += 2;
        continue;
      }
      // Unrecognised escape or lone backslash — emit the backslash literally.
      pushText('\\');
      i += 1;
      continue;
    }

    // inline code: `...`
    if (text[i] === '`') {
      const end = text.indexOf('`', i + 1);
      if (end !== -1) {
        const content = text.slice(i + 1, end);
        if (content) ops.push({ insert: content, attributes: { code: true } });
        i = end + 1;
        continue;
      }
      pushText('`'); i += 1; continue;
    }

    // image: ![alt](url)
    if (text[i] === '!' && text[i + 1] === '[') {
      const closeBracket = text.indexOf(']', i + 2);
      if (closeBracket !== -1 && text[closeBracket + 1] === '(') {
        const closeParen = text.indexOf(')', closeBracket + 2);
        if (closeParen !== -1) {
          const alt = text.slice(i + 2, closeBracket);
          const src = text.slice(closeBracket + 2, closeParen).replace(/%20/g, ' ');
          if (src) ops.push({ insert: { imageAlt: { src, alt: alt || '' } } });
          i = closeParen + 1;
          continue;
        }
      }
      pushText('!'); i += 1; continue;
    }

    // standalone '!' (not followed by '[') — consume as text
    if (text[i] === '!') {
      pushText('!'); i += 1; continue;
    }

    // link: [label](url)
    if (text[i] === '[') {
      const closeBracket = text.indexOf(']', i + 1);
      if (closeBracket !== -1 && text[closeBracket + 1] === '(') {
        const closeParen = text.indexOf(')', closeBracket + 2);
        if (closeParen !== -1) {
          const label = text.slice(i + 1, closeBracket);
          const url = text.slice(closeBracket + 2, closeParen).replace(/%20/g, ' ');
          if (label) ops.push({ insert: label, attributes: { link: url } });
          i = closeParen + 1;
          continue;
        }
      }
      pushText('['); i += 1; continue;
    }

    // bold: **...**
    if (text.startsWith('**', i)) {
      const end = text.indexOf('**', i + 2);
      if (end !== -1) {
        const content = text.slice(i + 2, end);
        if (content) ops.push({ insert: content, attributes: { bold: true } });
        i = end + 2;
        continue;
      }
      pushText('*'); i += 1; continue;
    }

    // strike: ~~...~~
    if (text.startsWith('~~', i)) {
      const end = text.indexOf('~~', i + 2);
      if (end !== -1) {
        const content = text.slice(i + 2, end);
        if (content) ops.push({ insert: content, attributes: { strike: true } });
        i = end + 2;
        continue;
      }
      pushText('~'); i += 1; continue;
    }

    // italic: *...*
    if (text[i] === '*') {
      const end = text.indexOf('*', i + 1);
      if (end !== -1) {
        const content = text.slice(i + 1, end);
        if (content) ops.push({ insert: content, attributes: { italic: true } });
        i = end + 1;
        continue;
      }
      pushText('*'); i += 1; continue;
    }

    // plain run
    const next = nextSpecialIndex(text, i);
    pushText(text.slice(i, next));
    i = next;

    // Defensive forward-progress guard for unexpected parser states.
    if (i === startIndex) {
      pushText(text[i]);
      i += 1;
    }
  }

  return ops;
}

function nextSpecialIndex(text, start) {
  const specials = ['`', '[', '!', '*', '~', '$', '\\'];
  let min = text.length;
  for (const ch of specials) {
    const idx = text.indexOf(ch, start);
    if (idx !== -1 && idx < min) min = idx;
  }
  // Also stop before nostr: mentions
  const nostrIdx = text.indexOf('nostr:', start);
  if (nostrIdx !== -1 && nostrIdx < min) min = nostrIdx;
  return min;
}

function clampInt(value, min, max) {
  const n = Number(value);
  if (!Number.isFinite(n)) return min;
  return Math.min(max, Math.max(min, Math.trunc(n)));
}
