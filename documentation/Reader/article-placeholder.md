# Article placeholders

`Molecules:CardPlaceholder` displays a locally unavailable article reference
in card lists, retaining its coordinate or event ID where supplied. A local
miss does not imply that the article is absent from relays.

The old `/api/fetch-article` endpoint is retained for stale clients but returns
HTTP 410 without contacting relays or scheduling a fetch. Its arbitrary
coordinate and event-ID inputs do not identify an authorized source occurrence
or version pin. The placeholder no longer offers the unsafe fetch action; an
authenticated, scope-aware background fetch remains future work.

The component and template are in `src/Twig/Components/Molecules/` and
`templates/components/Molecules/`. Styling lives in
`assets/styles/03-components/card-placeholder.css`.
