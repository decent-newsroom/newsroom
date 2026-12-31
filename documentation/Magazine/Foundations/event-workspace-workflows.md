# Reviewing a change to an event preview

Imagine a collection with four entries. The first points to an early edition of a book. The second points to the latest edition. The third repeats the first reference, and the fourth refers to a book the application cannot find. A compact view shows two tidy rows. Has it displayed the collection faithfully?

The two rows may name every book the application found. They still omit the repeated reference and the position of the missing item. For an editor checking a table of contents, both omissions matter.

## What a preview must preserve

A Nostr event is a signed message. A collection can contain an ordered sequence of references to other events. Decent Newsroom uses shared code to interpret these references and prepare previews in places such as the Reading Nook.

The application can look up an early edition once and display the result twice. It can also show that a reference is unavailable while keeping its place in the sequence. A reference to a specific edition must stay tied to that edition, even if a newer one is easier to retrieve.

Reader choices and moderation matter too. A preview must respect a reader's mutes, author suppression and deletion records, including when it shows only a title. The shared collection preview does not treat an event's kind or scope tags as proof that a locally stored event is private.

## Limit the change to one question

Contributors can use an optional workflow in GitHub Copilot CLI to organise a change and its review. One workflow moves an existing page or list onto the shared preview system. Another adds a way to display information, such as a compact view of the titles in a collection. Each run takes one target.

For the four-entry example, a contributor might request a compact display that preserves every position. The reviewer first checks whether the existing code can represent the collection, distinguish the two kinds of reference and apply reader and moderation filters. If the evidence is insufficient, the workflow stops and reports the gap.

## Read the evidence

The implementer changes the selected view and records the tests run. The reviewer examines the change independently and repeats the checks. If the reviewer finds a problem, the workflow allows one correction and a second review.

A useful test for this example checks all four positions. The early edition should appear twice, the current address should resolve independently and the unavailable entry should remain visible without invented details. Counting the number of books found would miss the original error.

The final report distinguishes a verified change, a blocked attempt and a change that still needs attention. Even a verified result concerns only the selected target. A maintainer can inspect the evidence and decide whether another view needs the same treatment.
