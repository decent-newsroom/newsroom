# Article not found

Article and draft pages read the locally stored projection. A missing article
is reported as unavailable locally; this does not establish that it is absent
from relays. Opening these pages does not fetch the article from relays or
enqueue its acquisition. Background ingestion may make it available later.

The not-found template can offer search for other error cases, but hides that
component for local-only article reads so rendering the error page does not
start discovery work. An explicit authenticated fetch action for missing
articles has not yet been added.
