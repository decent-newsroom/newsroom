# Editorial catalogue

Use this page to prepare and maintain the [magazine](README.md). Only the linked manuscripts supply article text. Each record belongs to the section above it. The article heading supplies the title. Topics are suggested Nostr `t` tags.

## How to maintain a record

- **Draft** means the manuscript awaits editorial approval. **Reviewed** means the maintainer has approved this version for signing. **Published** requires a confirmed edition. **Requires revision** flags a published piece awaiting correction or republication.
- Keep the source filename stable. Use its stem as a proposed slug for a new piece. The [editor](../../assets/controllers/nostr/nostr_publish_controller.js) can append a random suffix. Record the actual signed `d` value after publication and preserve it on later edits.
- Record the public `naddr`, actual slug, first publication date and latest confirmed event ID in **Edition**. The address identifies the signing key, kind and slug. Keep the existing edition on record until a replacement is confirmed. Document pending delivery or release conditions separately.
- **Checked** dates refer to a source review of this checkout. They make no claim about a deployment. Update the date after checking the article and its examples against the linked evidence. Use the pull request to describe changes and unresolved questions.

## Foundations

### [What is Decent Newsroom?](Foundations/what-is-decent-newsroom.md)

- **Audience** — First-time readers, writers and magazine editors.
- **Summary** — A gardener, a writer and a magazine editor use the same essay in three different ways. Their choices illustrate how a publication can preserve the original author's signature.
- **Topics** — `decentnewsroom`, `nostr`, `magazines`, `curation`
- **Proposed slug** — `what-is-decent-newsroom`
- **Status** — Draft
- **Edition** — Unpublished
- **Checked** — 2026-12-17
- **Sources** — [Reader and writer workflows](../Guides/getting-started.md), [reading lists](../Newsroom/reading-lists.md), [publication indexes](../NKBIP/01.md), [wizard review](../../templates/magazine/magazine_review.html.twig) and [index signing](../../assets/controllers/nostr/nostr_index_sign_controller.js).

### [Publishing on an open protocol](Foundations/publishing-on-an-open-protocol.md)

- **Audience** — Writers and groups publishing public records.
- **Summary** — Follow a stream restoration report from the editor to a second reading application. The text, its distribution and the photographs each depend on different parts of the publishing process.
- **Topics** — `nostr`, `publishing`, `interoperability`, `preservation`
- **Proposed slug** — `publishing-on-an-open-protocol`
- **Status** — Draft
- **Edition** — Unpublished
- **Checked** — 2026-12-17
- **Sources** — [Long-form content](../NIP/23.md), [publishing and media retention](../Guides/nostr-cms.md), [local save and relay attempts](../../src/Controller/Editor/EditorController.php) and [editor result tests](../../tests/JavaScript/editor-publish.test.mjs).

### [Identity, authorship and digital signatures](Foundations/identity-authorship-and-digital-signatures.md)

- **Audience** — Readers evaluating a source and editors checking attribution.
- **Summary** — Two copies of a survey disagree about a date. A public key, a digital signature and a field notebook each answer a different question about the evidence.
- **Topics** — `nostr`, `identity`, `authorship`, `signatures`
- **Proposed slug** — `identity-authorship-and-digital-signatures`
- **Status** — Draft
- **Edition** — Unpublished
- **Checked** — 2026-12-17
- **Sources** — [Event IDs and signatures](../NIP/01.md#events-and-signatures), [public key encoding](../NIP/19.md#bare-keys-and-ids), [browser signers](../NIP/07.md), [remote signers](../NIP/46.md) and [Newsroom verification](../../src/Service/Nostr/NostrEventVerifier.php).

### [What is a relay?](Foundations/what-is-a-relay.md)

- **Audience** — Readers investigating a missing article and writers choosing relays.
- **Summary** — Two applications can find different articles by the same author. A closer look at subscriptions, relay lists and incomplete searches explains why.
- **Topics** — `nostr`, `relays`, `discovery`
- **Proposed slug** — `what-is-a-relay`
- **Status** — Draft
- **Edition** — Unpublished
- **Release dependency** — Author relay selection described in the version under development.
- **Checked** — 2026-12-17
- **Sources** — [Protocol messages and filters](../NIP/01.md), [relay list metadata](../NIP/65.md), [browser retrieval](../Reader/async-event-fetch.md), [fetch implementation](../../assets/controllers/content/event_fetch.js) and [relay selection tests](../../tests/JavaScript/event-fetch.test.mjs).

### [The anatomy of a Nostr article](Foundations/the-anatomy-of-a-nostr-article.md)

- **Audience** — Authors revising a work, editors and researchers citing it.
- **Summary** — A correction gives an article a new event ID. A magazine editor and a historian have different reasons to choose between the article's stable address and a specific revision.
- **Topics** — `nostr`, `nip23`, `markdown`, `citation`
- **Proposed slug** — `the-anatomy-of-a-nostr-article`
- **Status** — Draft
- **Edition** — Unpublished
- **Checked** — 2026-12-17
- **Sources** — [Article format and metadata](../NIP/23.md), [upstream NIP-23 draft deprecation](https://github.com/nostr-protocol/nips/blob/master/23.md), [addressable events and retention](../NIP/01.md), [shareable identifiers](../NIP/19.md#shareable-identifiers-with-extra-metadata) and [editor kind, slug and publication dates](../../assets/controllers/nostr/nostr_publish_controller.js).

## Writing

### [Preparing a long-form article](Writing/preparing-a-long-form-article.md)

- **Audience** — First-time authors and writers reporting observations.
- **Summary** — A nursery delivered 120 seedlings. Volunteers later counted 34 with fresh leaves. Follow the records into a title, a summary and a report that explains why those figures cannot give a survival rate.
- **Topics** — `writing`, `editing`, `sciencecommunication`, `decentnewsroom`
- **Proposed slug** — `preparing-a-long-form-article`
- **Status** — Draft
- **Edition** — Unpublished
- **Checked** — 2026-12-17
- **Sources** — [Editor modes and preview](../../templates/editor/layout.html.twig), [metadata fields](../../templates/editor/panels/_metadata.html.twig), [topic parsing](../../assets/controllers/nostr/nostr_publish_controller.js), [Markdown conversion tests](../../tests/JavaScript/editor-markdown-conversion.test.mjs) and [article format](../NIP/23.md). The planting records and counts are illustrative.

### [References, citations and source material](Writing/references-citations-and-source-material.md)

- **Audience** — Writers citing specifications, research records and other authors' work.
- **Summary** — A claim about a required title leads to a worked citation. Learn how to identify a specific revision, credit a photograph and add a reference URL to a Newsroom article.
- **Topics** — `citation`, `sources`, `attribution`, `nostr`
- **Proposed slug** — `references-citations-and-source-material`
- **Status** — Draft
- **Edition** — Unpublished
- **Checked** — 2026-12-17
- **Sources** — [NIP-23 metadata](https://github.com/nostr-protocol/nips/blob/master/23.md#metadata), [event identity and retention](../NIP/01.md), [Sources controls](../../templates/pages/_advanced_metadata.html.twig) and [reference tag construction](../../assets/controllers/nostr/nostr_publish_controller.js). The photograph and notebook credit are illustrative.

### [Drafts, revisions and publication history](Writing/drafts-revisions-and-publication-history.md)

- **Audience** — Authors recovering unfinished work or correcting an existing publication.
- **Summary** — An interrupted interview transcript and a misspelt name illustrate when to restore a recovery copy, what a signed draft sends to relays and how to keep a record of a correction.
- **Topics** — `writing`, `drafts`, `corrections`, `nostr`
- **Proposed slug** — `drafts-revisions-and-publication-history`
- **Status** — Draft
- **Edition** — Unpublished
- **Checked** — 2026-12-17
- **Sources** — [Recovery copies](../Editor/article-recovery.md), [recovery controls](../../assets/controllers/editor/recovery_controller.js), [recovery tests](../../tests/Unit/Controller/ArticleRecoveryControllerTest.php), [My Content](../Newsroom/my-content-page.md), [editor event construction](../../assets/controllers/nostr/nostr_publish_controller.js), [relay attempts](../../src/Controller/Editor/EditorController.php) and [editor result tests](../../tests/JavaScript/editor-publish.test.mjs). [Upstream NIP-23](https://github.com/nostr-protocol/nips/blob/master/23.md) deprecates the editor's draft kind. Recheck this distinction if draft handling changes.

## Publishing

### [Constructing a magazine](Publishing/constructing-a-magazine.md)

- **Audience** — Editors assembling a first magazine in Decent Newsroom.
- **Summary** — Arrange three gardening articles into two categories, check the references, sign the indexes and test the reader's route through the finished magazine.
- **Topics** — `publishing`, `magazines`, `curation`, `decentnewsroom`
- **Proposed slug** — `constructing-a-magazine`
- **Status** — Draft
- **Edition** — Unpublished
- **Checked** — 2026-12-17
- **Sources** — [Newsstand](../../templates/pages/newsstand.html.twig), [setup](../../templates/magazine/magazine_setup.html.twig), [categories](../../templates/magazine/magazine_categories.html.twig), [article fields](../../templates/magazine/magazine_articles.html.twig), [search and copy](../../assets/controllers/ui/article_search_controller.js), [review](../../templates/magazine/magazine_review.html.twig), [index signing and partial results](../../assets/controllers/nostr/nostr_index_sign_controller.js) and [NKBIP-01](../NKBIP/01.md).

### [Publishing the work of multiple authors](Publishing/publishing-the-work-of-multiple-authors.md)

- **Audience** — Editors working with independent contributors and shared publication accounts.
- **Summary** — Two street tree surveys share a title. An editor checks their authorship, records the revisions under review and works out who can correct a figure quoted in the magazine.
- **Topics** — `publishing`, `authorship`, `attribution`, `magazines`
- **Proposed slug** — `publishing-the-work-of-multiple-authors`
- **Status** — Draft
- **Edition** — Unpublished
- **Checked** — 2026-12-17
- **Sources** — [Article addresses](../NIP/19.md), [events and signatures](../NIP/01.md#events-and-signatures), [publication indexes](../NKBIP/01.md), [wizard reference handling](../../src/Controller/Newsroom/MagazineWizardController.php), [article preview tests](../../tests/Unit/Twig/MagazineReviewArticlePreviewTest.php) and [index signing](../../assets/controllers/nostr/nostr_index_sign_controller.js).

## Future Work

These are proposals. The status of each record describes the manuscript. The checkboxes inside it track individual tasks.

### [Decent Newsroom engineering backlog](FutureWork/engineering-backlog.md)

- **Audience** — Contributors, maintainers and operators choosing an engineering task.
- **Summary** — Proposals for reliable delivery, complete author profiles, draft compatibility, automated checks and simpler maintenance. Each task describes a way to verify the result.
- **Topics** — `decentnewsroom`, `opensource`, `development`, `testing`
- **Proposed slug** — `engineering-backlog`
- **Status** — Draft
- **Release dependency** — The targeted profile metadata fetch described in ENG-14 is in the version under development.
- **Edition** — Unpublished
- **Checked** — 2026-12-17
- **Sources** — [Project roadmap](../../ROADMAP.md) and the implementation references below. The review was static. Timing and concurrency questions require measurement.
  - **ENG-01–02** — [Transport middleware](../../src/Messenger/Middleware/IgnoreTransportExceptionMiddleware.php), [reaction publishing](../../src/Controller/Api/ReactionController.php) and [Unfold outbox](../../src/Unfold/SignedInteractionPublisher.php).
  - **ENG-03–05** — [Article queries](../../src/Repository/ArticleRepository.php), [profile views](../../src/Service/Cache/RedisViewStore.php), [editor events](../../assets/controllers/nostr/nostr_publish_controller.js), [upstream NIP-23](https://github.com/nostr-protocol/nips/blob/master/23.md) and [draft wraps](../NIP/37.md).
  - **ENG-06–08** — [Development checks](../Guides/development.md), [PHPUnit suites](../../phpunit.xml.dist), [JavaScript tests](../../tests/JavaScript/) and [profile invalidation](../../src/Service/ArticleEventProjector.php).
  - **ENG-09–11** — [Messenger settings](../../config/packages/messenger.yaml), [profile handler](../../src/MessageHandler/UpdateProfileProjectionHandler.php), [worker supervision](../../src/Command/RunWorkersCommand.php) and [Essayist tab loading](../../assets/controllers/content/home_tabs_controller.js).
  - **ENG-12–15** — [Key conversions](../../src/Service/Nostr/NostrKeyService.php), [home routes](../../src/Controller/Reader/HomeFeedController.php), [legacy tests](../../tests/Unit/Controller/HomeLocalFollowsTest.php), [author queries](../../src/Controller/AuthorController.php) and [magazine routes](../../src/Controller/DefaultController.php).
  - **ENG-16–17** — [Profile rebuilds](../../src/MessageHandler/RevalidateProfileCacheHandler.php), [local page reads](../Nostr/local-page-reads.md) and [architecture](../Guides/architecture.md).

### [Decent Newsroom editorial backlog](FutureWork/editorial-backlog.md)

- **Audience** — Writers, technical reviewers and first-time documentation contributors.
- **Summary** — Proposed articles follow a reader's questions through highlights, discovery, signing and hosting, then into the work of reporting an issue or correcting the documentation.
- **Topics** — `decentnewsroom`, `documentation`, `opensource`, `writing`
- **Proposed slug** — `editorial-backlog`
- **Status** — Draft
- **Edition** — Unpublished
- **Checked** — 2026-12-17
- **Sources** — [Reading lists](../Newsroom/reading-lists.md), [highlights](../Reader/highlights.md), [browser retrieval](../Reader/async-event-fetch.md), [remote signing](../Nostr/nip46-remote-signing.md), [setup](../../docs/SETUP.md), [development guide](../Guides/development.md) and [magazine contribution process](README.md#contributing).
