# Identity, authorship and digital signatures

Two accounts display the same name and portrait. Both publish an article under the same title. One version gives the date of a field survey as 12 May, the other as 21 May. A reader who wants to cite the survey faces two questions. Which account published each version? On which day did the survey take place?

A digital signature can help answer the first question. Answering the second may require the field notebook.

## Identifying the account

On Nostr a public key identifies the account that signed a message. A reader may see the key as a string beginning with `npub`. This is a way of writing the public key for people to copy and share, defined in Nostr Implementation Possibility 19 (NIP-19). The same key can also be written as a sequence of hexadecimal digits.

A display name and portrait are pieces of profile information. Anyone can choose a similar name or reuse an image. If the survey team has printed its public key in an earlier report, a reader who trusts that report can compare the key with the one attached to each article. A match establishes continuity with the account the team identified.

## What the software checks

A Nostr application packages the article as a structured message called an *event*. The event carries the public key, a timestamp, a number identifying the type of message, a set of tags and the text.

The “Events and signatures” section of NIP-01 specifies how to arrange those fields into an exact sequence of bytes. A hash function produces a fixed-length value from the sequence. That value is the event ID. The signer uses the private key paired with the public key in the event to sign the ID. In Decent Newsroom a browser extension or a remote signing application can perform this operation.

A reading application can repeat the calculation, compare the result with the supplied event ID and verify the signature against the public key. If someone changes “12 May” to “21 May” while retaining the original ID and signature, those checks fail.

## Establishing credit

Suppose both versions pass verification under the team's public key. The later one may be a correction, or it may have introduced a transcription error. A valid signature alone cannot settle the discrepancy.

The team might also use a single publication account for work by several researchers. The signature connects each version to that account. The byline records who wrote the report, the acknowledgements record who collected the observations, and the dated notebook supplies evidence for the disputed date. Each answers a different question about the origin of the work.
