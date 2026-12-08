# Essayist home

`GET /essayist/home` is the personalized reading page for `ROLE_ESSAYIST_MEMBER` users and admins. Anonymous users are redirected to the landing page with `join_status=login_required`; other users receive `access_denied`.

## Tabs

`EssayistController::homeFeedTab()` accepts four tabs at `/essayist/home/tab/{tab}`.

| Tab | Source |
|---|---|
| `foryou` | Articles from the Essayist relay, personalized to the viewer. |
| `follows` | Essayist relay articles by followed authors. |
| `topics` | Essayist relay articles matching the viewer's interests. |
| `activity` | Recent highlights (9802), reposts (16), and comments (1111) by current members, read from the local event repository. |

The activity tab uses `EssayistMemberActivityService` and local event data,
with mute and author-suppression filtering; it renders local text without
nested relay-backed previews. The article tabs use the internal Essayist
relay, since the mutable exclusivity flag does not prove receipt by that relay.

## Rendering

The page uses `content--home-tabs`, Turbo Frame partials in `templates/essayist/tabs/`, and `target="_top"` for navigation out of the frame. The configured `ESSAYIST_WRITERS` follow pack supplies sidebar writers.

The latest sidebar and `/essayist/feed` also query the internal relay.
Member/admin access checks apply before displaying relay content. Article
links read the selected event revision from that relay. When the same revision
is present locally, the reader redirects to the normal article page; otherwise
the relay revision is rendered without substituting a stale local article.

## Implementation

- [Controller](../../src/Controller/EssayistController.php)
- [Relay article feed](../../src/Service/Essayist/EssayistFeedService.php)
- [Member activity](../../src/Service/Essayist/EssayistMemberActivityService.php)
- [Home template](../../templates/essayist/home.html.twig)
- [Membership and relay architecture](essayist.md)
