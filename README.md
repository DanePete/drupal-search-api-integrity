# Search API Integrity

Search API says an index is "100% indexed" because its own tracker table says
so. That table lives in the database. Clone the database to another
environment, rebuild the site, change the Solr schema or lose the server, and
the backend can hold something quite different. Search API's status pages
still report that all is well.

Search API Integrity checks each index against what its backend really holds
and repairs the drift. Each repair is scoped as narrowly as the problem
allows.

- **Stale site-hash documents** (Solr). Search API Solr stamps every document
  with the site's hash, but searches only filter on it when "Retrieve results
  for this site only" is ticked. After a database clone or a site rebuild,
  the old hash's documents keep appearing in results, and no "Clear all
  indexed data" can reach them. Each hash is reported with its document count
  and when it was last written. The module deletes exactly
  `+index_id:X +hash:Y`, never `*:*`.
- **An empty or lagging backend** while the tracker says everything is
  indexed, for example a cloned database pointing at a fresh core. Repair:
  queue everything again, or only the missing items.
- **Orphaned documents** of items that no longer exist, found by sampling and
  removed by a full scan.
- **A tracker out of step** with the content: untracked documents, tracked
  items that no longer exist, and content the tracker never saw.
- **Outdated documents** (Solr): content that changed after its document was
  written while the tracker says it is indexed, as after a direct database
  update or an import with hooks off.
- **Solr schema problems**: an outdated or non-Drupal configset, and the fields
  Solr will reject every write for after a schema change ("cannot change
  field … to inconsistent index options"). These are found by comparing the
  Luke handler's schema flags with its segment flags.
- **Indexes on missing, disabled or unreachable servers**, and indexing that
  has stalled.

The results appear in an *Integrity* tab on every index, an overview of all
indexes, a status report entry, and `drush search-api-integrity:check`. The
Drush command prints JSON and exits non-zero, so deploy and post-clone scripts
can stop or repair.

## Requirements

- Drupal 11.3 or later, or Drupal 12.
- [Search API](https://www.drupal.org/project/search_api) 1.40 or later.
- Optional: [Search API Solr](https://www.drupal.org/project/search_api_solr)
  4.4 or later, for the Solr checks (site hashes, schema, index options).
- Optional: Drush 13 or 14, for the commands.

The database backend and every other backend are supported too. Other
backends (Elasticsearch, OpenSearch, Typesense and so on) are checked through
ordinary Search API queries; see "What each backend supports" below.

## Installation

Install as you would normally install a contributed Drupal module. For
further information, see
[Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).

```bash
composer require drupal/search_api_integrity
drush en search_api_integrity
```

## Configuration

*Configuration » Search and metadata » Search API integrity » Settings*
(`/admin/config/search/search-api/integrity/settings`), for users with
"Administer Search API":

- **Sample size** (default 200): how many items each check looks up in each
  direction. A check costs the same on 1,000 items as on 1,000,000. With 200
  items, a problem affecting 1.5% of an index is found with 95% confidence.
  0 compares counts only: the tracker's indexed count against the backend's,
  reported as `count_gap`, but missing items, orphans and untracked documents
  are not looked for (an info finding says so).
- **Tolerance** (default 1%): below this share, discrepancies are reported as
  information. Stale hashes in search results and an empty backend are always
  errors.
- **Scheduled checks** (default hourly): cron checks every index at most this
  often, stores the results for the status report and logs changes in
  health. An index that has never been checked in this environment is checked
  on the next cron run, whatever the interval.
- **Stalled indexing** (default 24 hours): items waiting longer than this are
  reported.
- **Status report live checks** (default 5): when an index has no check from
  this environment, for example right after a database clone, the status
  report checks up to this many indexes itself.
- **Live-site guard** (default 24 hours): documents under another site hash
  that was written to within this time, or at a time nobody can tell, probably
  belong to a live site sharing the core. They are reported
  (`active_other_hash`) but never offered as a repair; deleting them takes an
  explicit confirmation (*Review deletion* in the Integrity tab's site hash
  table, then a checkbox; `--include-recent` in Drush). 0 turns the guard
  off.
- **Site hashes of other live sites**: if several live sites share a Solr core
  on purpose, list their hashes. Their documents are then reported as
  information and can never be deleted from this site.

Permissions:

- *View Search API integrity reports* (restricted, because it shows site
  hashes and backend URLs) lets a user run checks and see results.
- *Repair search indexes* (restricted) lets a user delete stale and orphaned
  documents and queue items. Users with "Administer Search API" can do both.

## Usage

### In the browser

- Each index has an **Integrity** tab. It checks the index there and then; a
  stored "all clear" is exactly what this module distrusts. The tab shows the
  findings, the three accounts of the index (tracker, content, backend), the
  documents per site hash, and the sample checks with example item IDs. Each
  finding links to its repair and shows the matching Drush command.
- Every repair asks for confirmation; the two that delete documents show
  live numbers first: what will be deleted, and what is left alone. Scans run
  in batches.
- The **overview** (*Configuration » Search and metadata » Search API
  integrity*) lists every index with its latest result from this environment.
  "Check all indexes now" checks them one batch step at a time.
- The **status report** has a "Search API integrity" entry.

### With Drush

```bash
# Check every index; prints a table, exits 1 on errors.
drush search-api-integrity:check

# One index, JSON for scripts, and fail on warnings too.
drush sapi-ic content --format=json --fail-on=warning

# Repairs. Each asks first, showing what it would touch; --yes answers in
# advance. Repairs that delete (delete-hash, delete-orphans) REFUSE to run
# without --yes when there is no interactive terminal (a script, cron,
# "ssh host drush ... </dev/null"): they exit with code 2 and delete nothing.
drush search-api-integrity:repair content delete-hash --hash=x7k2p9
drush search-api-integrity:repair content reindex
drush search-api-integrity:repair content requeue-missing
drush search-api-integrity:repair content delete-orphans

# Look first: --dry-run scans and says what would happen, and changes nothing.
drush search-api-integrity:repair content delete-orphans --dry-run
drush search-api-integrity:repair content delete-hash --hash=x7k2p9 --dry-run

# A hash written to within the live-site guard needs --include-recent as well.
drush search-api-integrity:repair content delete-hash --hash=x7k2p9 \
  --include-recent --yes

# Only the non-destructive repairs the current findings call for.
drush search-api-integrity:repair content auto --yes
```

Exit codes: `0` when nothing reaches `--fail-on` (default `error`), `1` when
something does or a repair failed, `2` for invalid input. `--no-store` leaves
the stored results alone, and `--sample-size=N` overrides the setting.

### After a database clone

A cloned database brings the source environment's tracker, its stored
integrity results and, with Solr, the source's site hash. Run this on the
target after every clone, as a hook of your hosting platform or deploy tool:

```bash
#!/usr/bin/env bash
# post-db-clone.sh: run after copying a database onto this environment.
set -u
drush cache:rebuild
if ! drush search-api-integrity:check --format=json > /tmp/integrity.json; then
  # Re-queue what an empty or lagging core is missing. Never deletes.
  drush search-api-integrity:repair content auto --yes
  drush search-api:index content
  # Stale hashes need a person: they could be another live site's documents.
  drush search-api-integrity:check --fail-on=error || exit 1
fi
```

Nothing in it is specific to a host. Run it wherever your tooling copies
databases. A few examples:

- After `drush sql:sync` or a backup restore on any server.
- From a `post-import-db` hook with ddev, or a Lando event.
- From a `post-db-copy` cloud hook on Acquia Cloud.
- From a Quicksilver `clone_database` workflow hook on Pantheon.
- From the `deploy` hook after a sync on Platform.sh/Upsun.

## What each backend supports

| Check | Solr | Database | Other backends |
|---|---|---|---|
| Counts vs tracker vs content | yes | yes (exact table counts) | yes (search queries) |
| Missing items, re-queue only those | yes | yes | yes, where `search_api_id` conditions work |
| Orphans (sample, full-scan delete) | yes | yes | yes |
| Outdated documents (content changed after indexing) | yes | no (no write times) | no |
| Documents per site hash, delete one hash | yes | n/a (one database per site) | no |
| Schema version, index-option conflicts | yes | missing tables | no |
| Server unreachable | yes | yes (database errors) | yes |

"Other backends" is best effort, and has only been tested against an
in-memory stand-in, not a real Elasticsearch or OpenSearch. Counts and samples
come from search queries, so engines that cap result counts or paging depth
(Elasticsearch and OpenSearch stop at 10,000 results by default) can make
large indexes read short and stop an orphan scan from reaching the end. Every
such check carries a `limited_check` info finding saying so.

## Compatibility

- **Databases:** anything Drupal core supports (MySQL/MariaDB, PostgreSQL,
  SQLite). The module uses the database API only: random sampling uses each
  driver's `orderRandom()`. The tests run on SQLite and MariaDB; the
  drupal.org pipeline is set up to run them on MySQL, MariaDB, PostgreSQL and
  SQLite.
- **Hosting:** no host is assumed. Nothing is written to the file system, and
  no environment variable or service is required. The post-clone example
  above works anywhere Drush runs.
- **Solr:** SolrCloud and standalone cores, through any Search API Solr
  connector (standard, basic auth, SolrCloud, SolrCloud with basic auth, and
  hosted connectors built on them). Only Search API Solr's public backend API
  and plain Solr requests are used.
- **Themes and languages:** the admin pages are built from core render
  elements (tables, details, links, forms), so any admin theme styles them;
  the small stylesheet only adds severity colors and is not needed to read
  anything. Every string is translatable, numbers follow the interface
  language when PHP's intl extension is present, dates follow the site's date
  formats and time zone, and the stylesheet uses logical properties for
  right-to-left languages.
- **Multisite:** each site's documents in a shared Solr core are told apart by
  site hash; list the other live sites' hashes as trusted.
- **Drupal 12:** supported and tested. Search API 1.43 and earlier mark their
  database backend (`search_api_db`) as incompatible with Drupal 12, so on
  Drupal 12 that backend needs a release after 1.43 (or 8.x-1.x-dev). Solr
  and other backends are not affected.

## Architecture

The module asks three independent sources the same question: how many items
should this index hold, and are they there?

1. **The tracker** (Search API's `search_api_item` table): totals, indexed,
   waiting, and the oldest waiting change. This is all Search API itself
   reports.
2. **The content**: one aggregate query per entity datasource. It counts one
   item per enabled translation in each indexed bundle, which is exactly what
   Search API's entity datasource tracks. Nothing is loaded.
3. **The backend**, read by an **inspector plugin**
   (`Plugin/search_api_integrity/inspector`, attribute `#[IntegrityInspector]`).
   The most specific inspector whose `applies()` accepts the backend is used:
   - `solr` sends one JSON-facet request over the whole collection (hash →
     index ID → count, plus `max(timestamp)` per bucket). It also reads the
     schema version and makes a Luke request.
   - `database` reads the database backend's tables directly.
   - `generic` uses ordinary Search API queries, tagged `server_index_status`
     like Search API's own "Server index status" count.

The checker then **samples in both directions**:

- *Tracker → backend*: random indexed items are looked up in the backend.
  Absent items are loaded and run through the index's processors, because
  items a processor rejects (unpublished content) are tracked as indexed but
  never reach the backend. Search API removed its own warnings about count
  differences years ago because it could not tell these apart. Absent items
  that no longer load are reported as stale tracker rows, not missing
  documents. On Solr, present items are also compared with the document's
  write time: content changed more than a minute after its document was
  written, and after the tracker last heard of a change, while the tracker
  calls it indexed, is reported as outdated. Search API Solr stamps a
  document with the time its indexing run started, so an edit made during a
  long run is not mistaken for one made behind Drupal's back.
- *Backend → content*: random documents are checked against the datasources
  and the tracker. Items that no longer load are orphans; items that exist
  but are not tracked are "untracked".

Estimates are extrapolated from the sample. When nothing was found, the
report gives the 95% upper bound (the "rule of three"), so a clean sample is
never mistaken for proof. Items are loaded through the datasources, never
`Index::loadItemsMultiple()`, which deletes unloadable items from the tracker
and the server as a side effect. Checks are read-only.

**Findings** have a stable code (`stale_hash`, `backend_empty`,
`items_missing`, `items_outdated`, `orphans`, `untracked_documents`,
`tracker_stale`,
`tracker_out_of_step`, `rejected_items`, `index_options_conflict`,
`schema_outdated`, `schema_incompatible`, `storage_missing`,
`backend_unavailable`, `backend_missing`, `server_missing`, `server_disabled`,
`index_disabled`, `tracker_missing`, `indexing_stalled`, `backend_ahead`,
`pending_tasks`, `read_only`, `read_only_empty`, `other_site_hash`,
`active_other_hash`, `site_hash_unfiltered`, `count_gap`, `not_sampled`,
`limited_check`, `schema_unchecked`, `luke_unchecked`, `datasource_missing`,
`check_failed`). Each also
has a severity (ok, info, warning, error), a message, structured details and,
where safe, a repair.

**Stored results are tied to the environment.** A result is stored with a
fingerprint of the database connection (from settings.php) and the effective
server configuration, with overrides applied. A cloned database's results do
not match and are ignored, so the status report never shows the source
environment's all-clear. The per-index tab always checks afresh. Routes load
indexes with config overrides, so the connection that settings.php sets per
environment is the one checked.

**A check that could not run is a finding, never green.** An unreachable or
unauthorized backend, a blocked schema or Luke request (`schema_unchecked`,
`luke_unchecked`), datasources that cannot load, a failed check: each is a
finding with severity warning or error. A report whose severity is only "info"
is shown as "not everything could be checked", not as an all-clear (on the
Integrity tab and in the status report), and a
stored report older than a few check intervals (a day when scheduled checks
are off) is not trusted by the status report.

**Repairs** (`RepairManager`):

- *Delete stale hash*: refuses the current hash, trusted hashes, hashes the
  index holds nothing under, and (unless explicitly confirmed) hashes that
  were written to within the live-site guard. It deletes
  `+index_id:X +hash:Y`, then counts again to report what really went, and
  removes the hash's streaming-expression checkpoints.
- *Reindex*: `Index::reindex()`, then the tracker directly if Search API's
  "has reindexed" state flag (which also travels with a cloned database) made
  that a no-op.
- *Re-queue missing*: scans the tracker by key and marks only the items the
  backend lacks.
- *Delete orphans*: scans the backend (Solr cursor marks, database keys,
  query offsets) and deletes documents whose items no longer load. It deletes
  directly rather than through Search API Solr's `deleteItems()`, which
  silently does nothing for an hour after an `index-parallel` run on an empty
  index. Other backends are asked directly too, not through Search API's
  server, which queues a delete that fails (or that waits behind an older
  failing task) and returns as if it had deleted. A delete the backend refuses
  stops the repair with its error; nothing is counted as deleted that was
  not.

Each repair takes a per-index lock and invalidates the
`search_api_list:INDEX` cache tag, as Search API does on its own deletes. It
then drops the stored result and dispatches an event. Scans run page by page
(Batch API in the browser, a loop in Drush). Each page is idempotent, so an
interrupted repair can simply be started again. A scan spans many requests, so
instead of a lock it holds a claim that every page renews: a second scan of the
same index (another operator's batch, or Drush) is refused until the first has
finished or has stopped for two minutes. A scan refuses to delete anything
from an index whose datasources cannot be loaded, because their documents would
all look like orphans.

**Where work happens.** Nothing runs on ordinary page requests. Work happens
on cron (at the configured interval), on the Integrity tab, the overview's
"check all" button, Drush, and on the status report only when no result from
this environment exists (bounded by a setting and by ten seconds). Cron stops
starting checks after two minutes and carries on with the indexes checked
longest ago at its next run. A single check on the Integrity tab cannot be cut
short: with a backend that is down, it waits for that backend's connection
timeout.

## API

- **Inspector plugins.** To support a backend in depth, add a class in
  `src/Plugin/search_api_integrity/inspector` of your module with the
  `#[IntegrityInspector]` attribute, usually extending `GenericInspector`, and
  a higher `weight`. Implement `applies()`, `inspect()` (counts and
  backend-specific findings) and whichever of the sampling, scanning and
  deleting methods your backend can do better than plain queries.
  `hook_search_api_integrity_inspector_info_alter()` alters the definitions.
- **An inspector for Elasticsearch or OpenSearch** (or Typesense and
  others) is a small plugin. Extend `GenericInspector`, which already
  counts and samples through Search API queries. Then override what the
  engine can do better:
  - `inspect()`: an exact count, a write timestamp per document, and
    engine-specific findings such as mapping conflicts.
  - `filterPresent()` and `scanItemIds()`: lookups by ID, and paging with a
    search-after cursor.
  - `indexedTimes()`: enables the outdated-document check.
  - `supportsSiteHashes()` and `deleteSiteHash()`: for engines that share an
    index between sites.

  ```php
  #[IntegrityInspector(
    id: 'acme_elastic',
    label: new TranslatableMarkup('Elasticsearch'),
    weight: 10,
  )]
  final class ElasticInspector extends GenericInspector {
    public function applies(BackendInterface $backend): bool {
      return $backend->getPluginId() === 'elasticsearch';
    }
  }
  ```
- **Events** (see `search_api_integrity.api.php`):
  - `SearchApiIntegrityEvents::INDEX_CHECKED` (`IndexCheckedEvent`) fires
    after a check. Add findings, remove accepted ones, or forward problems to
    alerting.
  - `SearchApiIntegrityEvents::REPAIR_PERFORMED` (`RepairPerformedEvent`)
    fires after a repair.
- **Services**: `search_api_integrity.checker` (`IntegrityChecker::check()`,
  `checkAndStore()`, `checkAll()`), `search_api_integrity.repair_manager`,
  and `search_api_integrity.report_store`. `IndexReport::export()` is the
  JSON shape Drush prints.
- **Logger channel**: `search_api_integrity`. Only changes in an index's
  health and performed repairs are logged, never personal data.

## Troubleshooting

### Stale site hash

Before deleting, ask whether another live site shares the core on purpose. The
module helps: documents of a hash written to within the last day (see the
live-site guard) are reported as `active_other_hash` and are not offered as a
repair. If another live site does share the core, add its hash to the
trusted site hashes. If the hash is old, delete it from the Integrity tab or
with `drush search-api-integrity:repair INDEX delete-hash --hash=HASH`;
`--dry-run` shows the count and the last write first. To delete a hash written
to recently, once you know no live site uses it, use *Review deletion* in the
site hash table and tick the confirmation box, or add `--include-recent`.

A site hash with characters other than letters, digits, hyphens and
underscores (one set by hand in settings.php) cannot be deleted from the
browser, only with Drush. Each environment accumulates its own stale hashes,
so check every environment separately. To stop new leftovers showing up in
results, tick "Retrieve results for this site only" on the Solr server. A
Search API Solr site hash set in settings.php
(`$settings['search_api_solr.site_hash']`) keeps the hash stable across
clones of the same environment.

### Empty backend after a clone

Queue everything for reindexing, then index:
`drush search-api-integrity:repair INDEX reindex`, then
`drush search-api:index INDEX`.
Verify with the check, not with `search-api:status`, which reads the tracker
and reports 100% both before and after.

### Index options conflict

Solr rejects every document that touches a field whose index options (offsets,
positions, term vectors, norms) changed in the schema while older segments
still hold the old ones. Deleting documents alone does not help: Lucene keeps
field information in the segments, and in the open index writer, until both
are gone. The sequence that works:

1. Deploy the current configset to the core. On SolrCloud, the Search API
   Solr Admin submodule can upload it (`drush search-api-solr:upload-configset
   SERVER`); hosted Solr services have their own command or form.
2. Delete every document that uses the field. Clearing the index is not
   enough if stale site hashes or other indexes on the same core still hold
   it. Delete those hashes first (see above).
3. Optimize the core, which merges away the deleted documents' segments.
4. Reload the core or collection (`drush search-api-solr:reload SERVER` with
   Search API Solr Admin), so the index writer reopens without the old field
   information. This is the step that is easy to skip.
5. Reindex.

The finding lists the affected fields and both flag sets. Luke reads one
replica, so on a multi-shard collection check each shard if the conflict seems
to come and go.

### A "could not be checked" finding

`schema_unchecked` and `luke_unchecked` mean Solr refused the schema-version
or Luke request, which hosted services sometimes do for a limited credential,
so schema problems and index-option conflicts were not looked for. Allow the
request, or accept that those two checks do not run for this server.
`index_options_conflict` is about the whole core: every index on it sees the
same conflict.

### The tab says "unknown" counts

The inspector could not count. The findings say why, for example missing
database tables or an unreachable server. For a backend without its own
inspector, counting relies on its search queries.

## FAQ

**Is this safe to run on production?** Yes. A check only reads, costs a
handful of backend queries plus loading up to twice the sample size of
items, and changes nothing until a repair is confirmed.

**Why sample instead of comparing everything?** So that a check costs the
same on a million items as on a thousand, and can run hourly on cron. The
repairs do scan everything, in batches.

**Why does "items missing" sometimes appear right after indexing?** Solr makes
new documents searchable after a commit. Within two minutes of a write, gaps
are reported as information, with a note to check again.

**Does it replace Search API Solr's status report checks?** No. Those check
the configset files against what the module would generate. This module adds
what the backend actually holds, the schema-against-segments conflict, and
checks that travel into Drush and JSON.

**Can it run with Elasticsearch or OpenSearch?** Yes, through Search API
queries: counts, missing items, orphans and unreachable servers. Site hashes
and schema checks need a dedicated inspector plugin.

## Maintainers

- Dane Petersen - [deadnorth](https://www.drupal.org/u/deadnorth)

Built and maintained by [Dead North](https://deadnorth.io), which also takes
on custom Drupal work. If this module saves you time, you can
[buy me a coffee](https://buymeacoffee.com/danepetersen).
