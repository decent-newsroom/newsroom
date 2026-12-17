# Decent Newsroom editorial backlog

The next articles should help a reader investigate a specific observation, from a quotation that has moved to an article that appears in one application and is missing in another. These are open assignments for contributors. Each can become an independent Markdown article.

## Reading

- [ ] **DOC-01 · Reading lists and curated collections.** Follow one essay through a bookmark, a reading list and a magazine category. Show who can change each collection and what happens to the essay when a reference is removed.
- [ ] **DOC-02 · Highlights as annotations.** Select a passage, then examine what remains when the author revises it. Show the original excerpt, the source reference and the result of reopening the highlight. Distinguish the behaviour observed in Newsroom from the NIP-84 convention.
- [ ] **DOC-03 · Discoverability and the limits of search.** Compare a topic search, an author profile and a direct article address. Explain which collection of records each operation examines and why the results can differ.
- [ ] **DOC-04 · Why an article may be unavailable.** Write a practical guide for a reader with a known public article address. Cover an empty local result, a browser relay search and an interrupted request. Explain what each outcome establishes and when to report the problem.

## Identity and protocol

- [ ] **DOC-05 · Signing in with a remote signer.** Follow a login request from browser to signer and back. Identify what the writer approves, distinguish login from signing an article and show how to recognise an incomplete connection. Use an illustrative exchange without live credentials.
- [ ] **DOC-06 · Finding an article from a shared address.** Trace how a client reads an `naddr`, uses relay hints and checks the returned article. Compare the result with a request for one exact revision and explain what happens when the first relay has no match.

## Architecture and development

- [ ] **DOC-07 · The architecture of Decent Newsroom.** Follow one page request through the application. Identify which records supply the article, author and discussion. Compare a warm cache with a cold one and show which work continues in the background.
- [ ] **DOC-08 · Running an independent instance.** Walk through a clean local installation and a first successful read. Verify the instructions against a fresh environment. Distinguish optional services from required ones and direct operators to the maintained deployment guide.
- [ ] **DOC-09 · Why some work moved out of page requests.** Reconstruct one decision from project history. Describe the constraint, alternatives, consequences for readers and remaining failure modes. Attribute measurements to a reproducible test or omit them.

## Contributing

- [ ] **DOC-10 · Contributing to Decent Newsroom.** Take a missing article report from a reader's first observation to a reproducible example and a regression test. Include a sample report using public data and explain how a contributor can submit a focused change.
- [ ] **DOC-11 · How this documentation is maintained.** Follow one correction from its source through review, an updated catalogue entry and a manually signed Nostr revision. Show how a contributor can distinguish the latest repository text from the last confirmed edition.

An assignment is complete when a reviewer can read the piece on its own, follow its evidence and find it in the magazine index and catalogue. Publication is a separate editorial decision.
