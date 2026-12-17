---
status: needs correction
---

# Contributing to Decent Newsroom

“The article is missing” is a useful first observation. A second observation can turn it into a problem someone else can investigate. Did the reader fail to find the article in search, open an address that led to an unavailable page, or select **Fetch** and receive no result?

Decent Newsroom is a free and open-source project. Readers can contribute the information needed to distinguish these cases, even if they have never worked with the source code.

## Describe one attempt

Consider this illustrative report about a public essay.

> I opened the author's article link in a signed-out browser. The page said the article was unavailable and offered Fetch. I selected Fetch and the search finished without finding the article. Another Nostr client retrieved the same article from a relay advertised by the author. I expected the search to find that copy.

For a real report, include the public address, the Newsroom site, the time of the attempt and the browser version. If you compared two applications, explain how you matched the articles. A title can be reused. A Nostr address identifies the author and work more precisely.

Submit the observations to the [project issue tracker](https://github.com/decent-newsroom/newsroom/issues). Leave private drafts, session details and signer connection strings out of public reports.

## Isolate the behaviour

A contributor can now separate two questions. The first is whether Newsroom offered a search for the right article. The second is which relays the browser consulted when the reader accepted the offer. A relay is a server that supplies Nostr events. Two applications can search different sets of servers.

The project's tests illustrate how to investigate this without depending on the state of a public relay. One test gives the application a known article address and an empty local result. It checks which address reaches the **Fetch** control. A separate browser test simulates several relays. The first group returns no article, but a relay on the author's advertised write list supplies a matching copy.

## Demonstrate the correction

Suppose an article identifier contains a space at the end. Removing that space in a search changes the identifier. A useful regression test supplies both versions and checks that the browser accepts only the exact one. A regression test preserves an example of a failure so future changes can be checked against it.

A contributor proposing a fix can include the example in a pull request, show how it failed before the change and report which checks passed afterwards. If only simulated relays were used, say so. A reviewer can then repeat the test and decide whether the original report needs a further check on the affected site.

The reader who opened the issue can help close it by repeating the original steps after the change reaches that site. That final observation connects a passing test to the experience that prompted it.
