# Home and Topics performance

## Home

The home response includes the first visible batch of stream cards. The same
stream action serves the Turbo frame for pagination and the refresh button.
Direct page links still render a complete page. The home response and stream
fragment are private and marked `no-store` because their content can depend on
the signed-in reader.

The home stream reuses the Redis views for recent articles and highlights.
It also reuses a short-lived Redis list of article IDs for the current set of
featured writers. The stream still reads recent publication indexes locally
and applies current visibility and mute rules before pagination. It resolves
missing article bylines, activity reference titles, and subscription details for
the displayed rows.

## Topics

The bare `/topics` page skips article search. Predefined main categories,
subcategories, and taxonomy tags share ordered article IDs for equivalent tag
sets. The Redis cache keeps nonempty selections for 60 seconds. Other `?tag=`
searches use the active search backend directly. The database supplies current
public article records on cache hits, so recently removed or restricted rows
are omitted. Card bylines load in one local metadata batch.

## Assets

The shared AssetMapper entry point loads common styles and application behavior.
Editor, administration, analytics, settings, and media manager styles load with
their corresponding pages. Prism loads when a language-marked code block is
present. KaTeX loads when a math controller detects math, or when the editor
needs formula support.

## Measuring impact

Compare `/`, `/topics`, and a frequently visited filtered Topics URL with both
warm and cold caches. Record p50 and p95 time to first byte and time to the
first visible card, plus the number and size of stylesheet and JavaScript
requests. Include a signed-in home load, a frame pagination click, and a refresh
to cover personalized paths.
