<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Check;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Event\IndexCheckedEvent;
use Drupal\search_api_integrity\Event\SearchApiIntegrityEvents;
use Drupal\search_api_integrity\Inspector\BackendFacts;
use Drupal\search_api_integrity\Inspector\InspectorInterface;
use Drupal\search_api_integrity\Inspector\InspectorManager;
use Drupal\search_api_integrity\Plugin\search_api_integrity\inspector\GenericInspector;
use Drupal\search_api_integrity\Repair\RepairType;
use Drupal\search_api_integrity\Report\EnvironmentFingerprint;
use Drupal\search_api_integrity\Report\Finding;
use Drupal\search_api_integrity\Report\IndexReport;
use Drupal\search_api_integrity\Report\ItemSample;
use Drupal\search_api_integrity\Report\ReportStore;
use Drupal\search_api_integrity\Report\Severity;
use Drupal\search_api_integrity\Report\TrackerFacts;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Compares what Search API believes with what the backend holds.
 *
 * A check is read-only. It gathers three independent accounts of an index
 * (the tracker, the content, the backend), samples items in both directions,
 * and turns disagreements into findings with a repair where one is safe.
 */
class IntegrityChecker {

  /**
   * Seconds after a write during which count gaps may be commit delay.
   *
   * Solr makes new documents searchable after a commit, usually within a
   * second but up to the core's autoCommit interval.
   */
  public const COMMIT_GRACE = 120;

  /**
   * Constructs an IntegrityChecker.
   */
  public function __construct(
    protected InspectorManager $inspectorManager,
    protected TrackerStatistics $trackerStatistics,
    protected ContentCounter $contentCounter,
    protected ItemSampler $sampler,
    protected EnvironmentFingerprint $fingerprint,
    protected ReportStore $reportStore,
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
    protected DateFormatterInterface $dateFormatter,
    protected EventDispatcherInterface $eventDispatcher,
    #[Autowire(service: 'logger.channel.search_api_integrity')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Checks every index on the site, in ID order.
   *
   * @param int|null $sample_size
   *   Items to sample in each direction, or NULL for the configured size.
   * @param bool $store
   *   Whether to store the reports (and log changes in health).
   * @param float|null $time_budget
   *   Seconds after which no further index is started (at least one always
   *   is), or NULL for no limit. Backends that are down can make a check
   *   wait for a connector timeout, so unattended runs bound their time.
   *
   * @return array<string, \Drupal\search_api_integrity\Report\IndexReport>
   *   Reports keyed by index ID, of the indexes that were checked.
   */
  public function checkAll(?int $sample_size = NULL, bool $store = TRUE, ?float $time_budget = NULL): array {
    $reports = [];
    /** @var \Drupal\search_api\IndexInterface[] $indexes */
    $indexes = $this->entityTypeManager->getStorage('search_api_index')->loadMultiple();
    ksort($indexes);
    if ($time_budget !== NULL) {
      // With a budget some indexes may wait for the next run, so the ones
      // checked longest ago (or never) go first and every index gets its turn.
      $checked_at = [];
      foreach (array_keys($indexes) as $index_id) {
        $checked_at[$index_id] = $this->reportStore->getAny((string) $index_id)->checkedAt ?? 0;
      }
      uksort($indexes, static fn (string|int $a, string|int $b): int => [$checked_at[$a], (string) $a]
        <=> [$checked_at[$b], (string) $b]);
    }
    $started = hrtime(TRUE);
    foreach ($indexes as $index) {
      if ($time_budget !== NULL && $reports && (hrtime(TRUE) - $started) / 1e9 >= $time_budget) {
        break;
      }
      $reports[(string) $index->id()] = $store ? $this->checkAndStore($index, $sample_size) : $this->check($index, $sample_size);
    }
    ksort($reports);
    return $reports;
  }

  /**
   * Checks an index, stores the report, and logs a change in its health.
   */
  public function checkAndStore(IndexInterface $index, ?int $sample_size = NULL): IndexReport {
    $previous = $this->reportStore->get($index);
    $report = $this->check($index, $sample_size);
    $this->reportStore->save($report);
    $this->logChange($index, $previous, $report);
    return $report;
  }

  /**
   * Checks one index without storing anything.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index, loaded with config overrides so the effective server
   *   connection is the one checked.
   * @param int|null $sample_size
   *   Items to sample in each direction, or NULL for the configured size.
   */
  public function check(IndexInterface $index, ?int $sample_size = NULL): IndexReport {
    $started = hrtime(TRUE);
    $settings = $this->configFactory->get('search_api_integrity.settings');
    $sample_size = max(0, $sample_size ?? (int) $settings->get('sample_size'));

    $state = new CheckState();
    try {
      $this->collect($index, $sample_size, $state);
    }
    catch (\Throwable $e) {
      $state->findings[] = new Finding(
        'check_failed',
        Severity::Error,
        new TranslatableMarkup('The check could not finish: @message', ['@message' => GenericInspector::safeMessage($e)]),
      );
    }

    $report = $this->buildReport($index, $state, $started, $state->findings);
    $event = new IndexCheckedEvent($index, $report, $state->findings);
    $this->eventDispatcher->dispatch($event, SearchApiIntegrityEvents::INDEX_CHECKED);
    return $this->buildReport($index, $state, $started, $event->getFindings());
  }

  /**
   * Gathers facts and findings into the check state.
   */
  protected function collect(IndexInterface $index, int $sample_size, CheckState $state): void {
    if (!$this->checkConfiguration($index, $state)) {
      return;
    }
    $server = $index->getServerInstance();
    assert($server !== NULL);
    if (!$this->checkDatasources($index, $state)) {
      return;
    }

    if ($index->hasValidTracker()) {
      $state->tracker = $this->trackerStatistics->collect($index);
    }
    else {
      $state->findings[] = new Finding(
        'tracker_missing',
        Severity::Error,
        new TranslatableMarkup('The tracker plugin "@tracker" of this index is not available, so nothing can be queued for indexing.', ['@tracker' => $index->getTrackerId()]),
      );
    }
    $state->content = $this->contentCounter->count($index);

    $inspector = $this->inspectorManager->getInspectorFor($server->getBackend());
    $state->inspectorId = $inspector->getPluginId();
    $backend = $inspector->inspect($index);
    $state->backend = $backend;
    if (!$backend->available) {
      $state->findings[] = new Finding(
        'backend_unavailable',
        Severity::Error,
        new TranslatableMarkup('The search backend of server "@server" did not answer, so searches on this index fail: @error', [
          '@server' => (string) $server->label(),
          '@error' => $backend->error ?? '',
        ]),
        ['endpoint' => $backend->endpoint],
      );
      return;
    }
    array_push($state->findings, ...$backend->findings);
    if ($backend->current === NULL) {
      // The inspector could not count (for example missing tables); its own
      // findings say why, and nothing below can be compared.
      return;
    }

    if ($index->isReadOnly()) {
      $state->findings[] = new Finding(
        'read_only',
        Severity::Info,
        new TranslatableMarkup('The index is read-only: this site does not write to its backend, so the backend was not compared with the tracker, and missing items, orphaned documents and site hashes were not checked.'),
      );
      // A consumer of a shared index still has dead search when the backend
      // holds nothing for it, whatever the tracker says.
      if (($backend->visible ?? $backend->current) === 0) {
        $state->findings[] = new Finding(
          'read_only_empty',
          Severity::Warning,
          new TranslatableMarkup('The index is read-only and the backend holds no documents for it, so every search on this index comes back empty. Whichever site writes to this index needs to index it again.'),
        );
      }
      return;
    }

    $settings = $this->configFactory->get('search_api_integrity.settings');
    $tolerance = (float) $settings->get('tolerance');
    $this->checkSiteHashes($backend, $state, (array) $settings->get('trusted_site_hashes'));
    $this->checkBackendCounts($index, $inspector, $backend, $state, $sample_size, $tolerance);
    $this->checkTracker($index, $state, $tolerance, (int) $settings->get('stalled_after'));
    $this->checkPendingTasks($index, $state);
  }

  /**
   * Reports datasources the index is configured with but cannot load.
   *
   * Their documents cannot be told from orphans, which is exactly why they
   * must never be treated as orphans: the module providing the datasource may
   * only be switched off for a deploy.
   *
   * @return bool
   *   FALSE when the index's datasources cannot be loaded at all, so nothing
   *   can be compared and the check stops here.
   */
  protected function checkDatasources(IndexInterface $index, CheckState $state): bool {
    try {
      $index->getDatasources();
    }
    catch (\Throwable $e) {
      // Search API throws for a configured datasource whose plugin is gone.
      $state->findings[] = new Finding(
        'datasource_missing',
        Severity::Error,
        new TranslatableMarkup('The datasources of this index cannot be loaded, so its items cannot be checked and no document is ever treated as an orphan or deleted. The module providing a datasource may be disabled: @error', ['@error' => GenericInspector::safeMessage($e)]),
      );
      return FALSE;
    }
    $missing = [];
    foreach (array_keys((array) $index->get('datasource_settings')) as $datasource_id) {
      if ($index->getDatasourceIfAvailable((string) $datasource_id) === NULL) {
        $missing[] = (string) $datasource_id;
      }
    }
    if ($missing) {
      $state->findings[] = new Finding(
        'datasource_missing',
        Severity::Error,
        new TranslatableMarkup('The index uses datasources that are not available: @datasources. The module providing them may be disabled. Their items cannot be loaded, so they are not checked, and their documents are never treated as orphans or deleted.', ['@datasources' => implode(', ', $missing)]),
        ['datasources' => $missing],
      );
    }
    return TRUE;
  }

  /**
   * Seconds within which another site hash counts as a live site.
   */
  protected function staleHashGrace(): int {
    return (int) ($this->configFactory->get('search_api_integrity.settings')->get('stale_hash_grace') ?? 86400);
  }

  /**
   * Reports disabled indexes and missing or disabled servers and backends.
   *
   * @return bool
   *   TRUE when the index is enabled on a usable server, so checks continue.
   */
  protected function checkConfiguration(IndexInterface $index, CheckState $state): bool {
    $server_id = $index->getServerId();
    $server = $server_id ? $index->getServerInstanceIfAvailable() : NULL;

    if (!$server_id) {
      $state->findings[] = new Finding(
        'server_missing',
        Severity::Warning,
        new TranslatableMarkup('The index has no server, so it is disabled and nothing is indexed or searched.'),
      );
      return FALSE;
    }
    if (!$server) {
      $state->findings[] = new Finding(
        'server_missing',
        Severity::Error,
        new TranslatableMarkup('The server "@server" of this index does not exist, so nothing is indexed or searched.', ['@server' => $server_id]),
      );
      return FALSE;
    }
    if (!$server->status()) {
      $state->findings[] = new Finding(
        'server_disabled',
        $index->status() ? Severity::Error : Severity::Warning,
        new TranslatableMarkup('The server "@server" of this index is disabled, so nothing is indexed or searched. Enable the server, then the index.', ['@server' => (string) $server->label()]),
      );
      return FALSE;
    }
    if (!$index->status()) {
      $state->findings[] = new Finding(
        'index_disabled',
        Severity::Info,
        new TranslatableMarkup('The index is disabled: it is not indexed and searches using it fail.'),
      );
      return FALSE;
    }
    if (!$server->hasValidBackend()) {
      $state->findings[] = new Finding(
        'backend_missing',
        Severity::Error,
        new TranslatableMarkup('The backend plugin "@backend" of server "@server" is not available; the module that provides it may have been uninstalled.', [
          '@backend' => $server->getBackendId(),
          '@server' => (string) $server->label(),
        ]),
      );
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Reports documents left under other site hashes.
   *
   * @param \Drupal\search_api_integrity\Inspector\BackendFacts $backend
   *   The backend facts.
   * @param \Drupal\search_api_integrity\Check\CheckState $state
   *   The check state.
   * @param array<mixed> $trusted
   *   Hashes of other live sites sharing the core.
   */
  protected function checkSiteHashes(BackendFacts $backend, CheckState $state, array $trusted): void {
    if ($backend->siteHash === NULL) {
      return;
    }
    $trusted = array_map('strval', $trusted);
    $grace = $this->staleHashGrace();
    foreach ($backend->siteHashes as $hash => $info) {
      $hash = (string) $hash;
      if ($hash === $backend->siteHash || $info['count'] < 1) {
        continue;
      }
      $last = $info['last_written'] !== NULL
        ? $this->dateFormatter->format($info['last_written'], 'custom', 'Y-m-d H:i')
        : (string) new TranslatableMarkup('unknown');
      $details = ['hash' => $hash, 'count' => $info['count'], 'last_written' => $info['last_written']];
      if (in_array($hash, $trusted, TRUE)) {
        $state->findings[] = new Finding(
          'other_site_hash',
          Severity::Info,
          new PluralTranslatableMarkup($info['count'],
            '1 document under site hash @hash belongs to another site sharing this core (listed in the settings as trusted).',
            '@count documents under site hash @hash belong to another site sharing this core (listed in the settings as trusted).',
            ['@hash' => $hash],
          ),
          $details,
        );
      }
      elseif ($backend->hashMayBeLive($hash, $this->time->getCurrentTime(), $grace)) {
        // Another site that is still writing to this core owns these, as far
        // as anything can tell. Never offered for deletion: the repair needs
        // an explicit confirmation that nothing live shares the core.
        $state->findings[] = new Finding(
          'active_other_hash',
          $backend->filtersBySiteHash ? Severity::Warning : Severity::Error,
          new PluralTranslatableMarkup($info['count'],
            '1 document of this index was written under another site hash, @hash (last written @date), recently enough that a live site probably still writes it. If another live site shares this core on purpose, list @hash under the trusted site hashes in the settings. It is not offered as a repair: if that site is gone, make sure of it, then delete it and confirm that no live site uses the hash (Review deletion in the site hash table, or --include-recent with Drush).',
            '@count documents of this index were written under another site hash, @hash (last written @date), recently enough that a live site probably still writes them. If another live site shares this core on purpose, list @hash under the trusted site hashes in the settings. They are not offered as a repair: if that site is gone, make sure of it, then delete them and confirm that no live site uses the hash (Review deletion in the site hash table, or --include-recent with Drush).',
            ['@hash' => $hash, '@date' => $last],
          ),
          $details,
        );
      }
      elseif ($backend->filtersBySiteHash) {
        $state->findings[] = new Finding(
          'stale_hash',
          Severity::Warning,
          new PluralTranslatableMarkup($info['count'],
            '1 document of this index was written under another site hash, @hash (last written @date). Searches here do not show it, but Search API can never update or clear it. A database clone or site rebuild leaves such documents behind, and no site has written to it for a while.',
            '@count documents of this index were written under another site hash, @hash (last written @date). Searches here do not show them, but Search API can never update or clear them. A database clone or site rebuild leaves these behind, and no site has written to them for a while.',
            ['@hash' => $hash, '@date' => $last],
          ),
          $details,
          RepairType::DeleteHash,
          ['hash' => $hash],
        );
      }
      else {
        $state->findings[] = new Finding(
          'stale_hash',
          Severity::Error,
          new TranslatableMarkup("@count documents of this index were written under another site hash, @hash (last written @date). They appear in this site's search results, but Search API can never update or clear them: 'Clear all indexed data' only deletes the current hash. A database clone or site rebuild leaves these behind, and no site has written to them for a while.", [
            '@count' => $info['count'],
            '@hash' => $hash,
            '@date' => $last,
          ]),
          $details,
          RepairType::DeleteHash,
          ['hash' => $hash],
        );
      }
    }
    if (!$backend->filtersBySiteHash && ($state->hasFinding('stale_hash') || $state->hasFinding('active_other_hash'))) {
      // Deleting cures today's leftovers; filtering prevents the next ones
      // from reaching results after the next clone.
      $state->findings[] = new Finding(
        'site_hash_unfiltered',
        Severity::Info,
        new TranslatableMarkup("To keep documents of other site hashes out of this site's results in future, tick 'Retrieve results for this site only' in the settings of the Solr server."),
      );
    }
  }

  /**
   * Compares the backend's documents with the tracker, both ways.
   */
  protected function checkBackendCounts(IndexInterface $index, InspectorInterface $inspector, BackendFacts $backend, CheckState $state, int $sample_size, float $tolerance): void {
    $tracker = $state->tracker;
    $current = (int) $backend->current;
    $recent_write = $backend->lastWrite !== NULL && ($this->time->getCurrentTime() - $backend->lastWrite) < static::COMMIT_GRACE;

    if ($sample_size === 0) {
      $state->findings[] = new Finding(
        'not_sampled',
        Severity::Info,
        new TranslatableMarkup('Sampling is turned off (sample size 0): only counts were compared, so missing items, orphaned documents and untracked documents were not looked for.'),
      );
    }

    $sample = NULL;
    if ($tracker && $tracker->indexed > 0 && $sample_size > 0) {
      $state->samples['missing'] = $sample = $this->sampler->sampleMissing($index, $inspector, $tracker->indexed, $sample_size);
      if ($sample) {
        $this->reportMissing($tracker, $current, $sample, $state, $tolerance, $recent_write);
      }
    }
    if ($tracker && $tracker->indexed > 0 && !$sample) {
      // Without a sample (sampling is off, or the tracker keeps no table to
      // draw one from), counts are all there is. An empty backend is
      // unambiguous; a shortfall is not, because items the index's
      // processors exclude are tracked as indexed but never stored.
      $gap = $tracker->indexed - $current;
      if ($current === 0) {
        $state->findings[] = $this->backendEmptyFinding($tracker);
      }
      elseif ($gap > 0 && $this->exceeds($gap, $tracker->indexed, $tolerance)) {
        $args = [
          '@indexed' => $tracker->indexed,
          '@current' => $current,
          '@gap' => $gap,
        ];
        $state->findings[] = new Finding(
          'count_gap',
          $recent_write ? Severity::Info : Severity::Warning,
          $sample_size === 0
            ? new TranslatableMarkup('The backend holds fewer documents for this site than the tracker marks as indexed: @current against @indexed, @gap short. Sampling is off, so this check cannot tell missing items from items the index excludes on purpose (unpublished content, for example). Turn sampling on to find out.', $args)
            : new TranslatableMarkup("The backend holds fewer documents for this site than the tracker marks as indexed: @current against @indexed, @gap short. This index's tracker keeps no table to sample from, so this check cannot tell missing items from items the index excludes on purpose (unpublished content, for example).", $args),
          ['indexed' => $tracker->indexed, 'current' => $current],
          RepairType::RequeueMissing,
        );
      }
    }

    if ($current > 0 && $sample_size > 0) {
      $state->samples['orphans'] = $sample = $this->sampler->sampleOrphans($index, $inspector, $current, $sample_size);
      $this->reportOrphans($sample, $state, $tolerance);
    }

    if ($tracker && $current > $tracker->total && !$state->hasFinding('orphans') && !$state->hasFinding('untracked_documents')) {
      $extra = $current - $tracker->total;
      $state->findings[] = new Finding(
        'backend_ahead',
        $this->exceeds($extra, max(1, $tracker->total), $tolerance) ? Severity::Warning : Severity::Info,
        new TranslatableMarkup('The backend holds more documents for this site than the tracker knows items: @current against @total, @extra over. No orphan turned up in the sample; nested child documents or another site using the same site hash can explain the difference.', [
          '@current' => $current,
          '@extra' => $extra,
          '@total' => $tracker->total,
        ]),
        ['current' => $current, 'tracker_total' => $tracker->total],
      );
    }
  }

  /**
   * Turns the "missing" sample into findings.
   */
  protected function reportMissing(TrackerFacts $tracker, int $current, ItemSample $sample, CheckState $state, float $tolerance, bool $recent_write): void {
    $details = $sample->export();
    $missing = $sample->count('missing');

    if ($current === 0) {
      if ($missing > 0 || $sample->sampled === 0) {
        $state->findings[] = $this->backendEmptyFinding($tracker, $details);
        return;
      }
    }
    elseif ($missing > 0) {
      $percent = $sample->percent('missing');
      $severity = match (TRUE) {
        $recent_write => Severity::Info,
        $percent >= 50 => Severity::Error,
        $percent > $tolerance => Severity::Warning,
        default => Severity::Info,
      };
      $state->findings[] = new Finding(
        'items_missing',
        $severity,
        $recent_write
          ? new PluralTranslatableMarkup(
            $sample->estimate('missing'),
            '1 of the @indexed items the tracker marks as indexed was not found in the backend (@checked). The backend was written to moments ago, so this may only be the commit delay; check again in a few minutes.',
            '@count of the @indexed items the tracker marks as indexed were not found in the backend (@checked). The backend was written to moments ago, so this may only be the commit delay; check again in a few minutes.',
            ['@indexed' => $tracker->indexed, '@checked' => $this->checkedNote($sample, 'missing')],
          )
          : new PluralTranslatableMarkup(
            $sample->estimate('missing'),
            '1 of the @indexed items the tracker marks as indexed is missing from the backend (@checked), so searches cannot find it.',
            '@count of the @indexed items the tracker marks as indexed are missing from the backend (@checked), so searches cannot find them.',
            ['@indexed' => $tracker->indexed, '@checked' => $this->checkedNote($sample, 'missing')],
          ),
        $details,
        RepairType::RequeueMissing,
      );
    }

    if ($sample->count('gone') > 0) {
      $state->findings[] = new Finding(
        'tracker_stale',
        $sample->percent('gone') > $tolerance ? Severity::Warning : Severity::Info,
        new PluralTranslatableMarkup(
          $sample->estimate('gone'),
          '1 item the tracker marks as indexed no longer exists (@checked). It inflates the indexed count; rebuilding the tracking information removes it.',
          '@count items the tracker marks as indexed no longer exist (@checked). They inflate the indexed count; rebuilding the tracking information removes them.',
          ['@checked' => $this->checkedNote($sample, 'gone')],
        ),
        $details,
        RepairType::RebuildTracker,
      );
    }
    if ($sample->count('outdated') > 0) {
      $state->findings[] = new Finding(
        'items_outdated',
        $sample->percent('outdated') > $tolerance ? Severity::Warning : Severity::Info,
        new PluralTranslatableMarkup(
          $sample->estimate('outdated'),
          '1 item changed after its document was written, but the tracker says it is indexed (@checked). Searches show its old content until it is reindexed; a change that bypassed Drupal (a direct database update, an import with hooks off) causes this.',
          '@count items changed after their documents were written, but the tracker says they are indexed (@checked). Searches show their old content until they are reindexed; changes that bypassed Drupal (a direct database update, an import with hooks off) cause this.',
          ['@checked' => $this->checkedNote($sample, 'outdated')],
        ),
        $details,
        RepairType::Reindex,
      );
    }
    if ($sample->count('rejected') > 0) {
      $state->findings[] = new Finding(
        'rejected_items',
        Severity::Info,
        new PluralTranslatableMarkup(
          $sample->estimate('rejected'),
          "1 item is tracked as indexed but excluded by the index's processors (for example unpublished content), so the backend rightly does not hold it (@checked).",
          "@count items are tracked as indexed but excluded by the index's processors (for example unpublished content), so the backend rightly does not hold them (@checked).",
          ['@checked' => $this->checkedNote($sample, 'rejected')],
        ),
        $details,
      );
    }
  }

  /**
   * Turns the "orphans" sample into findings.
   */
  protected function reportOrphans(ItemSample $sample, CheckState $state, float $tolerance): void {
    $details = $sample->export();
    if ($sample->count('orphaned') > 0) {
      $percent = $sample->percent('orphaned');
      $state->findings[] = new Finding(
        'orphans',
        $percent >= 50 ? Severity::Error : ($percent > $tolerance ? Severity::Warning : Severity::Info),
        new PluralTranslatableMarkup(
          $sample->estimate('orphaned'),
          '1 document in the backend belongs to an item that no longer exists (@checked). It still turns up in searches and links to a missing page.',
          '@count documents in the backend belong to items that no longer exist (@checked). They still turn up in searches and link to missing pages.',
          ['@checked' => $this->checkedNote($sample, 'orphaned')],
        ),
        $details,
        RepairType::DeleteOrphans,
      );
    }
    if ($sample->count('untracked') > 0) {
      $state->findings[] = new Finding(
        'untracked_documents',
        $sample->percent('untracked') > $tolerance ? Severity::Warning : Severity::Info,
        new PluralTranslatableMarkup(
          $sample->estimate('untracked'),
          '1 document belongs to an item the tracker does not know (@checked), so changes to that item are never reindexed. Rebuild the tracking information.',
          '@count documents belong to items the tracker does not know (@checked), so changes to those items are never reindexed. Rebuild the tracking information.',
          ['@checked' => $this->checkedNote($sample, 'untracked')],
        ),
        $details,
        RepairType::RebuildTracker,
      );
    }
  }

  /**
   * Says how a sample-based number was obtained: counted or estimated.
   */
  protected function checkedNote(ItemSample $sample, string $outcome): TranslatableMarkup {
    if ($sample->isExhaustive()) {
      return new TranslatableMarkup('all @sampled checked', ['@sampled' => $sample->sampled]);
    }
    return new TranslatableMarkup('estimated from @hits of @sampled checked', [
      '@hits' => $sample->count($outcome),
      '@sampled' => $sample->sampled,
    ]);
  }

  /**
   * Compares the tracker with the content, and looks for stalled indexing.
   */
  protected function checkTracker(IndexInterface $index, CheckState $state, float $tolerance, int $stalled_after): void {
    $tracker = $state->tracker;
    if (!$tracker) {
      return;
    }
    $expected = $state->content['total'];
    if ($expected !== NULL && $expected !== $tracker->total) {
      $difference = $expected - $tracker->total;
      $state->findings[] = new Finding(
        'tracker_out_of_step',
        $this->exceeds(abs($difference), max(1, $expected), $tolerance) ? Severity::Warning : Severity::Info,
        $difference > 0
          ? new PluralTranslatableMarkup($difference,
            'The content has @expected items for this index but the tracker knows only @total, so 1 item is never indexed. Rebuild the tracking information.',
            'The content has @expected items for this index but the tracker knows only @total, so @count items are never indexed. Rebuild the tracking information.',
            ['@expected' => $expected, '@total' => $tracker->total],
          )
          : new PluralTranslatableMarkup(-$difference,
            'The tracker knows @total items but the content has only @expected for this index; 1 tracked item no longer exists. Rebuild the tracking information.',
            'The tracker knows @total items but the content has only @expected for this index; @count tracked items no longer exist. Rebuild the tracking information.',
            ['@expected' => $expected, '@total' => $tracker->total],
          ),
        ['expected' => $expected, 'tracked' => $tracker->total, 'datasources' => $state->content['datasources']],
        RepairType::RebuildTracker,
      );
    }

    if ($tracker->remaining > 0 && $tracker->oldestRemaining !== NULL && $stalled_after > 0) {
      $age = $this->time->getCurrentTime() - $tracker->oldestRemaining;
      if ($age > $stalled_after) {
        $cron_limit = (int) $index->getOption('cron_limit', 50);
        $state->findings[] = new Finding(
          'indexing_stalled',
          Severity::Warning,
          $cron_limit === 0
            ? new PluralTranslatableMarkup($tracker->remaining,
              '1 item has been waiting to be indexed for @age, and cron does not index this index (its cron batch size is 0). Index it with Drush or from the index page.',
              '@count items have been waiting to be indexed for @age, and cron does not index this index (its cron batch size is 0). Index them with Drush or from the index page.',
              ['@age' => $this->dateFormatter->formatInterval($age, 2)],
            )
            : new PluralTranslatableMarkup($tracker->remaining,
              '1 item has been waiting to be indexed for @age. Indexing is probably failing: look for Search API errors in the log.',
              '@count items have been waiting to be indexed for @age. Indexing is probably failing: look for Search API errors in the log.',
              ['@age' => $this->dateFormatter->formatInterval($age, 2)],
            ),
          ['remaining' => $tracker->remaining, 'oldest' => $tracker->oldestRemaining, 'cron_limit' => $cron_limit],
        );
      }
    }
  }

  /**
   * Reports Search API tasks still waiting to run for this index.
   */
  protected function checkPendingTasks(IndexInterface $index, CheckState $state): void {
    $count = (int) $this->entityTypeManager->getStorage('search_api_task')->getQuery()
      ->accessCheck(FALSE)
      ->condition('index_id', $index->id())
      ->count()
      ->execute();
    if ($count > 0) {
      $state->findings[] = new Finding(
        'pending_tasks',
        Severity::Info,
        new TranslatableMarkup('@count Search API tasks for this index are waiting to run (they retry deletions and changes that failed earlier); counts may change once they have.', ['@count' => $count]),
        ['count' => $count],
      );
    }
  }

  /**
   * Builds the "backend empty" finding.
   *
   * Never softened for a recent write: the write time is kept in state, which
   * a cloned database brings along, and an empty core after a clone is
   * exactly the failure this must not hide.
   *
   * @param \Drupal\search_api_integrity\Report\TrackerFacts $tracker
   *   The tracker facts.
   * @param array<string, mixed> $details
   *   Sample details, if any.
   */
  protected function backendEmptyFinding(TrackerFacts $tracker, array $details = []): Finding {
    return new Finding(
      'backend_empty',
      Severity::Error,
      new PluralTranslatableMarkup($tracker->indexed,
        'The tracker says 1 item is indexed, but the backend holds none for this site, so every search here comes back empty. This is what a database cloned onto an environment with an empty search core looks like. Queue everything for reindexing.',
        'The tracker says @count items are indexed, but the backend holds none for this site, so every search here comes back empty. This is what a database cloned onto an environment with an empty search core looks like. Queue everything for reindexing.',
      ),
      $details,
      RepairType::Reindex,
    );
  }

  /**
   * Whether a discrepancy is larger than the configured tolerance.
   */
  protected function exceeds(int $difference, int $base, float $tolerance): bool {
    return $difference / $base * 100 > $tolerance;
  }

  /**
   * Assembles the report.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param \Drupal\search_api_integrity\Check\CheckState $state
   *   The gathered facts.
   * @param int $started
   *   The hrtime() value at the start, in nanoseconds.
   * @param list<\Drupal\search_api_integrity\Report\Finding> $findings
   *   The findings to include.
   */
  protected function buildReport(IndexInterface $index, CheckState $state, int $started, array $findings): IndexReport {
    return new IndexReport(
      indexId: (string) $index->id(),
      indexLabel: (string) $index->label(),
      serverId: $index->getServerId(),
      inspectorId: $state->inspectorId,
      checkedAt: $this->time->getCurrentTime(),
      durationMs: (int) round((hrtime(TRUE) - $started) / 1e6),
      fingerprint: $this->fingerprint->forIndex($index),
      tracker: $state->tracker,
      content: $state->content,
      backend: $state->backend,
      samples: array_filter($state->samples),
      findings: array_values($findings),
    );
  }

  /**
   * Logs when an index becomes unhealthy, changes problems, or recovers.
   */
  protected function logChange(IndexInterface $index, ?IndexReport $previous, IndexReport $report): void {
    $codes = static fn (IndexReport $r): array => array_map(
      static fn (Finding $f): string => $f->code,
      $r->findingsAtLeast(Severity::Warning),
    );
    $now = $codes($report);
    $before = $previous ? $codes($previous) : [];
    sort($now);
    sort($before);
    if ($now === $before) {
      return;
    }
    $context = [
      '%index' => (string) ($index->label() ?? $index->id()),
      '@codes' => implode(', ', $now),
      '@count' => count($now),
    ];
    if (!$now) {
      $this->logger->info('Index %index passed its integrity check again.', $context);
    }
    elseif ($report->severity() === Severity::Error) {
      $this->logger->error('Index %index failed its integrity check with @count problems: @codes. See the Integrity tab of the index.', $context);
    }
    else {
      $this->logger->warning('Index %index has @count integrity warnings: @codes. See the Integrity tab of the index.', $context);
    }
  }

}
