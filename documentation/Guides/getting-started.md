# Getting started

Start with a public article. You can read it before connecting a Nostr account. To follow the same example from a reader's first visit to a magazine, see [Getting started with Decent Newsroom](../Magazine/Foundations/getting-started.md).

## Sign in

Open `/login` and connect a browser signer (NIP-07) or a [remote signer](../Nostr/nip46-remote-signing.md) (NIP-46). The application asks the signer to sign a login challenge. Check the request in your signer and return to Newsroom after approving it. A later request to publish an article or a list is a separate action.

An `npub` identifies a public key. An `nsec` represents a private key. The login methods above keep the private key in the signer. Never include a private key or a signer connection string in a support request.

## For readers

| To do this | Start here |
|---|---|
| Browse recent writing | Open `/`. The home feed draws on a shared selection of recent articles. Signed-in readers' mute lists can affect which authors appear. |
| Find a publication or a subject | Try `/newsstand`, `/bookshelf`, `/multimedia` or `/topics`. [Search](../Newsroom/search.md) also supports articles and authors. |
| Return to an article | Sign in and use the article's [bookmark action](../Reader/bookmarks.md). Open the Reading Nook at `/reading-nook` to revisit saved material. |
| Curate a sequence | Manage [reading lists](../Newsroom/reading-lists.md) at `/reading-list`. Review the selection before signing a list for publication. |
| Discuss a passage | Select text to make a [highlight](../Reader/highlights.md) or use [comments](../Newsroom/comments.md) below the article. Browse highlights at `/highlights`. |

Follow a writer from their profile. Public follows, highlights and comments can be read by compatible clients that retrieve the signed events. Manage your profile and relay preferences at `/settings`.

## For writers

1. Open `/article-editor/create`. Enter the title separately and compose in **Rich Text** or **Markdown**.
2. Open **Metadata** for the summary, comma-separated tags and optional cover image. Under **Advanced**, use **Sources** for reference URLs. Put citations beside the claims they support.
3. Check **Preview**. To keep an unsigned snapshot in the new-article editor, open **Relays** and expand **Recovery copies**. Check the storage status. [Recovery files and server copies](../Editor/article-recovery.md) contain readable text.
4. **Save draft** signs a kind `30024` event and can send its unencrypted contents to relays. Keep confidential working material out of this flow. **Publish** signs a kind `30023` article. Check the signing account and intended destinations before approving either request.
5. Check the saved article in **My Content** at `/my-content`. A local save can succeed with relay acceptance still unverified. If distribution matters, retrieve the revision independently and compare event IDs.

For a correction, edit the existing published entry under the original identity. Keep its slug so links can follow the revision. The delete action issues a request to relays. Other copies may remain. See [the editor](../Editor/editor.md), [translation helper](../Editor/translation-helper.md), [My Content](../Newsroom/my-content-page.md) and [drafts and revisions](../Magazine/Writing/drafts-revisions-and-publication-history.md).

## For publishers

Choose **Create magazine** in the Newsstand to start a new publication. The new-magazine route `/magazine/wizard/new` clears the current wizard draft. Use `/magazine/wizard/setup` to continue a draft in the same session.

Enter the title and summary, then arrange categories. Select an existing reading list or attach article addresses to a new category. In **Review & Sign**, check the order and approve the requests for the new categories and the magazine. Check for skipped items even if the wizard advances. Open **My Magazines** and follow each category to its articles.

The magazine references signed works by their coordinates. Each article retains its author. Hosting through [Unfold](../Unfold/unfold.md) is optional. See the [wizard reference](../Newsroom/magazine-wizard.md) and [worked example](../Magazine/Publishing/constructing-a-magazine.md).

## Common questions

**Why is an article missing?** Try its full public address. If **Fetch** appears, it starts a [browser search on relays](../Reader/async-event-fetch.md). A local miss, an empty reply and a connection failure provide different evidence. Record the address and outcome when reporting a problem.

**Why won't login finish?** Check that the signer is unlocked, permits this site and has received the request. For remote signing, check the connection before retrying.

**Why is an image missing?** Check the image URL and whether its host permits embedding. The signed article may contain only a link to the file.

**Is Nostr a backup?** Relays choose what to retain. Keep your own copies of important writing, signed revisions and media.

**Can I self-host?** See the [setup guide](../../docs/SETUP.md), [development guide](development.md) and [operations index](../../docs/INDEX.md).

Continue with [Nostr publishing](nostr-cms.md) or the [documentation index](../INDEX.md).
