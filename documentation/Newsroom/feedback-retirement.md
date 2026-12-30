# Feedback submission retirement

The kind 24 feedback form and its administration page are retired at the operator's request. Production usage, contribution, and operating cost were not supplied for this decision.

The former `/feedback` form signed events in the browser and sent them to `/api/nostr/publish`, which verified and stored them and attempted publication to the local relay. The `/admin/feedback` page listed stored kind 24 events. These routes and their links are removed; there is no replacement submission path in this change.

Previously stored events remain in the shared event database and on any relays that received them. No migration or deletion of historical feedback is included, so this retirement does not remove existing data. The shared signing and event storage infrastructure remains available to other features. Kind 24 also has an unrelated use described by [NIP-A4](../NIP/A4.md).
