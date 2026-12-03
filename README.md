# Search API Relevance

Search analytics and a safe tuning loop for Search API.

- See what visitors search for, which searches find nothing, which results
  they click, and how all of it changes day by day.
- Fix what fails with query-time synonyms and ranking rules (pins, boosts,
  hidden items) that work on the database backend and Search API Solr, with
  no reindexing (see Known limitations).
- Replay any change against real logged searches before anyone approves it.
- Optionally let an AI model draft synonym proposals for zero-result
  searches. Drafts are checked against the index and never applied
  automatically.

Searches are stored without IP addresses, user IDs, sessions or cookies.
Email addresses, card numbers and phone numbers are redacted before anything
is written, after the text is folded to plain characters so full-width and
invisible-character tricks do not slip past.

For a full description of the module, visit the
[project page](https://www.drupal.org/project/search_api_relevance).

Submit bug reports and feature suggestions, or track changes in the
[issue queue](https://www.drupal.org/project/issues/search_api_relevance).


## Table of contents

- Requirements
- Installation
- Configuration
- Usage
- Privacy
- Known limitations
- API
- Architecture
- Performance
- Similar projects
- Troubleshooting
- FAQ
- Maintainers


## Requirements

- Drupal 11.3 or later (Drupal 12 ready), PHP 8.3 or later.
- Any database Drupal supports (MySQL/MariaDB, PostgreSQL, SQLite); all
  queries go through the database API.
- PHP intl is optional; with it, report numbers follow the interface
  language's conventions.
- [Search API](https://www.drupal.org/project/search_api) 1.43 or later
  (the oldest release the tests run on). Logging, reports and click tracking
  work with any backend; synonyms and ranking rules are tested on the
  Database backend and Search API Solr (see Known limitations).
- Views, for click tracking on Search API views (optional).
- The AI submodule needs [AI](https://www.drupal.org/project/ai) (tested
  with 1.5; the submodule does not enforce a version) and one configured chat
  provider. AI does not install on Drupal 12
  yet, so on Drupal 12 the submodule waits for it; the main module does
  not depend on it.


## Installation

Install as you would normally install a contributed Drupal module. For
further information, see
[Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).

```sh
composer require drupal/search_api_relevance
drush en search_api_relevance
# Optional:
drush en search_api_relevance_ai
```

Logging starts as soon as the module is enabled. To use synonyms, pins,
boosts and hidden items, enable the **Synonyms (query time)** and **Ranking
rules (pins, boosts, hidden items)** processors on the index's
**Processors** tab. The synonyms processor's settings there cap the
alternatives one search may gain and choose the query form; leave the form
on **Automatic** unless a third-party backend needs otherwise (see
Architecture).


## Configuration

Go to **Configuration > Search and metadata > Search relevance**
(`/admin/config/search/search-api-relevance`).

- **Query logging**: which indexes to log, a sample rate (reports scale
  their counts by it), retention in days (expired searches are deleted on
  cron) and the longest stored query.
- **Count every search**: off by default. A search result page answered by
  a cache never runs the search, so it is never counted, and a very popular
  search can look rarer than it is. Turning this on makes keyword result
  pages bypass the page caches, the Search API results cache and the Views
  output cache, and sends them with `Cache-Control: private`, so Varnish and
  CDNs stop caching every search page as well. Every search then costs a
  backend query and a log insert. Turn it on only where search pages are not
  cached at the edge and the counts matter more than the load. Pages without
  keywords stay cacheable either way.
- **Most searches stored per index per day**: 100,000 by default, 0 for no
  limit. A crawler that does not announce itself writes a row per request,
  and reports read the rows. Past the limit the rest of the day (UTC) is not
  stored and the status report names the index and the day. Use the sample
  rate to log less on purpose.
- **Only log what visitors typed**: on by default. A search is logged only
  when its keywords appear in the request (URL, submitted form or path).
  Searches with keys fixed in code or in a view, such as a "related items"
  block, are not visitor questions and stay cacheable.
- **Skip self-declared crawlers**: requests whose User-Agent names a bot are
  not logged.
- **Redaction patterns**: see Privacy below.
- **Click tracking**: off by default. Adds a small script to Search API views
  that counts clicks on results.
- **Replay**: the role replays run as (anonymous by default), the most
  queries a replay runs, its time budget, how far back it looks and how many
  top results it compares. A replay started from the review page stops after
  25 seconds at most; Drush honors the full budget.

Permissions (all marked "restrict access"):

- **View search relevance reports**: see what visitors searched for.
- **Propose and replay relevance changes**: create proposals and replay
  them; cannot approve.
- **Administer search relevance**: settings, live synonyms and rules,
  approving and rejecting proposals, deleting logs.
- **Ask AI to draft relevance proposals** (AI submodule): each request costs
  money and sends the redacted query to the provider.


## Usage

### Reports

**Reports > Search relevance** (`/admin/reports/search-api-relevance`) has
four tabs, each filterable by index and period:

- **Top queries**: searches, average results, zero-result share, last
  searched.
- **Zero results**: queries that found nothing, with "Found results since"
  when a later search for the same words succeeded (for example after a
  synonym was approved), and links to propose a fix.
- **Click-through**: for the 100 most searched queries, clicks per search
  and the mean clicked position. Low rates point at results that do not
  answer the question.
- **Trends**: searches, zero-result searches and clicks per day, in the
  site's time zone.

### Synonyms

A **synonym set** belongs to one index and is either:

- **equivalent**: every term finds every other term (tv, television,
  telly), or
- **one-way**: the terms also find the expansions, not the reverse (laptop
  finds notebook; notebook does not find laptop).

A set applies to **every language** or to **one language**. On a
multilingual site a set for one language expands only searches in that
language: the language the query is restricted to (for example by a Views
language filter), a condition on the language field, or else the language of
the page. Matching is Unicode-aware for languages whose words are separated by
spaces (NFKC normalization, Unicode lower-casing); it does not segment
Chinese, Japanese or Thai text (see Known limitations). The module adds no
stemming or stop words of its own: those stay with the index's processors and
backend, per language.

Matching ignores case, extra spaces and quotation marks. A multi-word term
matches those words typed in that order and is searched as a phrase. A whole
quoted phrase can match a term; part of a phrase cannot. Negated words
(`-tv` in the default parse mode, `NOT tv` in "Keywords with operators") are
never expanded, and neither are keys in the "Direct query" parse mode, which
hands its own syntax to the backend. Search API Solr's "Multiple words with
EDisMax" parse mode gets no synonyms: it cannot carry them (see Known
limitations), and its searches work exactly as without this module.

### Pins, boosts and hidden items

A **ranking rule** has trigger queries that match the query exactly or as
whole words inside it. Matching ignores case, extra spaces, quotation marks
and the punctuation around a word, as the backends' tokenizers do: a rule
for "tv" fires for "TV", "tv?", "tv." and "(tv)". Punctuation inside or
leading a term is kept and must match exactly: "c++", "c#", ".net", "at&t"
and "3.5" are their own triggers, and "c", "net" or "35" do not fire them.
A rule has any of:

- **pins**: items shown first, in order, on page one;
- **boosts**: score multipliers; above 1 lifts an item, below 1 buries it;
- **hidden items**: never shown for these queries.

Pins and boosts apply only while results are sorted by relevance; hidden
items stay hidden under any sort order. A pinned item is shown only when the
search's filters, facets, access checks and the words the visitor excluded
(`tv -samsung`) allow it, so an unpublished or filtered-out item never leaks
in. Paging stays consistent: no item shows on
two pages and none is skipped.

### Proposals and replay

A **proposal** is a change waiting for review. Create one from the
zero-result report, by hand, or with the AI submodule. On its review page:

1. **Run replay** runs the most searched logged queries on the live index,
   with and without the change, and lists which queries now find results,
   find nothing, or show different top results. Each query runs through the
   Views page it was logged from, so that page's filters apply; where that
   page is gone, or the query did not come from Views, it runs on the index
   directly. It runs as the role chosen in the settings (anonymous by
   default), and a replay whose audience can see no items at all is flagged
   and cannot be approved: it would compare nothing. People without the
   **View search relevance reports** permission see the counts but not the
   queries.
2. **Approve and apply** creates or updates the synonym set or rule. It is
   only available after a replay of the change exactly as it stands; editing
   the proposal makes the replay stale. The button is bound to the change and
   replay shown on the page: if someone edits or replays the proposal while
   the page is open, approving is refused until it is reloaded. Who approved
   or rejected a proposal, and when, is recorded on it.
3. **Reject** keeps the query from being proposed again automatically,
   until retention removes the rejected proposal (see Privacy).

Approving changes active configuration. Export configuration afterwards, or
a later `drush config:import` removes it (or exclude these config entities
with Config Ignore).

### AI proposals

With **Search API Relevance AI** enabled and a chat provider configured
(`/admin/config/search/search-api-relevance/ai`), the zero-result report
offers **Ask AI**. The model suggests alternative terms; each one is
searched on the index, and only terms that find something go into a one-way
synonym proposal, which then needs a replay and an approval like any other.
Drafting on cron is off by default; when on, a query the model could not help
with is not sent again for 14 days (only a hash is remembered), a suggestion
that matches more than a quarter of the index is dropped as too broad, and
cron sends at most 100 requests a day (all three are settings). A query
waiting in cron's queue is dropped, not sent, once the log no longer holds
it (erased, or past retention). The model's reasons are shown as its own,
unchecked words, with links removed.

### Headless and custom front ends

Logging needs nothing from the front end: any Search API query whose keys
came with the request is counted, whether a Views page, a JSON endpoint or a
custom controller ran it. To count result clicks from a decoupled front end,
send what the bundled script sends: a same-origin `POST` to
`/search-api-relevance/click` with form-encoded `index` (index ID), `keys`
(the query as typed) and `position` (1-based, `0` if unknown). A valid
request gets `204` whether or not the click was counted; a malformed,
cross-site, oversized or too frequent one gets `400`, `403`, `413` or `429`,
and the endpoint answers `404` while click tracking or logging is off.

### Drush

```sh
drush search-api-relevance:report --type=zero --days=7
drush search-api-relevance:purge          # expired searches only
drush search-api-relevance:purge --all --index=content
drush search-api-relevance:purge --containing="jane doe"   # erasure request
drush search-api-relevance:proposals --state=pending
drush search-api-relevance:replay 12 --limit=100 --time-limit=60
drush search-api-relevance:approve 12 --token=0123456789abcdef
drush search-api-relevance:reject 12
drush search-api-relevance-ai:propose content --limit=3
```


## Privacy

Stored per search: the index, the search ID (such as a Views display), the
redacted and normalized keys, the parse mode, the language searched in, the
result count, a zero-result flag, the page number, the sample rate and the
time. Stored per
click: the index, the keys and the result position. Nothing else: no IP
address, user ID, session, cookie or User-Agent.

Redaction folds the text first (Unicode NFKC where PHP's intl extension
provides `Normalizer`, so full-width digits, at signs and hyphens become plain
ones; invisible characters such as zero-width spaces, soft hyphens,
variation selectors and Hangul fillers are dropped; every dash becomes a
hyphen) and then runs
these default patterns on it (PCRE, applied in order), and once more on the
text that is finally stored:

| Name | Replaced with | Catches |
|---|---|---|
| Email addresses | `[email]` | `name@domain` in any script, with or without a dot |
| Payment card numbers | `[card]` | 13 to 19 digits, spaces or dashes |
| Phone numbers | `[phone]` | 7 to 15 digits with phone punctuation (spaces, dots, dashes, slashes, brackets) |

The phone pattern also catches any bare run of 7 to 15 digits, such as an
8-digit part number; ISO dates (2026-11-25), short numbers and part numbers
joined to letters (ABC-1234567) are left alone. Sites whose visitors search
by long numeric codes can narrow or replace it. If a pattern fails to run
(a typo, or the PCRE backtrack limit), the search is not stored at all.

Case is kept while the patterns run, so a pattern of your own can match
`ORD-1234` as typed. Patterns do not catch spelled-out or obfuscated forms
(`jane at example dot com`, `jane[at]example.com`), and the defaults leave
dates, short numbers and part numbers alone.

Free text can still contain names or addresses no pattern can recognize.
Keep the retention period short, and for an erasure request use **Delete
logged searches** with "Only searches containing" (or `drush
search-api-relevance:purge --containing=...`): it deletes the matching
searches and clicks in small chunks, removes the query from the replays
stored on proposals, and deletes pending and rejected proposals made for it.
An approved proposal that carries the query becomes configuration; the
command lists those so you can edit or delete them yourself. Proposals
follow the retention period too, on the same cron pass that purges the log:
replays stored on them lose their query text after it (only the counts
stay), and a pending or rejected proposal older than the retention period is
deleted once the log no longer holds its query (an AI draft's rationale goes
with it). Pending ones are deleted rather than blanked because a proposal
without its query cannot be replayed or reviewed; one whose query people
still search for stays. Approved proposals stay: they became configuration.
A label taken from a logged query that holds digits or a redaction token is
replaced by "Proposal N" before it reaches exported configuration.

With the AI submodule the redacted query leaves the site for your AI
provider, which has its own retention; read its terms before turning on
drafting.

Click tracking rate-limits each client with core flood control under a
keyed hash of the address, so the flood table never holds the address
itself. The click endpoint answers every request the same way whether or
not it was counted, so it cannot be used to learn what anyone searched for.


## Known limitations

- **Languages written without spaces** (Chinese, Japanese, Thai): synonym
  terms match whole, space-separated keys as typed, and "contains" rule
  triggers match whole space-separated words. A term inside an unsegmented
  query is not found, because word segmentation happens in the backend's
  tokenizer, after the expansion. Exact-match triggers and one-word queries
  work.
- **Search API Solr, "Multiple words with EDisMax"**: no synonyms. Search
  API Solr refuses nested key groups in that parse mode, and the flat list it
  does accept is written as `({!edismax ...}"a" "b")`, where Solr's nested
  parser reads only the first key (checked on SolrCloud 9.11), so an
  expansion would find less, not more. Such searches are sent as typed and
  never fail because of a synonym. Every other parse mode Search API Solr
  offers is expanded, except "Keywords with operators", which Search API Solr
  itself does not support.
- **Solr's 1,024 clause limit**: a query with many synonyms is trimmed, not
  failed, to stay under the clause limit (see Architecture).
- **Database backend**: a synonym that shares a word with the query ("cell
  phone" and "mobile phone") is written so no word occurs twice, because the
  backend drops repeated words; where that cannot be done the synonym is
  skipped.
- **Synonym sets are not chained.** With {tv, television} and {television,
  telly}, `tv` finds television but not telly; put all three in one set. Nor
  are inflected forms expanded: with {couch, sofa} and a stemmer, `couches`
  finds couches, not sofas. Add the forms as terms.
- **Highlighting and facets.** Search API's highlighter reads the keys as
  typed, so a synonym's match is not highlighted. A pinned item is added to
  the results after the backend ran, so it carries no excerpt and is not
  counted in facet totals.
- **Pins are item IDs, which are environment-specific.** `entity:node/12:en`
  on a development site is another node in production after a configuration
  import, and each language of a translated item needs its own pin.
- **Replays.** A replay reproduces the page it was logged from through that
  page's Views display; queries from other sources run on the index with no
  extra filters, and a replay compares the first results only.
  Other analytics see the replay's searches too: they carry the tag
  `QueryOptions::REPLAY_TAG` and the search ID `search_api_relevance:replay`,
  so a Search API Stats-style subscriber can skip them.
- **Elasticsearch and OpenSearch** backends get the nested form, which their
  query builders read as written. Nothing here ran them.
- **Reports aggregate the log rows** on every page view. They are fast at the
  sizes measured (see Performance); a busy site should keep retention short
  and the daily limit and sample rate in place.


## API

- **Events**: `SearchApiRelevanceEvents::QUERY_LOG` (change or skip a log
  entry) and `SearchApiRelevanceEvents::PROPOSAL_APPROVED`. See
  `search_api_relevance.api.php`.
- **Hook**: `hook_search_api_relevance_query_operations_alter()` adds
  operations to the zero-result report.
- **Query options** (`QueryOptions`): `SKIP_LOG`, `DISABLE_SYNONYMS`,
  `DISABLE_RULES` for your own queries, and `LANGCODE` to say which
  language's synonym sets apply when the query does not say so itself.
- **Theming**: the summary figures on the reports and the review page
  render through `search-api-relevance-stats.html.twig`; copy it into a
  theme to change the markup. Everything else is core render elements
  (tables, forms, containers), styled by the admin theme. The only
  front-end output is the click tracking wrapper, a core `container`. The
  click script counts a result by its row (a `.views-row`, or an element you
  mark with `data-search-api-relevance-row`, or the repeating element around
  the link), so a teaser with several links is one result.
- **Services**: `ProposalManager` (create, replay, approve, reject),
  `ReplayRunner` (replay any `Overlay` of unsaved synonym sets and rules),
  `ReplayScrubber` (remove logged queries from stored replays),
  `ReportRepository` (the report numbers), `Sampler` (replace to change
  sampling).
- **Processors**: `search_api_relevance_synonyms` and
  `search_api_relevance_rules`.


## Architecture

Read from the Search API 1.43, Drupal 11.4 and AI 1.5 sources.

**Logging.** A subscriber on `search_api.processing_results` (priority
-100, after other result alterations) builds one entry per executed search
and puts it in a request-scoped buffer. The buffer is tagged
`needs_destruction`, so the single multi-row insert happens on
`kernel.terminate`, which PHP-FPM and LiteSpeed reach after the response is
sent; on other server APIs it runs at the very end of the request, still one
statement. Nothing depends on a host, a file system or an environment
variable.
Duplicate executions of one search in a request are logged once. Searches
without keys, internal queries (replays, pin checks, autocomplete by
default), aborted queries and crawler requests are skipped.

**Keys.** `KeysNormalizer` flattens Search API's parsed key trees, applies
Unicode NFKC, strips control and invisible format characters and quotation
marks, lower-cases and collapses whitespace. The same normalization feeds
logs, rule triggers and synonym matching, so "TV", " tv " and the full-width
"ＴＶ" are one query. Rule matching alone also drops the sentence and bracket
punctuation around each word (`KeysNormalizer::foldForMatching()`), on the
query and the triggers alike; the log keeps the text as typed.

**Synonyms.** The processor runs first in `preprocess_query` (weight -50),
so the alternatives are tokenized, lower-cased and stemmed like the typed
keys. It rewrites Search API's parsed keys, never a backend's query syntax,
in one of two forms, because backends read nested keys differently:

- **Nested** (every backend other than Solr and the database backend): a
  matched term T becomes the group (T OR A OR B), so "oak couch" becomes
  `oak (couch OR sofa)`.
- **Factored** (database backend, automatically): the same nested form
  whenever the backend reads it right. The backend removes every word it
  has already seen anywhere in the keys, even across OR branches, so a
  synonym that shares a word with the query ("cell phone", "mobile phone")
  would lose it and find anything with "mobile". When a word would repeat,
  the alternatives are rewritten so each word occurs once ("(cell OR mobile)
  phone", or just "notebook" for `laptop notebook` with laptop to notebook),
  and where that cannot be done the synonym is skipped.
- **Alternatives** (Search API Solr and backends built on it): Search API
  Solr marks plain words as required but joins a nested group to them
  without `+`, so `oak (couch OR sofa)` would find anything with oak, couch
  or sofa. It reads `(oak couch) OR (oak sofa)` correctly, so for Solr the
  query becomes a list of alternatives. A query with only one expanded word
  and nothing else stays nested. Alternatives multiply with each expanded
  word, and Solr refuses a query past 1,024 clauses, where each term is
  written once per fulltext field **and per language** (every site language
  for a Views query, plus the language-independent field), twice for a term
  inside a multi-word alternative. So the clauses are counted from the real
  thing: the keys are flattened by Search API Solr's own function with the
  field names the backend will use, and fewer synonyms are added until the
  count is within "Most Solr clauses per query" (640 by default, leaving room
  for what the backend adds). Measured on SolrCloud 9.11 the count equals the
  number Solr checks.
- **None** (Solr, EDisMax parse mode): the keys are left as typed.

"Query form" on the processor chooses automatically by backend class; it
can be set by hand for a third-party backend that behaves like Solr, and
refuses alternatives on the database backend. The compiled
map lives in `cache.default`, tagged with the synonym set list tag, and a
cache tags invalidator drops in-process copies when a set changes. A budget
(default 20) caps the alternatives one query can gain.

**Pins and boosts** happen in three steps, because each needs a different
moment:

1. `preprocess_query`: match rules against the typed query, record a plan.
2. `search_api.query_pre_execute` at priority -100, after facets added
   their filters: exclude the pins and the hidden items from the natural
   results and set the backend range, planned as if every pin may show.
3. `postprocess_query`, before highlighting: check the pins with a
   filter-only copy of the finished query sent straight to the backend (no
   processors, no events, no results cache, so nothing recurses or disturbs
   facets). Only here does the query carry every filter: Search API runs the
   `search_api.query_pre_execute.TAG` listeners and the query alter hooks
   after step 2, and a filter they add binds the pins too. Then put the
   eligible pins on top, re-rank the boost window and add the pins to the
   result count. When fewer pins passed than were planned for, or the range
   changed after planning (Views' Search API cache plugins run the
   pre-execute step early to build their cache key and set the pager's
   range afterwards), this step plans again and fetches the right natural
   slice with one more backend query.

`RankingPlan` computes the range: final position p is pin p while p is
below the pin count P, otherwise natural result p - P. Boosts re-order only
the first W natural results (the re-rank window, default 50), so pages past
the window are fetched exactly as without boosts; pages inside it fetch the
window. A unit test checks every page of thousands of combinations against
a reference that builds the whole list.

**Replay.** `ReplayRunner` reads the most searched queries (and the
proposal's own query first), runs each twice through the normal Search API
pipeline, once plain and once with the candidate as an `Overlay` query
option, tagged so nothing is logged. Where the log says the query came from
a Views display, it is run through that display (its exposed keyword filter
set, its other filters in force); otherwise on the index. The account is a
stand-in for the configured role, and the report records how many items that
account can see, so a replay that saw nothing is refused at approval. It stops
at a query count and a time budget checked between queries, both clamped to
the bounds in the config schema.

**Proposals** are content entities, not config: they are created at
runtime, often by a model, and must never ride along in a config export.
Approving creates the config entity. `ProposalManager` enforces the rules
(pending only, current replay required, payload revalidated), so Drush and
the AI submodule cannot bypass them. A proposal's replay stores a SHA-256
hash of the payload; any edit makes it stale. The review page also carries a
token over the payload and the replay it shows, and approval from that page
is refused when the token no longer matches.

**Reports** aggregate in SQL with estimates `SUM(100 / sample_rate)`, so a
changed sample rate never distorts history. Only the first results page of a
search counts as a search: paging through five pages, or toggling a facet,
asks no new question. Stored keys use a binary collation, so "cafe" and "café"
are two queries on MySQL and MariaDB as they are on SQLite and PostgreSQL.
Daily trends group rows into 15-minute UTC buckets in SQL (portable across
MySQL, PostgreSQL and SQLite)
and assign them to local days in PHP; every real UTC offset is a multiple of
15 minutes, so 23-, 23.5- and 25-hour days come out exact.

**Click tracking** wraps the rows of Search API views in a marked container
during `preprocess_views_view`. Everything on it depends on view
configuration, the page offset and settings, so it is cache-safe. The
script sends `navigator.sendBeacon()` with form-encoded data (no preflight)
to an endpoint that only counts clicks for searches the log has seen in the
last day.

**AI submodule.** `PromptBuilder` puts the redacted query into the message
as JSON data and asks for structured JSON output; `ResponseParser` reads
the reply defensively. Every candidate term is searched on the index
(`ReplayRunner::search()`), and only terms with results enter the proposal.
The chat call goes through drupal/ai's provider proxy, so its events,
guardrails and hostname filter apply.


## Performance

Measured by `PerformanceBudgetTest` on the database backend (MariaDB 11.8,
10,000 indexed items, 3,000 synonym sets, 1,000 ranking rules, 1,000,000
logged searches over 120 days) on a shared, heavily loaded test machine, so
real sites should do better:

| Operation | Measured |
|---|---|
| Logging work during a search | 0.03 ms, and no database query |
| Writing the log | one multi-row insert per request, after the response |
| Synonym expansion, warm cache | no database query |
| Compiling 3,000 synonym sets | 0.11 s, once per cache miss |
| Rule matching, 1,000 rules | 0.004 ms (index lookups, not a scan) |
| A search with two pins | one extra filter-only backend query (two when a filter leaves a pin out) |
| Reports over 30 days (250,000 rows) | 0.2 to 0.4 s each |
| Replay of 50 queries on 10,000 items | 3.8 s |
| Purge | about 18,000 rows per second, 5 s per cron run |
| Erasure | chunks of 1,000 rows, four seconds per batch request |

The test asserts the query counts exactly, so a regression fails the suite.
These are single-site, one-million-row figures; the reports read the raw rows,
so they grow with the log. The daily limit, the sample rate and the retention
period are what keep the log to a size they stay fast at. A rollup table is
not built (see the build report).

## Similar projects

- [Search API Synonym](https://www.drupal.org/project/search_api_synonym)
  manages synonyms and exports them as Solr `synonyms.txt` files for
  index-time or Solr-side use. Search API Relevance applies synonyms at query
  time inside Search API, on the database backend and Search API Solr, and
  needs no file deployment or reindex.
- [Search API Stats](https://www.drupal.org/project/search_api_stats) logs
  keywords, result counts and timings together with the user ID and session
  ID, and shows a top search phrases block. Search API Relevance stores no
  identifiers, redacts personal data, and adds zero-result triage,
  click-through, trends and the tuning loop.
- [Search API Autocomplete](https://www.drupal.org/project/search_api_autocomplete)
  suggests queries while typing; its requests are excluded from the log by
  default. The two work together.


## Troubleshooting

- **Reports stay empty.** Check that logging is on, the index is selected
  (or none is, which logs all), and the searches have keys. Searches by
  crawlers and internal queries are skipped. Entries are written at the end
  of the request; under `drush` they are written when the command ends.
- **Popular searches look rare.** "Count every search" is off (the default),
  so repeats answered by a cache are not counted. Turn it on if search pages
  are not cached at the edge and exact counts matter.
- **A synonym or ranking rule has no effect.** Enable the matching
  processor on the index (the status report lists indexes that lack it).
  Pins and boosts apply only while results are sorted by relevance. Check
  the parse mode: "Direct query" keys are never expanded, and with Search API
  Solr's EDisMax mode nothing is.
- **A search on Solr says "An error occurred while searching".** Look in the
  Search API Solr log for "too many nested clauses"; lower "Most Solr clauses
  per query" or "Maximum alternatives per query" on the synonyms processor.
- **A pin does not show.** The item must pass the search's filters and
  access checks, exist in the index, and the results must be sorted by
  relevance. Search API item IDs include the language
  (`entity:node/12:en`): on a multilingual site, pin each translation that
  should show.
- **An approved synonym disappeared after a deploy.** A configuration import
  removed it. Export configuration after approving, or exclude the
  `search_api_relevance.synonym_set.*` and `search_api_relevance.rule.*`
  config with Config Ignore.
- **The replay stopped early.** It hit its time budget; raise it in the
  settings or run `drush search-api-relevance:replay` with
  `--time-limit=120`.
- **"Purge backlog" in the status report.** Retention was shortened on a big
  log; cron catches up a few seconds at a time, or run
  `drush search-api-relevance:purge`.


## FAQ

**Q: Does it slow down searches?**
A: Logging does only in-memory work during the request and one insert after
the response. Out of the box it does not touch caching: search pages stay
cacheable by Drupal's page cache and by Varnish or a CDN, and searches those
caches answer are not counted. "Count every search" trades that away for
exact counts. Expansion and rule matching are array lookups. Pins add one
filter-only backend query when a rule with pins matches, and one more when
the search's filters leave a pin out. See Performance.

**Q: Does it work with Solr?**
A: Yes, and it is tested against SolrCloud 9 with Search API Solr's
configset (`SolrBackendTest`, run with `SEARCH_API_RELEVANCE_SOLR` set to a
collection URL), in every parse mode Search API Solr offers and with up to
six languages. Everything works on Search API's own query objects; the
Solr-specific steps are the query form and the clause count for synonyms
(see Architecture), chosen automatically. "Multiple words with EDisMax" gets
no synonyms (see Known limitations).
Elasticsearch and OpenSearch backends get the nested form, which their query
builders read as written; they are not tested here.

**Q: Can the AI change my search on its own?**
A: No. It can only create proposals. A person with the administer permission
must replay and approve each one.

**Q: What is sent to the AI provider?**
A: The query, redacted again, the index label and the site language.
Nothing about other visitors.

**Q: Why are synonyms and rules configuration, but proposals content?**
A: Approved tuning should be reviewed and deployed like any configuration.
Proposals are runtime drafts and must never travel in a config export.


## Maintainers

- Dane Petersen - [deadnorth](https://www.drupal.org/u/deadnorth)
