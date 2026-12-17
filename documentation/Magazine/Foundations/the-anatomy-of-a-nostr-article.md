# The anatomy of a Nostr article

An author corrects a date in a published essay. The magazine editor wants the table of contents to lead readers to the correction. A historian quoting the original sentence wants a reference to the version that contained the error. Both are citing the same work, but they need different identifiers.

## What an article contains

Nostr represents an article as a signed message called an *event*. Each event carries a number, its *kind*, which tells an application how to interpret it. [Nostr Implementation Possibility 23 (NIP-23)](https://github.com/nostr-protocol/nips/blob/master/23.md) assigns kind `30023` to a long-form article. Decent Newsroom still uses the older draft kind `30024`, which NIP-23 has deprecated in favour of NIP-37. The draft designation alone provides no confidentiality.

The body of the article occupies a field called `content`. It contains Markdown, a way to mark headings, emphasis, links and other elements in plain text. A reading application uses that structure to lay out the page.

Short labelled fields called *tags* carry additional information. A client can build a contents page from the `title`, `summary` and `image` tags without extracting them from the body. A `t` tag names a topic. The optional `published_at` tag records when the article first appeared, while the event's `created_at` field dates the particular revision.

## Following a correction

Suppose the essay is titled *Field notes from the estuary*. Its author gives it the identifier `estuary-notes` in the `d` tag. Newsroom calls this identifier a *slug*.

Three values together identify the work across revisions. They are the article kind, the author's public key and the value of the `d` tag. Their combination is called a *coordinate*. With the public key abbreviated for illustration, the coordinate looks like this.

`30023:<author-public-key>:estuary-notes`

The author changes “12 May” to “21 May” and signs a new event with a later timestamp. The change to the signed data gives the revision a different event ID. The coordinate stays the same. Even the title can change without altering that coordinate. Changing the slug would create a different address.

## Choosing a citation

For the magazine editor, a link to the coordinate can follow the newest revision available to the reader's application. Under the encoding convention in NIP-19, the shareable form of this address begins with `naddr`.

For the historian, the original event ID identifies the precise revision quoted. An application can include that ID in a shareable reference beginning with `nevent`. A relay may discard an earlier version after receiving a correction, so the identifier alone cannot ensure that the historian will be able to retrieve it later. Keeping a copy of the original signed event allows the quotation to be checked even after the public text changes.
