# Essayist home

`GET /essayist/home` is the personalized reading page for `ROLE_ESSAYIST_MEMBER` users and admins. Anonymous users are redirected to the landing page with `join_status=login_required`; other users receive `access_denied`.

## Tabs

`EssayistController::homeFeedTab()` accepts four tabs at `/essayist/home/tab/{tab}`.

| Tab | Source |
|---|---|
| `foryou` | Unavailable pending a verified local Essayist source. |
| `follows` | Unavailable pending a verified local Essayist source. |
| `topics` | Unavailable pending a verified local Essayist source. |
| `activity` | Recent highlights (9802), reposts (16), and comments (1111) by current members, read from the local event repository. |

The activity tab uses `EssayistMemberActivityService` and local event data,
with mute and author-suppression filtering; it renders local text without
nested relay-backed previews. Article tabs fail closed instead of querying a
relay. The mutable exclusivity flag does not prove receipt by the Essayist
relay and cannot safely identify an equivalent local article feed.

## Rendering

The page uses `content--home-tabs`, Turbo Frame partials in `templates/essayist/tabs/`, and `target="_top"` for navigation out of the frame. The configured `ESSAYIST_WRITERS` follow pack supplies sidebar writers.

The latest sidebar and `/essayist/feed` show an unavailable state rather than
querying the relay. Membership access is unchanged.

## Implementation

- [Controller](../../src/Controller/EssayistController.php)
- [Fail-closed article feed compatibility facade](../../src/Service/Essayist/EssayistFeedService.php)
- [Member activity](../../src/Service/Essayist/EssayistMemberActivityService.php)
- [Home template](../../templates/essayist/home.html.twig)
- [Membership and relay architecture](essayist.md)
