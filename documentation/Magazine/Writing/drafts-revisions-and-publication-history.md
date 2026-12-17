# Drafts, revisions and publication history

On Monday a writer closes a browser tab halfway through an interview transcript. On Tuesday she wants to continue the draft on another computer. On Friday, after publication, the interviewee asks her to correct a name. Each time she needs an earlier piece of work, but the appropriate record changes as the article progresses.

## Recover an interrupted session

In Decent Newsroom's new-article editor, a *recovery copy* is an unsigned snapshot of the working form. The editor saves copies in the browser and, for signed-in writers, can also save them on the server. Check the save status before leaving the page. A successful browser save tells you little about what will be available on a second computer.

To resume work, open the new-article editor and look under **Relays** for **Recovery copies**. On a small screen, open **Show Settings** first. Check the title, time and storage location, then select **Restore**. To carry a snapshot between computers, use **Export recovery file** and **Import recovery file**. Keep the original media files separately.

These copies are meant for new articles. The editor does not provide the same recovery history when editing a published article or an existing Nostr draft. Exported files and server copies contain readable text. Anyone with access to the browser profile may also be able to read a browser copy.

## Decide whether to sign a draft

**Save draft** asks the writer's signing software to sign a Nostr event. Decent Newsroom uses kind `30024` for this operation. The editor includes the manuscript text in the event without encrypting it, and the application can send it to relays, the servers that distribute Nostr events. A draft can therefore expose an interview that the writer intended to keep confidential.

The [Nostr long-form specification, NIP-23](https://github.com/nostr-protocol/nips/blob/master/23.md), marks this draft format as deprecated and recommends NIP-37. Writers moving between applications should check which format each supports. For material awaiting consent, keep a separate working copy in a place appropriate for the interview and leave it out of the signed draft.

## Publish a correction

Open **My Content** and find the article under **Published**. Choose **Edit** on that entry with the original signing identity and keep its existing slug, the identifier in its `d` tag. The author key, article kind `30023` and slug together identify the work. Starting a new article with the same title can give it a different slug.

Add a dated correction that states what changed. For example, “Correction, 18 June. We have corrected the spelling of the interviewee's surname in the introduction and photograph caption.” Check both locations in the preview, then choose **Publish** and approve the signature. The revision receives a new event ID while retaining the article's address. The editor preserves the original publication time when available and dates the new event separately.

For an editorial archive, retain the signed versions and their event IDs alongside the correction record. The inventory shows the latest revision, and relays may discard older ones. A local save confirms only the local result. Check that the corrected text can also be retrieved from the relay you expect readers to use.
