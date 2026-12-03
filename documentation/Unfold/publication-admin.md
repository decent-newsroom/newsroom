# Unfold Publication Administration

Publication owners can view their publication and change its local theme through
one administration surface, mounted on a registered subdomain at `/admin` and
on the main domain at `/mag/{mag}/admin`. Here `{mag}` is the root index
d-tag belonging to the signed-in owner. Main-domain administration also supports
publications without hosting.

## Overview

The overview displays publication title, immutable root coordinate, owner pubkey,
saved theme, and hosting status. Hosted publications also link to their public
site, RSS feed, and sitemap; the public site opens in a new tab.

Settings at `<admin-prefix>/settings` edit the theme and owner footer links. Both mounts use the
same coordinate-keyed local settings and theme catalogue as operator/subscription
setup. Saving a theme does not require event signing or relay publication.

## Architecture

### Newsroom layout and navigation

Newsroom overrides the bundle administration templates in
`templates/bundles/UnfoldBundle/admin/`. The override uses the same
`app-shell.html.twig`, sidebar component, typography, theme tokens, and Reading
Nook page/context styles as the reader workspace. Publication-specific spacing,
details, and form rules live in `assets/styles/04-pages/unfold-admin.css`.
The standalone bundle retains its minimal fallback layout and stylesheet.

`UnfoldAdminExtension` exposes publication navigation built by
`NavigationBuilderTrait`. Overview and Settings use the resolved publication's
admin prefix, preserving both subdomain and coordinate mounts. `SidebarNav`
accepts explicit links and active states as well as existing named routes and
optional route parameters. No publication context is stored between requests.

Twig uses Symfony's automatic bundle namespace and host override discovery. An
explicit `twig.paths` entry pointing `Unfold` directly at the vendor views would
take precedence over these overrides and restore the sparse fallback layout.
Compile the AssetMapper assets after style changes with
`docker compose exec php bin/console asset-map:compile`.

### Identity and storage

The identity is `30040:<owner-hex-pubkey>:<dtag>`. The complete coordinate is
immutable and cannot be selected or changed through submitted form fields.
Existing settings persistence is reused, with the default theme for publications
without settings. Hosting mappings and subscription billing remain separate.

The bundle-owned `PublicationContext` carries the coordinate, owner, d-tag,
settings, mount, admin prefix, and optional hosting/public URL. Host and coordinate
resolvers implement one contract. A host identity adapter exposes the normalized
authenticated hex pubkey and login URL, keeping host entities outside the bundle.

Subdomain resolution uses that host's mapping and checks ownership before reading
publication metadata. Non-owners receive 403, including platform administrators.
Malformed hosting coordinates produce an unavailable/repair state without an
editable shell.

Main-domain resolution reads only local data for the exact coordinate formed from
the signed-in pubkey and route d-tag, then validates the returned event identity.
It does not automatically fall back to relays and never uses
slug-only lookup or its magazine projection. Missing or mismatched events return
404; infrastructure failures produce an unavailable response. Another owner's
colliding d-tag cannot affect resolution. When multiple hosting mappings exist,
the coordinate mount selects the oldest deterministically for public links.

Editing roots and categories reuses the reading-list wizard's database-only
kind-30040 lookup, shared through `EventRepository::findLatestIndexByIdentifier`.
It selects the newest stored event for the exact author and raw `d` tag, preserving
significant whitespace and supporting legacy rows without an extracted `d_tag`.
The wizard additionally excludes indexes referencing other kind-30040 indexes;
publication editing can read both roots and categories. Missing roots or
categories produce an error without automatic relay fallback.

### Local-only administration reads

The GET inventory is:

| Controller/action | Reads |
|---|---|
| `PublicationAdminController::overview` | Root metadata |
| `PublicationAdminController::settings` (GET) | Conventional About reference from the root, saved or handoff-draft About title |
| `PublicationAdminController::content` | Root category references, conventional About reference, category/About titles |
| `CategoryContentController::detail` | Attached root/category via the local gateway; inventory titles and authors via the preview provider |
| `AboutIndexController`, `CategoryIndexController` | No GET actions: prepare and commit routes are POST-only |

`PublicationAdminController` uses only `LocalEventReadGatewayInterface` for GET
lookups, including title helpers and naddr handoff drafts. Relay hints remain
available for signed handoffs but never start a lookup during GET. Without a local
gateway, metadata is unavailable rather than falling back to the general gateway.
Missing titles keep their stored references; missing root metadata keeps the
overview's identifier/unavailable state. Missing category roots/children keep
the existing refresh-required error. Attachment, owner authorization and scoped
preview filtering are unchanged.

The host's `ReadingListContentPreviewProvider` reads Article/Event repositories
only and requests profile metadata with `refreshOnMiss: false`, preserving local
names or shortened-npub defaults without dispatching profile jobs. Scoped
projections still cannot fall back to public Event previews. Missing inventory
members remain visible and removable.

Deliberate POST prepare/commit, settings saves, signed publishing and cache
warming keep their existing mutation/network behavior. Their general
`EventReadGatewayInterface` dependency is not replaced.

Compatibility boundary: public-page `SiteConfigLoader` and `ContentProvider`
prefer the local gateway when the host implements it (Newsroom does). Their
existing fallback for generic hosts implementing only `EventReadGatewayInterface`
is unchanged and can still be network-capable. This is not a package-wide ban
on network-capable gateway implementations. Third-party preview providers must
likewise honor the existing local-only preview contract.

### Request and save flow

1. Explicitly marked publication-admin routes run before public catch-all routing.
   Main-domain routes require the configured main domain; subdomain routes require
   registered hosting. Public category routing reserves `/admin` and descendants.
2. Anonymous requests redirect to main-domain login with a validated continuation.
   Only recognized admin paths on the main domain or registered publication hosts
   are accepted. Login behavior without a continuation stays unchanged.
3. Central resolution authorizes the request and attaches its context for shared
   controllers and templates. Context stays on the request, preventing state
   reuse across consecutive FrankenPHP requests.
4. Theme saves check coordinate-scoped CSRF and the shared theme catalogue,
   persist against the authorized coordinate, and invalidate site configuration.
   Successful saves redirect to settings. Invalid CSRF returns 403; invalid themes
   or storage failures retain the submitted input and display an error.
5. Admin responses use `Cache-Control: private, no-store`. Hosted settings remain
   accessible during temporary publication metadata failures.

Only explicitly marked owner-admin routes bypass the blanket platform admin-role
requirement; ownership remains mandatory. Platform moderation, repair, and billing
routes retain their protections.

### Key files

| Location | Role |
| --- | --- |
| `packages/unfold-bundle/src/Admin/` | Context, mount, resolvers, and central request handling |
| `packages/unfold-bundle/src/Contract/PublicationAdminIdentityInterface.php` | Host identity and login integration boundary |
| `packages/unfold-bundle/src/Config/PublicationSettingsManager.php` | Shared local theme validation, persistence, and cache invalidation |
| `packages/unfold-bundle/Resources/` | Bundle route collections and templates |
| `packages/unfold-bundle/assets/admin.css` | Standalone bundle fallback styles |
| `templates/bundles/UnfoldBundle/admin/` | Newsroom Reading Nook shell and publication page overrides |
| `assets/styles/04-pages/unfold-admin.css` | Scoped publication detail and form styles |
| `src/Twig/UnfoldAdminExtension.php` | Publication context bridge to the shared menu builder |

## Configuration

This slice adds no database migration or session configuration. Shared session
cookies enable a return from main-domain login to subdomain administration.
When cookie sharing is not configured, or on localhost, login instead opens the
same owner's publication at the main-domain coordinate mount, preserving the
requested overview/settings/content page and development port. A repeated cross-host
return within 60 seconds uses the same fallback, preventing redirect loops when
a browser does not send the shared cookie. The publication owner is checked
before either return; another owner's colliding d-tag cannot change the destination.

| Setting | Existing value | Purpose |
| --- | --- | --- |
| `SESSION_COOKIE_DOMAIN` | Parent domain, for example `.decentnewsroom.com` | Sends the authenticated session cookie to both main domain and publication subdomains |
| `framework.session.cookie_secure` | `auto` | Uses secure cookies on HTTPS |
| `framework.session.cookie_samesite` | `lax` | Preserves the existing session behavior |

Use the actual parent domain for each deployment and retain existing Redis-backed
session handling. A host-only cookie cannot carry main-domain authentication back
to a publication subdomain; main-domain administration remains available through
the automatic fallback.

## Category content assignment

Content administration at `<admin-prefix>/content` manages About selection,
root category references, and existing content inside categories. Owners paste
a coordinate or naddr to assign a published article (`30023`), chapter (`30041`),
wiki entry (`30818`), or community-authored NIP (`30817`).

Only existing categories directly referenced by the current root and authored
by its owner are editable. Referenced categories from other authors are
read-only, even for a platform administrator. Content itself may have another
author. Assignment changes the child's references, not the root identity,
local settings, hosting, billing, or source content.

The hosted category editor shares the reading-list wizard's article-row markup
and layout, including title/author previews, coordinate inputs, and compact
removal actions. A shared local preview provider reads the same `Article`
projection as the wizard, with an `Event` fallback for other stored content.
Matching always uses the full kind, author, and raw identifier; an article can
resolve even when no corresponding `Event` row exists.

The inventory displays every signed `a` tag in its original order, including
duplicates, legacy kinds, malformed references, and unresolved content. Legacy
references outside the four supported mutation kinds remain visible but read-only.
Supported missing references remain removable. Content previews use local data
only and never fetch source bodies or fall back to relays during page loading.
Cached or locally stored author names are reused; missing profiles may be queued
for asynchronous refresh without delaying the editor.
Explicit content additions and publishing can still use relays. Writes require
coordinate-scoped CSRF and the owner's signature;
stale revisions conflict instead of overwriting newer work. Relay failures are
reported separately from local persistence. Retrying reuses the same signed
event rather than signing another revision.

Category editing requires locally stored current index events. If an event is not
available, refresh/repair it rather than create a replacement category through
assignment. Operators can use the existing targeted graph rebuild command:

```bash
docker compose exec php bin/console dn:graph:rebuild-record "30040:<pubkey>:<category-dtag>"
```

This reparses existing category references with the current kind policy. It is
an operator action, not an automatic broad database migration.

## Multi-kind public reading

Public links encode the author before the content type:

| Kind | Content | Format | Public path |
| --- | --- | --- | --- |
| 30023 | Long-form article | Markdown | `/{npub}/a/{dtag}` |
| 30041 | Publication chapter | AsciiDoc | `/{npub}/chapter/{dtag}` |
| 30818 | Wiki entry | AsciiDoc | `/{npub}/wiki/{dtag}` |
| 30817 | Community-authored NIP | Markdown | `/{npub}/spec/{dtag}` |

The author, kind and d-tag resolve an exact coordinate within this publication.
An arbitrary external coordinate is not made publicly readable merely by
requesting its path. Existing unique `/a/{slug}` article URLs remain usable;
colliding legacy aliases do not silently choose another author.

Community-authored NIPs are distinct from official NIPs and show authorship,
following [the custom-NIP specification](../NIP/spec.md). Wiki content follows
[NIP-54](../NIP/54.md). Formats are selected by kind, not inferred from text.
Home/category lists, both hosted themes, content pages, RSS and sitemap use
the same canonical URL rules and supported-kind policy.

Scoped content is excluded from the public-only flow, including discovery
output. Assignment does not grant access, create scopes or enable gated
publishing. Gated access remains a separate later phase.

## Limitations and deferred work

Publication-first Redis drafts and signed initial root publishing exist at
`/magazine/onboarding`; complete legacy-wizard consolidation, analytics, root
metadata editing, article-editor integration, searchable content picking,
payments, and reader interactions remain pending. This slice does not reassign
publication roots or hosting, or change billing.

The platform operator's legacy magazine editor remains a separate unsigned
Event-table write path, not an owner-signed category publisher. Its slug-based
lookup and writes must not be used as an ownership or current-record guarantee.
It is not removed or retrofitted in this slice.

Publication-definition events will be respecified only after gated access is
complete. No definition-event implementation or compatibility workflow belongs
to the active slice.

See [Local setup and settings](site-creation-signing.md) for shared setup and
[the bundle administration spec](../../packages/unfold-bundle/Specs/08-unified-publication-admin.md)
for the delivered foundation and future consolidation work.
