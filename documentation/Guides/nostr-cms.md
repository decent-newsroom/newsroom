# Nostr publishing in Decent Newsroom

A single publication can involve several independent records. The writer signs an article, the editor signs an index of references, and a Newsroom instance maintains local records for reading and search. For a worked example, see [Managing a publication on Nostr](../Magazine/Foundations/nostr-cms.md).

## Identity and signatures

A [browser signer](../NIP/07.md) or [remote signer](../NIP/46.md) signs the event. The [publish endpoint](../../src/Controller/Editor/EditorController.php) checks whether the actor may submit it and verifies the signature. A valid signature connects the event to a public key. Assessing the byline and the article's claims requires additional evidence.

[NIP-01](../NIP/01.md#events-and-signatures) defines the event ID as the SHA-256 hash of the prescribed UTF-8 JSON serialisation of this array.

```text
[0, pubkey, created_at, kind, tags, content]
```

The signature covers that ID. A verifier must calculate the ID from those fields in order. Serialising an event object with the signature removed gives a different input.

## Content types and revisions

| Record | Kind | How Newsroom uses it |
|---|---|---|
| Profile | `0` | [Account metadata](../NIP/01.md) such as the display name |
| Long-form article | `30023` | [Markdown body and metadata](../NIP/23.md) |
| Legacy long-form draft | `30024` | Current [editor draft path](../../assets/controllers/nostr/nostr_publish_controller.js) |
| Publication index | `30040` | [Magazine, category or reading list](../NKBIP/01.md) |
| Publication content | `30041` | Content such as a chapter |
| Highlight | `9802` | [Passage and source reference](../NIP/84.md) |
| Comment | `1111` | [Discussion and replies](../NIP/22.md) |
| Relay list | `10002` | [Advertised read and write relays](../NIP/65.md) |
| Deletion request | `5` | [References an author asks relays to remove](../NIP/09.md) |

A coordinate such as `30023:<author-pubkey>:<d-tag>` identifies an article across revisions. Preserve all three parts for an update. The editor can append a random suffix to a new slug. Record the signed value, even if the proposed slug in the editorial catalogue differs. The `published_at` tag records first publication when supplied. Each revision has its own event ID and a `created_at` timestamp.

The [upstream NIP-23](https://github.com/nostr-protocol/nips/blob/master/23.md) deprecates kind `30024` in favour of [NIP-37 draft wraps](../NIP/37.md). The Newsroom editor still puts the manuscript in a kind `30024` event without encrypting it. Owner-only access to the local draft page cannot limit access to copies sent to relays. [Recovery copies](../Editor/article-recovery.md) are unsigned snapshots outside this publishing path.

## Publishing and reading

1. The editor prepares the content and tags, then requests a signature.
2. Newsroom checks the signed event and persists the article locally. The server attempts relay distribution separately, normally using the author's write relays and the instance relay. Essayist settings can change these destinations.
3. The editor's successful response can carry both `localCommit: true` and `relayConfirmationUnverified: true`. To establish availability at a particular relay, retrieve the event there and compare its ID with the signed revision.
4. Other clients and instances discover events independently. The [article reader](../../src/Service/Reader/ArticlePageLoader.php) starts with local records. Eligible missing articles can offer [explicit browser retrieval](../Reader/async-event-fetch.md).

Use a [shareable address](../NIP/19.md) beginning with `naddr` to follow a work. Use an event ID or `nevent` to identify a specific revision. Retain the signed event if the original wording must remain verifiable.

## Magazines and hosting

The wizard prepares a kind `30040` index for each new category. Ordered `a` tags refer to the selected articles. The magazine's own kind `30040` index references the categories, including any existing lists. The [signing controller](../../assets/controllers/nostr/nostr_index_sign_controller.js) requests separate signatures for new categories and the magazine. A partial result can leave an index pointing to an unavailable category.

Correct the article under the author's original key. Change selection or order in the relevant index. Check [magazine creation](../Newsroom/magazine-wizard.md) and [Unfold hosting](../Unfold/unfold.md) separately when diagnosing a missing item on a subdomain.

## Retention and deletion

Removing a reference changes the collection. Deleting a work involves a separate signed request. Newsroom checks ownership and records honoured requests as tombstones, records used to prevent suppressed revisions from reappearing through ingestion. Remote relays decide how to process the request. Images at external URLs also have independent storage and retention policies.

See [deletion handling](../Nostr/nip-09-deletion.md), [architecture](architecture.md) and [getting started](getting-started.md).
