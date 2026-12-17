# The architecture of Decent Newsroom

An essay opens with its heading and full text. The byline shows a public key where the reader expected a name. A moment later the discussion appears. A reader sees one page, yet the three parts can arrive from different records at different times.

Following that request through Decent Newsroom explains how a publishing application can serve material collected from many independently operated servers.

## Before the reader arrives

Nostr applications exchange signed messages called events. A relay is a server that receives and supplies them. A Newsroom installation can receive an article through its own editor or through background processes that listen for events.

Newsroom prepares a local record of the article in PostgreSQL, a database. This representation of a signed event is called a *projection*. It puts information such as the author, title and publication date into fields the application can search and sort. The record can also hold a copy of the body already converted from Markdown into the HTML that a browser displays.

## Opening the article

A public article address identifies the author and the work. The application checks whether the author is visible and looks up the newest matching local article. It checks access to the article before displaying the body. If the prepared HTML is available, the application can reuse it. Otherwise it converts the stored text during the request.

The byline requires another lookup. A Nostr public key identifies the publishing account, while a display name comes from a profile. Newsroom first consults a cache, a store of information retained for quick reuse. When the cache is *warm*, it already contains the relevant profile. When it is *cold*, Newsroom looks for usable details in its local database. If neither source has them, it can display a default identity and still show the essay.

The discussion has a separate request of its own. As the comments section comes into view, the browser can ask for that part of the page. The application looks up comments that refer to the article's address. A delay there need not hold up the first paragraph.

## Why the home page can differ

The home page has a different task. It assembles a selection of recent writing from many authors. Background jobs periodically prepare that selection in a key-value cache, a store that also holds other frequently used data. If the selection provides no usable articles, Newsroom can query the local database.

A correction can therefore be visible at the article's own address before it appears in a home page summary. 
