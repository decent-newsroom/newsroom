# Writing for the documentation magazine

Write for a curious reader who can follow a careful argument and may be encountering Nostr for the first time. Aim for the precision of an introductory science textbook and the economy of a well-edited field report. Give readers enough evidence to decide how far a conclusion holds.

## Choose a question and a form

| Form | What the reader should gain | A useful way to begin |
|---|---|---|
| Tutorial | A first successful attempt | Name the result, prerequisites and a way to recognise success. |
| Practical guide | A decision or a remedy | Describe a symptom and the observations that distinguish its possible causes. |
| Explanation | A working model | Follow a concrete example through the mechanism that explains it. |
| Reference | An answer that can be looked up | State the scope, terms, units and exceptions. |
| Development essay | An account of a project decision | Identify the constraint, evidence, alternatives considered and consequences. |

Let the subject determine the length. A reader arriving from a Nostr link should understand the opening without having read the rest of the series. End when the reader can apply the idea.

## Vocabulary and voice

Use precise verbs and name the actor. An author signs, a client requests, a relay accepts, and an instance indexes. Each verb describes a different observation. Use *Decent Newsroom* for the application, *instance* for one deployment and *Nostr* for the protocol. Introduce a specialist term beside the thing it describes. A relay, for example, is a server that receives and supplies signed events.

Keep technical terms stable across articles. Distinguish an article's **coordinate**, which identifies a work across revisions, from an **event ID**, which identifies a particular signed revision. Use the interface's exact wording when a reader has to locate a control. Explain an abbreviation when it first matters.

Prefer connected paragraphs with one line of argument. Use headings that tell a reader what the next passage explains. Use numbered steps for an ordered procedure and lists for genuinely parallel items. Avoid promotional claims, inflated adjectives, rhetorical oppositions, canned introductions and repeated summaries. Preserve an author's distinctive phrasing when it remains clear and accurate.

## Evidence and uncertainty

Separate what a specification defines, what this version of Newsroom implements and what an individual operator can choose. Name the relevant specification and explain its consequence in ordinary language. Check behaviour against current source and tests. The top changelog version is in development. Confirm the release before claiming that a change is live.

Consider the sentence “The article is now available everywhere.” A useful replacement reports a bounded observation.

> The editor saved the article on this instance. A second client retrieved the same event from one relay. We have no observations from the other relays.

This example is hypothetical. In a report, identify the software version, conditions and method behind an observation. Give units and a comparison point for measurements. Label estimates, hypotheses and illustrative data. Explain what evidence would distinguish plausible causes. Avoid attributing a delay to indexing when the only observation is an empty search result.

Cite primary sources near claims that depend on them. Give enough detail to locate the relevant passage. Use a public link or a named specification and section in the article. Keep repository paths, review notes and supporting tests in the catalogue. Credit quotations, data and illustrations. Remove private account details, unpublished correspondence and credentials from examples.

## Markdown for publication

- Use one `#` title, followed by the opening paragraph. Use `##` and `###` for sections. Keep each paragraph on one source line, with a blank line between paragraphs.
- Prefer plain Markdown that remains legible as text. Use descriptive link text and meaningful image descriptions. Avoid raw HTML, embedded application components, relative file links and layout-dependent tables in article bodies.
- Keep front matter, proposed tags, status and editorial instructions in the [catalogue](CATALOGUE.md). For Nostr references, use verified public identifiers. A fabricated address can misdirect a reader.
- Check examples, proper names, links and release scope before review. Read the body without the title or any surrounding repository context. For a correction, preserve the original source path and public address.

The [NIP-23 reference](../NIP/23.md) describes the long-form event format. The [magazine guide](README.md#preparing-a-nostr-edition) covers the handoff to the maintainer.
