# Decent Newsroom documentation magazine

How can a magazine publish an article by another writer while preserving the original signature? Why might two readers see different versions of a correction? This collection follows a piece of writing from the author's desk to a reader's screen. Each article can be read on its own.

## Foundations

1. [What is Decent Newsroom?](Foundations/what-is-decent-newsroom.md) follows an essay into a reader's collection and a magazine.
2. [Publishing on an open protocol](Foundations/publishing-on-an-open-protocol.md) traces a manuscript through signing, local storage and distribution.
3. [Identity, authorship and digital signatures](Foundations/identity-authorship-and-digital-signatures.md) examines what a reader can establish about a byline.
4. [What is a relay?](Foundations/what-is-a-relay.md) explains why two searches for the same article can return different results.
5. [The anatomy of a Nostr article](Foundations/the-anatomy-of-a-nostr-article.md) uses a correction to distinguish a work from a particular revision.

## Writing

1. [Preparing a long-form article](Writing/preparing-a-long-form-article.md) takes a set of observations through the title, summary and final preview.
2. [References, citations and source material](Writing/references-citations-and-source-material.md) shows how to connect a claim to the passage that supports it.
3. [Drafts, revisions and publication history](Writing/drafts-revisions-and-publication-history.md) explains how to recover work, save a signed draft and correct a published article.

## Publishing

1. [Constructing a magazine](Publishing/constructing-a-magazine.md) follows a small publication through the wizard, from choosing categories to checking the signed result.
2. [Publishing the work of multiple authors](Publishing/publishing-the-work-of-multiple-authors.md) explains how to check each contribution, preserve credit and handle corrections.

## Future Work

- [Decent Newsroom engineering backlog](FutureWork/engineering-backlog.md) lists proposed software changes and the checks that would demonstrate each result.
- [Decent Newsroom editorial backlog](FutureWork/editorial-backlog.md) collects article assignments for Reading, Identity, Protocol, Architecture, Development and Contributing.

Use the task identifier in a pull request so reviewers can trace the proposal to the change. Check the box when the stated result has been verified. Keep task completion separate from the publication status of the backlog itself.

## Contributing

Readers can report an unclear passage in the [project issue tracker](https://github.com/decent-newsroom/newsroom/issues). Give the article title, quote the passage, explain where the account breaks down and include a public source or a reproducible observation when possible. A question from a first-time reader is useful evidence of a missing explanation.

For a correction, edit the existing Markdown file and its [catalogue entry](CATALOGUE.md) in one pull request. Describe the previous claim, what changed and how you checked it. Preserve credit for original work and identify the source of any reused material. The [project licence](../../LICENSE) covers the repository's documentation.

For a new piece, check the catalogue for overlap, then choose a section and follow the [editorial guide](STYLE.md). Add the article under `documentation/Magazine/<Section>/<slug>.md`, link it here and record its metadata in the catalogue. Reviewers should be able to check each important claim without reconstructing the author's research. Keep the detailed [feature reference](../INDEX.md#feature-reference) current when software changes.

## Preparing a Nostr edition

Git holds the editable text and review history. A maintainer signs the edition on Nostr. Merging a pull request leaves the published version unchanged.

1. Review the [catalogue](CATALOGUE.md) and compare the copy with the release readers can use. Keep unreleased changes in draft or mark the affected version explicitly. Confirm authorship and permission to publish.
2. For a first edition, open the article editor. Copy the first heading into the title field and the remaining Markdown into the body. Add the summary and topics from the catalogue. Preview the headings, links, lists and any code.
3. For a correction, open the existing article with the original signing identity. Keep its actual `d` tag and first publication date. A new article with the same title can receive a different identifier. Explain substantive corrections in the article so readers can understand what changed.
4. Sign and publish manually. Check the returned article address and confirm retrieval from a relay independently of the local save. Record the actual slug, public `naddr`, date and revision event ID in the catalogue when known. Retain the last confirmed edition while delivery is uncertain.
5. Add the article by its address to the appropriate magazine category. Update the magazine index when its selection or order changes. A reference to the same coordinate can follow a revised article.

See [Nostr publishing](../Guides/nostr-cms.md) for the event model and [getting started](../Guides/getting-started.md#for-publishers) for the magazine wizard.
