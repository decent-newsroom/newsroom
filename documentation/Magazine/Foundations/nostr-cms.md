# Managing a publication on Nostr

A museum publishes a catalogue of local photographs. A year later, a family identifies a person in one of the pictures. The curator wants to correct the caption, move the photograph into a different section and withdraw a duplicate copy of the catalogue.

In a conventional editorial meeting these might appear as three lines on the same list of corrections. On Nostr, each change concerns a different signed record. Knowing who signed that record tells the curator where to begin.

## Find the record that contains the error

Suppose the caption appears in an article written by a researcher. A Nostr application packages the text and its descriptive information in a signed message called an *event*. Under the long-form publishing convention NIP-23, the article has a stable address made up of its kind, the author's public key and an identifier chosen for the work.

The researcher opens the published article in Decent Newsroom, corrects the name and signs a revision using the original account and identifier. The changed text gives this version a new event ID. The magazine can keep referring to the article at its existing address.

If the name also appears in the curator's introduction, the curator needs to amend that passage separately. A reference can lead to a correction. A quotation remains part of the text in which it was printed.

## Move a work between sections

In a Newsroom magazine, each category contains an ordered list of references. The magazine itself has an index pointing to its categories. The curated publications specification NKBIP-01 describes these indexes as events of kind `30040`.

The curator moves the article from *Unidentified portraits* to *The railway workshops* by changing which category lists it. The researcher need not sign the text again. A reader who saved an independent reference to the article can still use it.

Before announcing the change, open both sections and check their contents. An index and the records it refers to can reach a reader at different times. A successful save on the museum's Newsroom installation establishes what was saved there. Retrieving the revised record through another application provides a separate check on distribution.

## Withdraw a duplicate

First compare the two catalogue addresses. Two applications may simply display copies of the same signed event. If the museum issued a second index under a different identifier, that index has an address of its own.

The publishing account can issue a deletion request under NIP-09 for the duplicate. Relays, the servers that store and supply events, decide how to handle the request. The museum cannot assume that every copy has disappeared.

For its own records, the museum keeps the signed revisions, the original photographs and a dated explanation of the correction. Those records let a future curator reconstruct both the earlier attribution and the evidence that changed it.
