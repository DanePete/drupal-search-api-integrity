<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Repair;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\State\StateInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Check\ItemSampler;
use Drupal\search_api_integrity\Check\TrackerStatistics;
use Drupal\search_api_integrity\Event\RepairPerformedEvent;
use Drupal\search_api_integrity\Event\SearchApiIntegrityEvents;
use Drupal\search_api_integrity\Inspector\BackendFacts;
use Drupal\search_api_integrity\Inspector\InspectorInterface;
use Drupal\search_api_integrity\Inspector\InspectorManager;
use Drupal\search_api_integrity\Plugin\search_api_integrity\inspector\GenericInspector;
use Drupal\search_api_integrity\Report\ReportStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Carries out repairs, each scoped as narrowly as the problem allows.
 *
 * Scans (orphans, missing items) work page by page so that the Batch API and
 * Drush can both drive them without time limits; each page is idempotent, so
 * an interrupted run can simply be started again.
 */
class RepairManager {

  /**
   * Items per scan page.
   */
  public const PAGE_SIZE = 200;

  /**
   * Seconds a scan claim holds without being renewed by another page.
   *
   * A scan renews its claim with every page, so only a scan that stopped
   * (a closed browser tab, a killed Drush) lets it lapse.
   */
  public const SCAN_CLAIM_TTL = 120;

  /**
   * Identifies this request's scans when the caller supplies no token.
   */
  protected string $requestToken = '';

  /**
   * Constructs a RepairManager.
   */
  public function __construct(
    protected InspectorManager $inspectorManager,
    protected TrackerStatistics $trackerStatistics,
    protected ItemSampler $sampler,
    protected ReportStore $reportStore,
    protected ConfigFactoryInterface $configFactory,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected EventDispatcherInterface $eventDispatcher,
    #[Autowire(service: 'lock')]
    protected LockBackendInterface $lock,
    protected StateInterface $state,
    #[Autowire(service: 'datetime.time')]
    protected TimeInterface $time,
    #[Autowire(service: 'logger.channel.search_api_integrity')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Reads the backend's facts for an index that may be repaired.
   *
   * @throws \Drupal\search_api_integrity\Repair\RepairException
   *   When the index cannot be written to or the backend does not answer.
   */
  public function backendFacts(IndexInterface $index): BackendFacts {
    $facts = $this->writableInspector($index)->inspect($index);
    if (!$facts->available) {
      throw new RepairException('The search backend did not answer: ' . $facts->error);
    }
    return $facts;
  }

  /**
   * Describes the documents under one site hash, after every refusal.
   *
   * Everything deleteSiteHash() refuses is refused here too, so a prompt or a
   * form can show exactly what a delete would remove before it is confirmed.
   *
   * @return array{count: int, last_written: int|null, endpoint: string|null, may_be_live: bool}
   *   The number of documents, when the newest was written, the backend, and
   *   whether another live site may still own them.
   *
   * @throws \Drupal\search_api_integrity\Repair\RepairException
   *   When the hash is current, trusted, unknown, or the backend has none.
   */
  public function siteHashFacts(IndexInterface $index, string $hash): array {
    $inspector = $this->writableInspector($index);
    if (!$inspector->supportsSiteHashes()) {
      throw new RepairException('This index\'s backend does not use site hashes.');
    }
    $facts = $this->backendFacts($index);
    if ($hash === '' || $hash === $facts->siteHash) {
      throw new RepairException('The current site hash can never be deleted this way; use "Clear all indexed data" instead.');
    }
    $trusted = array_map('strval', (array) $this->configFactory->get('search_api_integrity.settings')->get('trusted_site_hashes'));
    if (in_array($hash, $trusted, TRUE)) {
      throw new RepairException(sprintf('Site hash "%s" is listed as another live site sharing this core; remove it from the trusted hashes first.', $hash));
    }
    if (!isset($facts->siteHashes[$hash])) {
      throw new RepairException(sprintf('This index holds no documents under site hash "%s".', $hash));
    }
    return [
      'count' => $facts->siteHashes[$hash]['count'],
      'last_written' => $facts->siteHashes[$hash]['last_written'],
      'endpoint' => $facts->endpoint,
      'may_be_live' => $facts->hashMayBeLive($hash, $this->time->getCurrentTime(), $this->staleHashGrace()),
    ];
  }

  /**
   * Deletes this index's documents under one stale site hash.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param string $hash
   *   The site hash.
   * @param bool $include_recent
   *   Confirms that no live site uses the hash, for a hash written to within
   *   the grace period (or whose write time is unknown). Without it such a
   *   hash is refused: its documents probably belong to another live site.
   *
   * @return int
   *   Documents deleted.
   *
   * @throws \Drupal\search_api_integrity\Repair\RepairException
   *   When the hash is current, trusted, unknown, possibly live, or the
   *   backend has none.
   */
  public function deleteSiteHash(IndexInterface $index, string $hash, bool $include_recent = FALSE): int {
    $facts = $this->siteHashFacts($index, $hash);
    if ($facts['may_be_live'] && !$include_recent) {
      throw static::liveHashRefusal($hash, $facts['last_written']);
    }
    $inspector = $this->writableInspector($index);

    $deleted = (int) $this->locked($index, fn (): int => $inspector->deleteSiteHash($index, $hash));
    $this->finish($index, RepairType::DeleteHash, $deleted, ['hash' => $hash]);
    $this->logger->notice('Deleted @count documents of index %index written under the site hash @hash.', [
      '@count' => $deleted,
      '%index' => $index->label() ?? $index->id(),
      '@hash' => $hash,
    ]);
    return $deleted;
  }

  /**
   * Builds the refusal for a hash another live site may still write to.
   *
   * Public so that a prompt can refuse with the same words before asking,
   * without going through deleteSiteHash(), which reads the backend again
   * and would delete if the hash had stopped counting as live meanwhile.
   *
   * @param string $hash
   *   The site hash.
   * @param int|null $last_written
   *   When its newest document was written, if known.
   */
  public static function liveHashRefusal(string $hash, ?int $last_written): RepairException {
    return new RepairException(sprintf('Site hash "%s" was written to %s, so another live site may still be using it. Delete it only after making sure no live site shares this core, and say so explicitly (--include-recent with Drush, the confirmation box on the form).', $hash, $last_written === NULL ? 'at an unknown time' : 'recently'));
  }

  /**
   * Marks every tracked item of an index for reindexing.
   *
   * @return int
   *   Items now waiting to be indexed.
   */
  public function reindex(IndexInterface $index): int {
    $this->writableInspector($index);
    $tracker = $index->getTrackerInstanceIfAvailable();
    if (!$tracker) {
      throw new RepairException('The index has no usable tracker.');
    }
    $this->locked($index, static function () use ($index, $tracker): void {
      // Index::reindex() dispatches Search API's "reindex scheduled" event,
      // but skips everything while its "has reindexed" flag is set. That
      // flag lives in state and rides along with a cloned database, so the
      // tracker is updated directly when the call changed nothing.
      $index->reindex();
      if ($tracker->getRemainingItemsCount() < $tracker->getTotalItemsCount()) {
        $tracker->trackAllItemsUpdated();
      }
    });
    $queued = (int) $tracker->getRemainingItemsCount();
    $this->finish($index, RepairType::Reindex, $queued);
    $this->logger->notice('Queued all @count items of index %index for reindexing.', [
      '@count' => $queued,
      '%index' => $index->label() ?? $index->id(),
    ]);
    return $queued;
  }

  /**
   * Re-queues one page of indexed items the backend does not hold.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param string|null $cursor
   *   NULL to start, then the previous page's cursor.
   * @param bool $dry_run
   *   Only count what would be queued.
   * @param string $token
   *   Identifies the scan this page belongs to, so a second scan of the same
   *   index is refused while the first is under way.
   *
   * @return array{checked: int, affected: int, cursor: string|null}
   *   Items checked and queued on this page, and where to continue (NULL
   *   when done).
   */
  public function requeueMissingPage(IndexInterface $index, ?string $cursor, bool $dry_run = FALSE, string $token = ''): array {
    $inspector = $this->writableInspector($index);
    $this->assertDatasourcesLoad($index);
    $tracker = $index->getTrackerInstanceIfAvailable();
    if (!$tracker || !$this->trackerStatistics->isReadable($index)) {
      throw new RepairException('The index\'s tracker cannot be scanned; queue everything for reindexing instead.');
    }
    $this->claimScan($index, $token);
    $page = $this->trackerStatistics->scanIndexed($index, $cursor, static::PAGE_SIZE);
    $absent = [];
    if ($page->itemIds) {
      $absent = array_values(array_diff($page->itemIds, $inspector->filterPresent($index, $page->itemIds)));
      if ($absent && !$dry_run) {
        $tracker->trackItemsUpdated($absent);
      }
    }
    return ['checked' => count($page->itemIds), 'affected' => count($absent), 'cursor' => $page->nextCursor];
  }

  /**
   * Deletes one page's documents whose items no longer exist.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param string|null $cursor
   *   NULL to start, then the previous page's cursor.
   * @param bool $dry_run
   *   Only count what would be deleted.
   * @param string $token
   *   Identifies the scan this page belongs to.
   *
   * @return array{checked: int, affected: int, cursor: string|null}
   *   Documents checked and deleted on this page, and where to continue
   *   (NULL when done).
   *
   * @throws \Drupal\search_api_integrity\Repair\RepairException
   *   When a document belongs to a datasource that cannot be loaded now: it
   *   is an outage, not an orphan, and nothing on the page is deleted.
   */
  public function deleteOrphansPage(IndexInterface $index, ?string $cursor, bool $dry_run = FALSE, string $token = ''): array {
    $inspector = $this->writableInspector($index);
    $this->assertDatasourcesLoad($index);
    $this->claimScan($index, $token);
    $page = $inspector->scanItemIds($index, $cursor, static::PAGE_SIZE);
    if ($page->itemIds && $this->sampler->findUnavailable($index, $page->itemIds)) {
      throw new RepairException('Some documents belong to a datasource this index is configured with but cannot load at the moment (its module may be disabled). They are not orphans, so nothing was deleted from this page. Enable the module and run the repair again.');
    }
    $orphans = $page->itemIds ? $this->sampler->findUnloadable($index, $page->itemIds) : [];
    if ($orphans && !$dry_run) {
      try {
        $inspector->deleteItemIds($index, $orphans);
      }
      catch (\Throwable $e) {
        // A delete that did not happen must never be counted as done.
        throw new RepairException('The search backend did not delete the orphaned documents of this page, so the repair stopped: ' . GenericInspector::safeMessage($e), 0, $e);
      }
      // Drop any tracker rows too, so the item is not counted as indexed.
      $index->getTrackerInstanceIfAvailable()?->trackItemsDeleted($orphans);
    }
    return [
      'checked' => count($page->itemIds),
      'affected' => count($orphans),
      // A dry run deletes nothing, so the cursor needs no adjusting.
      'cursor' => $dry_run ? $page->nextCursor : $inspector->continueAfterDelete($page, $cursor, count($orphans)),
    ];
  }

  /**
   * Runs a page-based repair to the end, for Drush.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param \Drupal\search_api_integrity\Repair\RepairType $repair
   *   RequeueMissing or DeleteOrphans.
   * @param callable|null $progress
   *   Called after each page with (checked so far, affected so far).
   * @param bool $dry_run
   *   Scan and count, but change nothing.
   *
   * @return array{checked: int, affected: int}
   *   Totals.
   */
  public function runScan(IndexInterface $index, RepairType $repair, ?callable $progress = NULL, bool $dry_run = FALSE): array {
    $method = match ($repair) {
      RepairType::RequeueMissing => 'requeueMissingPage',
      RepairType::DeleteOrphans => 'deleteOrphansPage',
      default => throw new \InvalidArgumentException(sprintf('"%s" is not a scanning repair.', $repair->value)),
    };
    $checked = $affected = 0;
    $cursor = NULL;
    $token = bin2hex(random_bytes(8));
    try {
      do {
        $result = $this->{$method}($index, $cursor, $dry_run, $token);
        $checked += $result['checked'];
        $affected += $result['affected'];
        $cursor = $result['cursor'];
        if ($progress) {
          $progress($checked, $affected);
        }
      } while ($cursor !== NULL);
    }
    finally {
      $this->releaseScan($index, $token);
    }
    if (!$dry_run) {
      $this->finishScan($index, $repair, $checked, $affected);
    }
    return ['checked' => $checked, 'affected' => $affected];
  }

  /**
   * Records the end of a page-based repair: caches, log, event.
   */
  public function finishScan(IndexInterface $index, RepairType $repair, int $checked, int $affected): void {
    $this->finish($index, $repair, $affected);
    $context = [
      '@checked' => $checked,
      '@count' => $affected,
      '%index' => $index->label() ?? $index->id(),
    ];
    if ($repair === RepairType::DeleteOrphans) {
      $this->logger->notice('Checked @checked documents of index %index and deleted @count orphaned ones.', $context);
    }
    else {
      $this->logger->notice('Checked @checked indexed items of index %index and queued @count missing ones for indexing.', $context);
    }
  }

  /**
   * Returns the index's inspector after checking the index may be written.
   *
   * @throws \Drupal\search_api_integrity\Repair\RepairException
   */
  public function writableInspector(IndexInterface $index): InspectorInterface {
    if (!$index->status()) {
      throw new RepairException('The index is disabled.');
    }
    if ($index->isReadOnly()) {
      throw new RepairException('The index is read-only, so this site must not write to its backend.');
    }
    $server = $index->getServerInstanceIfAvailable();
    if (!$server || !$server->status() || !$server->hasValidBackend()) {
      throw new RepairException('The index has no enabled server with a working backend.');
    }
    return $this->inspectorManager->getInspectorFor($server->getBackend());
  }

  /**
   * Refuses a scan when the index cannot load its datasources.
   *
   * Without them nothing can be judged an orphan, and treating every
   * document as one would delete the whole index.
   *
   * @throws \Drupal\search_api_integrity\Repair\RepairException
   */
  protected function assertDatasourcesLoad(IndexInterface $index): void {
    try {
      $index->getDatasources();
    }
    catch (\Throwable $e) {
      throw new RepairException('The index\'s datasources cannot be loaded (its module may be disabled), so no document can be judged an orphan. Nothing was changed: ' . $e->getMessage());
    }
  }

  /**
   * Claims, or renews the claim on, the one scan allowed per index.
   *
   * A scan runs as many requests (the browser batch) or one long process
   * (Drush), so a lock held by a request cannot span it. The claim is a
   * token in state, renewed by every page; a scan with another token is
   * refused until the claim has lapsed.
   *
   * @throws \Drupal\search_api_integrity\Repair\RepairException
   *   When another scan of this index is under way.
   */
  public function claimScan(IndexInterface $index, string $token = ''): void {
    $token = $token !== '' ? $token : $this->requestToken();
    $key = 'search_api_integrity.scan.' . $index->id();
    $claim = $this->state->get($key);
    $now = $this->time->getCurrentTime();
    if (is_array($claim) && ($claim['token'] ?? '') !== $token && $now - (int) ($claim['time'] ?? 0) < static::SCAN_CLAIM_TTL) {
      throw new RepairException('Another repair of this index is running; try again when it has finished.');
    }
    $this->state->set($key, ['token' => $token, 'time' => $now]);
  }

  /**
   * Releases a scan claim, if this token still holds it.
   */
  public function releaseScan(IndexInterface $index, string $token = ''): void {
    $token = $token !== '' ? $token : $this->requestToken();
    $key = 'search_api_integrity.scan.' . $index->id();
    $claim = $this->state->get($key);
    if (is_array($claim) && ($claim['token'] ?? '') === $token) {
      $this->state->delete($key);
    }
  }

  /**
   * A token that is stable for this request.
   */
  protected function requestToken(): string {
    return $this->requestToken !== '' ? $this->requestToken : ($this->requestToken = bin2hex(random_bytes(8)));
  }

  /**
   * Seconds within which another site hash counts as a live site.
   */
  protected function staleHashGrace(): int {
    return (int) ($this->configFactory->get('search_api_integrity.settings')->get('stale_hash_grace') ?? 86400);
  }

  /**
   * Runs a callback while holding the index's repair lock.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param callable(): mixed $callback
   *   The work.
   *
   * @return mixed
   *   The callback's return value.
   */
  protected function locked(IndexInterface $index, callable $callback): mixed {
    $name = 'search_api_integrity:repair:' . $index->id();
    if (!$this->lock->acquire($name, 900)) {
      throw new RepairException('Another repair of this index is running; try again when it has finished.');
    }
    try {
      return $callback();
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Invalidates cached search results and announces a finished repair.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param \Drupal\search_api_integrity\Repair\RepairType $repair
   *   The repair.
   * @param int $affected
   *   Documents deleted or items queued.
   * @param array<string, string> $arguments
   *   Repair arguments.
   */
  protected function finish(IndexInterface $index, RepairType $repair, int $affected, array $arguments = []): void {
    // Views and other listings cache search results under this tag; Search
    // API invalidates it on its own deletes, so ours must too.
    $this->cacheTagsInvalidator->invalidateTags(['search_api_list:' . $index->id()]);
    // The stored report describes the state before the repair.
    $this->reportStore->delete((string) $index->id());
    $this->eventDispatcher->dispatch(new RepairPerformedEvent($index, $repair, $affected, $arguments), SearchApiIntegrityEvents::REPAIR_PERFORMED);
  }

}
