# RSS feeds and import retirement

RSS and Atom article import and its administration have been retired at the operator's request. Production usage, unique articles contributed and operating costs were not measured as part of this decision.

The removed workflow fetched a feed, let an RSS manager select articles, and published signed Nostr long-form events. There is no replacement import workflow. Articles already imported remain ordinary Nostr events and are not deleted. Temporary feed previews in existing sessions expire normally.

The retirement migration removes `ROLE_RSS` from user role arrays while preserving other roles and user accounts. It cannot restore the former role assignments on rollback. Older `nzine` feed configuration was removed with the `nzine` table in migration `Version20251218101349`; historical migrations remain unchanged.

Publication RSS output is separate from the import workflow. See [Unfold discovery documents](../Unfold/discovery-documents.md) for its feed endpoints.
