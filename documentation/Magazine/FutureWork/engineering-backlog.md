# Decent Newsroom engineering backlog

These proposals came from a review of the application and its documentation. The headings suggest an order of work. Each open task describes a result that a contributor can demonstrate. The list carries no release dates or commitments.

## Prevent lost work and misleading results

- [ ] **ENG-01 · Report failed queue submissions accurately.** Stop the Messenger middleware from treating an unsuccessful send as a successful dispatch. Simulate a Redis write failure during a like or repost. Verify that the API never reports a nonexistent queue entry and the interface explains what was saved locally.
- [ ] **ENG-02 · Make signed interactions recoverable.** Adapt the transactional outbox used by the Unfold reader. Save the signed event and its pending delivery record together. Demonstrate that restarting a worker or submitting the same event twice preserves the original payload, counts the interaction once and allows outstanding delivery to resume.
- [ ] **ENG-03 · Make older articles reachable on author profiles.** Select eligible articles and resolve revisions in PostgreSQL before applying page limits. Test an author with more than 500 articles, interleaved drafts, repeated slugs and equal timestamps. Verify that every eligible article appears once in a stable order across pages and that private drafts stay hidden from visitors.
- [ ] **ENG-04 · Keep reading lists visible on profiles.** Include authored and featured reading lists in the definition of a populated overview. Test each list type on its own. Both should receive the normal cache lifetime, while a genuinely empty overview expires quickly.
- [ ] **ENG-05 · Evaluate encrypted Nostr drafts.** Compare the editor's existing kind `30024` drafts with the NIP-37 draft format. Document what reaches a relay, which signers support the required operations and how writers could reopen existing drafts. Record a compatibility decision and test plan before changing the format.

## Make failures reproducible

- [ ] **ENG-06 · Run the test suites on pull requests.** Provide a reproducible Docker-based continuous integration job for the application PHPUnit suites, the separate Unfold package suite and the JavaScript tests. Show which suite failed and document how to repeat the run locally.
- [ ] **ENG-07 · Check configuration and assets in continuous integration.** Run Twig and YAML linting, Doctrine schema validation, AssetMapper compilation and PHPStan. Record any existing static analysis findings in a reviewed baseline so new problems fail the check.
- [ ] **ENG-08 · Test behaviour across service boundaries.** Exercise actual HTTP requests with a cold or expired cache, a failed queue write and a repeated signed event. Verify the response and the resulting stored state. Include a case where an older profile rebuild finishes after invalidation and check whether it can restore obsolete data.
- [ ] **ENG-09 · Recover failed profile jobs.** Separate transient transport and database failures from permanent input errors. Let retryable failures reach Messenger, bound retries and retain exhausted jobs for inspection. Demonstrate a safe replay and document how an operator can find and retry a failed job.
- [ ] **ENG-10 · Check long-running relay jobs for duplicate processing.** Measure processing time against the Redis redelivery timeout with two consumers. Simulate a slow response and a worker interruption. Adjust timeouts or worker keepalives if the evidence warrants it, then verify that recovery cannot duplicate side effects.
- [ ] **ENG-11 · Recover from incomplete tab responses.** Start with the Essayist feed. Handle a successful HTTP response that lacks the expected Turbo Frame, a timeout and a rapid tab switch. Show a translated recovery action, clear the loading indicator and ensure that an earlier request cannot replace the selected tab. Share the handling where other screens have the same requirements.

## Simplify maintenance

- [ ] **ENG-12 · Consolidate public key conversion.** Replace repeated inline conversions with the existing Nostr key service. Cover hexadecimal keys, `npub` values, the `nostr:` prefix and invalid input. Keep endpoints that require a particular representation strict.
- [ ] **ENG-13 · Retire unused home tab implementations.** Check remaining consumers, preserve legacy redirects and remove unreachable private handlers and unused templates. Replace tests that invoke retired methods through reflection with requests to the current feed and legacy URLs. Retain the separate Essayist tabs.
- [ ] **ENG-14 · Separate profile queries from HTTP handling.** Extract author stream, article and editorial queries from the author controller. Give reading lists their own controller where appropriate. Preserve vanity links, pagination, owner visibility and the rule that viewing a profile initiates no relay fetch.
- [ ] **ENG-15 · Separate magazine queries from HTTP handling.** Move magazine, category and article lookups out of the default controller in small changes. Compare full pages and frame responses before and after each extraction, including missing articles and restricted content.
- [ ] **ENG-16 · Give profile views a shared definition.** Introduce typed views and one builder per projection for use by background jobs and applicable local fallbacks. Confirm that readers and workers agree on fields, empty results and visibility. Rebuild a view from local records after clearing its cache.
- [ ] **ENG-17 · Document and test which source answers each read.** Trace one published article from relay discovery through local storage, search and rendering. Record where PostgreSQL, the local relay, Redis, Elasticsearch and browser retrieval each contribute. Demonstrate how a stale search index, an empty cache and an unavailable relay affect the article page independently.

When closing a task, link the change and its verification in the project history. Update any affected public explanation alongside the implementation.
