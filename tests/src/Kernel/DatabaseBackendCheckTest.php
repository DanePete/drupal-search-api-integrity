<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Kernel;

use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Check\IntegrityChecker;
use Drupal\search_api_integrity\Plugin\search_api_integrity\inspector\DatabaseInspector;
use Drupal\search_api_integrity\Repair\RepairManager;
use Drupal\search_api_integrity\Repair\RepairType;
use Drupal\search_api_integrity\Report\Severity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Reproduces each failure mode on the database backend and repairs it.
 */
#[CoversClass(IntegrityChecker::class)]
#[CoversClass(DatabaseInspector::class)]
#[CoversClass(RepairManager::class)]
#[Group('search_api_integrity')]
#[RunTestsInSeparateProcesses]
class DatabaseBackendCheckTest extends IntegrityKernelTestBase {

  /**
   * The index under test.
   */
  protected IndexInterface $index;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createDatabaseServer();
    $this->index = $this->createIndex('acme_db');
  }

  /**
   * A healthy index: three accounts agree, samples are exhaustive and clean.
   */
  public function testHealthyIndex(): void {
    $this->createEntities(12);
    $this->assertSame(12, $this->indexAll($this->index));

    $report = $this->check($this->index);
    $this->assertSame(Severity::Ok, $report->severity(), implode(', ', $this->codes($report, Severity::Ok)));
    $this->assertSame([], $this->codes($report, Severity::Ok));
    $this->assertSame('database', $report->inspectorId);
    $this->assertSame(12, $this->trackerFacts($report)->total);
    $this->assertSame(12, $this->trackerFacts($report)->indexed);
    $this->assertSame(0, $this->trackerFacts($report)->remaining);
    $this->assertSame(12, $report->content['total']);
    $this->assertSame(12, $this->backendFacts($report)->visible);
    $this->assertSame(12, $this->backendFacts($report)->current);
    $this->assertNull($this->backendFacts($report)->siteHash);
    $missing = $report->samples['missing'];
    $this->assertSame(12, $missing->sampled);
    $this->assertTrue($missing->isExhaustive());
    $this->assertSame(0, $missing->count('missing'));
    // The database backend keeps no write times, so outdated documents are
    // not judged at all rather than reported as none.
    $this->assertArrayNotHasKey('outdated', $missing->counts);
    $this->assertSame(12, $report->samples['orphans']->sampled);
    $this->assertSame(0, $report->samples['orphans']->count('orphaned'));
  }

  /**
   * An empty index on an empty backend is healthy, not "empty backend".
   */
  public function testEmptyIndex(): void {
    $report = $this->check($this->index);
    $this->assertSame([], $this->codes($report, Severity::Ok));
    $this->assertSame(0, $this->trackerFacts($report)->total);
    $this->assertSame(0, $this->backendFacts($report)->current);
    $this->assertSame([], $report->samples);
  }

  /**
   * The backend is emptied behind the tracker's back, as after a clone.
   */
  public function testEmptyBackendIsReportedAndReindexRepairsIt(): void {
    $this->createEntities(5);
    $this->indexAll($this->index);
    // Delete the documents through the backend only: the tracker still says
    // everything is indexed, like a cloned database on a fresh core.
    $this->backendOf($this->index)->deleteAllIndexItems($this->index);

    $report = $this->check($this->index);
    $this->assertSame(Severity::Error, $report->severity());
    $finding = $this->finding($report, 'backend_empty');
    $this->assertSame(RepairType::Reindex, $finding->repair);
    $this->assertStringContainsString('5 items are indexed', (string) $finding->message);
    $this->assertSame(5, $report->samples['missing']->count('missing'));

    $queued = $this->container()->get(RepairManager::class)->reindex($this->reloadIndex());
    $this->assertSame(5, $queued);
    $this->assertSame(5, $this->indexAll($this->reloadIndex()));
    $this->assertSame([], $this->codes($this->check($this->index), Severity::Ok));
  }

  /**
   * Reindex still works when Search API's "has reindexed" flag is stale.
   */
  public function testReindexIgnoresStaleReindexFlag(): void {
    $this->createEntities(3);
    $this->indexAll($this->index);
    $this->backendOf($this->index)->deleteAllIndexItems($this->index);
    // The flag rides along with a cloned database and makes reindex() a
    // no-op.
    $this->container()->get('state')->set('search_api.index.acme_content.has_reindexed', TRUE);

    $queued = $this->container()->get(RepairManager::class)->reindex($this->reloadIndex());
    $this->assertSame(3, $queued);
  }

  /**
   * Some documents vanish; only those are re-queued.
   */
  public function testMissingItemsAreRequeuedExactly(): void {
    $ids = $this->createEntities(10);
    $this->indexAll($this->index);
    $gone = [$this->itemId($ids[1]), $this->itemId($ids[4]), $this->itemId($ids[7])];
    $this->backendOf($this->index)->deleteItems($this->index, $gone);

    $report = $this->check($this->index);
    $finding = $this->finding($report, 'items_missing');
    // 3 of 10 is 30%: above the 1% tolerance, below the 50% error line.
    $this->assertSame(Severity::Warning, $finding->severity);
    $this->assertSame(RepairType::RequeueMissing, $finding->repair);
    $this->assertSame('3 of the 10 items the tracker marks as indexed are missing from the backend (all 10 checked), so searches cannot find them.', (string) $finding->message);
    $this->assertSame(3, $report->samples['missing']->count('missing'));
    $this->assertEqualsCanonicalizing($gone, $report->samples['missing']->examples['missing']);
    $this->assertNull($report->getFinding('backend_empty'));

    $totals = $this->container()->get(RepairManager::class)->runScan($this->reloadIndex(), RepairType::RequeueMissing);
    $this->assertSame(['checked' => 10, 'affected' => 3], $totals);
    $this->assertSame(3, $this->reloadIndex()->getTrackerInstance()->getRemainingItemsCount());
    $this->assertSame(3, $this->indexAll($this->reloadIndex()));
    $this->assertSame([], $this->codes($this->check($this->index), Severity::Ok));
  }

  /**
   * Half or more missing is an error, not a warning.
   */
  public function testMostlyMissingIsAnError(): void {
    $ids = $this->createEntities(4);
    $this->indexAll($this->index);
    $this->backendOf($this->index)->deleteItems($this->index, [
      $this->itemId($ids[0]),
      $this->itemId($ids[1]),
      $this->itemId($ids[2]),
    ]);
    $this->assertSame(Severity::Error, $this->finding($this->check($this->index), 'items_missing')->severity);
  }

  /**
   * Items a processor rejects are tracked as indexed but rightly absent.
   */
  public function testRejectedItemsAreNotMissing(): void {
    $this->index->set('processor_settings', ['search_api_integrity_test_reject' => []]);
    $this->index->save();
    $this->createEntities(3);
    $this->createEntities(2, 'Rejected draft');
    $this->indexAll($this->reloadIndex());

    $report = $this->check($this->index);
    $this->assertSame(5, $this->trackerFacts($report)->indexed);
    $this->assertSame(3, $this->backendFacts($report)->current);
    $this->assertNull($report->getFinding('items_missing'));
    $this->assertNull($report->getFinding('backend_empty'));
    $rejected = $this->finding($report, 'rejected_items');
    $this->assertSame(Severity::Info, $rejected->severity);
    $this->assertSame(2, $report->samples['missing']->count('rejected'));
    $this->assertSame(Severity::Info, $report->severity());
  }

  /**
   * When every item is rejected, an empty backend is expected.
   */
  public function testAllItemsRejectedIsNotAnEmptyBackend(): void {
    $this->index->set('processor_settings', ['search_api_integrity_test_reject' => []]);
    $this->index->save();
    $this->createEntities(2, 'Rejected draft');
    $this->indexAll($this->reloadIndex());

    $report = $this->check($this->index);
    $this->assertSame(0, $this->backendFacts($report)->current);
    $this->assertNull($report->getFinding('backend_empty'));
    $this->finding($report, 'rejected_items');
  }

  /**
   * Content deleted while the index was read-only leaves orphans behind.
   */
  public function testOrphansAreFoundAndDeleted(): void {
    $ids = $this->createEntities(5);
    $this->indexAll($this->index);
    $this->index->set('read_only', TRUE)->save();
    $storage = $this->container()->get('entity_type.manager')->getStorage(static::ENTITY_TYPE);
    $storage->delete($storage->loadMultiple([$ids[0], $ids[3]]));
    $this->reloadIndex()->set('read_only', FALSE)->save();

    $report = $this->check($this->index);
    $this->assertSame(3, $this->trackerFacts($report)->total);
    $this->assertSame(3, $report->content['total']);
    $this->assertSame(5, $this->backendFacts($report)->current);
    $finding = $this->finding($report, 'orphans');
    $this->assertSame(Severity::Warning, $finding->severity);
    $this->assertStringStartsWith('2 documents in the backend belong to items that no longer exist (all 5 checked).', (string) $finding->message);
    $this->assertSame(RepairType::DeleteOrphans, $finding->repair);
    $this->assertEqualsCanonicalizing([$this->itemId($ids[0]), $this->itemId($ids[3])], $report->samples['orphans']->examples['orphaned']);
    // The orphans explain the surplus, so it is not reported twice.
    $this->assertNull($report->getFinding('backend_ahead'));

    $totals = $this->container()->get(RepairManager::class)->runScan($this->reloadIndex(), RepairType::DeleteOrphans);
    $this->assertSame(['checked' => 5, 'affected' => 2], $totals);
    $after = $this->check($this->index);
    $this->assertSame(3, $this->backendFacts($after)->current);
    $this->assertSame([], $this->codes($after, Severity::Ok));
  }

  /**
   * A read-only index is not compared and cannot be repaired.
   *
   * An empty backend behind it still shows.
   */
  public function testReadOnlyIndexIsNotCompared(): void {
    $this->createEntities(2);
    $this->indexAll($this->index);
    $this->backendOf($this->index)->deleteAllIndexItems($this->index);
    $this->reloadIndex()->set('read_only', TRUE)->save();

    // An empty backend behind a read-only index is dead search for whoever
    // consumes it, so it is a warning, not just a note.
    $report = $this->check($this->index);
    $this->assertSame(['read_only_empty', 'read_only'], $this->codes($report, Severity::Ok));
    $this->assertSame(Severity::Warning, $report->severity());
    $this->assertStringContainsString('missing items, orphaned documents and site hashes were not checked', (string) $this->finding($report, 'read_only')->message);

    $this->expectException(\RuntimeException::class);
    $this->container()->get(RepairManager::class)->reindex($this->reloadIndex());
  }

  /**
   * Tracker rows lost (a partial restore) leave untracked documents.
   */
  public function testUntrackedDocumentsAndTrackerOutOfStep(): void {
    $ids = $this->createEntities(6);
    $this->indexAll($this->index);
    $this->container()->get('database')->delete('search_api_item')
      ->condition('index_id', 'acme_content')
      ->condition('item_id', [$this->itemId($ids[2]), $this->itemId($ids[5])], 'IN')
      ->execute();

    $report = $this->check($this->index);
    $this->assertSame(4, $this->trackerFacts($report)->total);
    $this->assertSame(6, $report->content['total']);
    $out_of_step = $this->finding($report, 'tracker_out_of_step');
    $this->assertSame(Severity::Warning, $out_of_step->severity);
    $this->assertSame(RepairType::RebuildTracker, $out_of_step->repair);
    $this->assertStringContainsString('2 items are never indexed', (string) $out_of_step->message);
    $this->assertSame(2, $report->samples['orphans']->count('untracked'));
    $this->finding($report, 'untracked_documents');
  }

  /**
   * Entities removed without hooks (a content-only restore) are spotted.
   */
  public function testTrackedItemsThatNoLongerExist(): void {
    $ids = $this->createEntities(4);
    $this->indexAll($this->index);
    // Remove two entities behind the entity API's back.
    $database = $this->container()->get('database');
    $storage = $this->container()->get('entity_type.manager')->getStorage(static::ENTITY_TYPE);
    assert($storage instanceof SqlEntityStorageInterface);
    foreach ($storage->getTableMapping()->getTableNames() as $table) {
      if ($database->schema()->fieldExists($table, 'id')) {
        $database->delete($table)->condition('id', [$ids[0], $ids[1]], 'IN')->execute();
      }
    }
    $storage->resetCache();
    // And their documents, so the tracker is the only one still holding them.
    $this->backendOf($this->index)->deleteItems($this->index, [$this->itemId($ids[0]), $this->itemId($ids[1])]);

    $report = $this->check($this->index);
    $this->assertSame(2, $report->content['total']);
    $this->assertSame(4, $this->trackerFacts($report)->total);
    $this->assertSame(2, $report->samples['missing']->count('gone'));
    $this->assertSame(0, $report->samples['missing']->count('missing'));
    $this->assertSame(RepairType::RebuildTracker, $this->finding($report, 'tracker_stale')->repair);
    $this->finding($report, 'tracker_out_of_step');
    $this->assertNull($report->getFinding('items_missing'));
  }

  /**
   * Items waiting longer than the threshold mean indexing has stalled.
   */
  public function testStalledIndexing(): void {
    $this->createEntities(3);
    $this->container()->get('database')->update('search_api_item')
      ->fields(['changed' => $this->container()->get('datetime.time')->getRequestTime() - 3 * 86400])
      ->condition('index_id', 'acme_content')
      ->execute();

    $report = $this->check($this->index);
    $stalled = $this->finding($report, 'indexing_stalled');
    $this->assertSame(Severity::Warning, $stalled->severity);
    $this->assertSame(3, $stalled->details['remaining']);
    $this->assertStringContainsString('Indexing is probably failing', (string) $stalled->message);

    $this->reloadIndex()->setOption('cron_limit', 0)->save();
    $this->assertStringContainsString('cron batch size is 0', (string) $this->finding($this->check($this->index), 'indexing_stalled')->message);

    $this->config('search_api_integrity.settings')->set('stalled_after', 0)->save();
    $this->assertNull($this->check($this->index)->getFinding('indexing_stalled'));
  }

  /**
   * Fresh changes waiting to be indexed are not "stalled".
   */
  public function testRecentChangesAreNotStalled(): void {
    $this->createEntities(2);
    $report = $this->check($this->index);
    $this->assertNull($report->getFinding('indexing_stalled'));
    $this->assertSame(2, $this->trackerFacts($report)->remaining);
    $this->assertNotNull($this->trackerFacts($report)->oldestRemaining);
  }

  /**
   * Missing database tables are an error, without counts.
   */
  public function testMissingTables(): void {
    $this->createEntities(2);
    $this->indexAll($this->index);
    $info = $this->container()->get('keyvalue')->get('search_api_db.indexes')->get('acme_content');
    $this->container()->get('database')->schema()->dropTable($info['index_table']);

    $report = $this->check($this->index);
    $finding = $this->finding($report, 'storage_missing');
    $this->assertSame(Severity::Error, $finding->severity);
    $this->assertContains($info['index_table'], $finding->details['tables']);
    $this->assertNull($this->backendFacts($report)->current);
    $this->assertNull($report->getFinding('backend_empty'));
  }

  /**
   * A sample size of 0 compares counts only, and still sees an empty backend.
   */
  public function testCountsOnly(): void {
    $this->createEntities(3);
    $this->indexAll($this->index);
    $this->backendOf($this->index)->deleteAllIndexItems($this->index);
    $report = $this->check($this->index, 0);
    $this->assertSame([], $report->samples);
    $this->finding($report, 'backend_empty');
    $this->assertSame(Severity::Info, $this->finding($report, 'not_sampled')->severity);
  }

  /**
   * Counts only still notices a backend that is mostly gone.
   *
   * Without sampling the counts are all there is; reporting a green index
   * while 18 of 20 documents are missing is exactly what must not happen.
   */
  public function testCountsOnlyReportsShortfall(): void {
    $ids = $this->createEntities(20);
    $this->indexAll($this->index);
    $this->assertSame([], $this->codes($this->check($this->index, 0), Severity::Warning), 'A healthy index has no gap.');

    $this->backendOf($this->index)->deleteItems($this->index, array_map(fn (int $id): string => $this->itemId($id), array_slice($ids, 0, 18)));
    $report = $this->check($this->index, 0);
    $gap = $this->finding($report, 'count_gap');
    $this->assertSame(Severity::Warning, $gap->severity);
    $this->assertStringContainsString('fewer documents for this site than the tracker marks as indexed: 2 against', (string) $gap->message);
    $this->assertStringContainsString('18 short', (string) $gap->message);
    $this->assertSame(['indexed' => 20, 'current' => 2], $gap->details);
    $this->assertTrue($report->severity()->atLeast(Severity::Warning), 'Never green.');
    // And sampling, when on, still names the missing items themselves.
    $this->assertNull($this->check($this->index)->getFinding('count_gap'));
  }

  /**
   * A small gap within the tolerance is not a warning, even without sampling.
   */
  public function testCountsOnlyToleratesSmallGap(): void {
    $ids = $this->createEntities(200);
    $this->indexAll($this->index);
    $this->backendOf($this->index)->deleteItems($this->index, [$this->itemId($ids[0])]);
    $this->config('search_api_integrity.settings')->set('tolerance', 1.0)->save();
    $this->assertNull($this->check($this->index, 0)->getFinding('count_gap'));
  }

  /**
   * Sampling is bounded: a big index is checked with a fixed sample size.
   */
  public function testSampleSizeBoundsTheWork(): void {
    $this->createEntities(40);
    $this->indexAll($this->index);
    $this->config('search_api_integrity.settings')->set('sample_size', 15)->save();
    $report = $this->check($this->index);
    $this->assertSame(15, $report->samples['missing']->sampled);
    $this->assertSame(40, $report->samples['missing']->population);
    $this->assertFalse($report->samples['missing']->isExhaustive());
    $this->assertEqualsWithDelta(20.0, $report->samples['missing']->upperBoundPercent('missing'), 0.01);

    // With all but one document gone, the sampled figure is an estimate,
    // and the message says so.
    $backend = $this->backendOf($this->index);
    $backend->deleteItems($this->index, array_map(fn (int $id): string => $this->itemId($id), range(2, 40)));
    $message = (string) $this->finding($this->check($this->index), 'items_missing')->message;
    $this->assertMatchesRegularExpression('/^\d+ of the 40 items the tracker marks as indexed are missing from the backend \(estimated from \d+ of 15 checked\)/', $message);
  }

  /**
   * Pending Search API tasks are mentioned.
   */
  public function testPendingTasksAreMentioned(): void {
    $this->createEntities(1);
    $this->indexAll($this->index);
    $this->container()->get('search_api.task_manager')->addTask('deleteItems', $this->serverOf($this->index), $this->index, ['x']);
    $finding = $this->finding($this->check($this->index), 'pending_tasks');
    $this->assertSame(Severity::Info, $finding->severity);
    $this->assertSame(1, $finding->details['count']);
  }

  /**
   * A tracker without Search API's tracker table still has its counts compared.
   *
   * Sampling reads the tracker table, which only trackers extending
   * TrackerPluginBase have. For any other tracker the sample cannot be drawn,
   * and the comparison must fall back to counts instead of being skipped: an
   * empty backend reported as healthy is the failure this module exists for.
   */
  public function testTrackerWithoutTableStillComparesCounts(): void {
    $index = $this->createIndex('acme_db', [
      'id' => 'acme_custom_tracker',
      'name' => 'Acme custom tracker',
      'tracker_settings' => ['search_api_integrity_test_delegating' => []],
    ]);
    $ids = $this->createEntities(20);
    $this->indexAll($index);
    $index = $this->reloadIndex('acme_custom_tracker');
    $this->assertSame(20, (int) $index->getTrackerInstance()->getIndexedItemsCount());
    $this->assertSame([], $this->codes($this->check($index), Severity::Warning), 'Healthy while the backend holds everything.');

    $this->backendOf($index)->deleteItems($index, array_map(fn (int $id): string => $this->itemId($id), array_slice($ids, 0, 18)));
    $report = $this->check($index);
    $this->assertSame(['indexed' => 20, 'current' => 2], $this->finding($report, 'count_gap')->details);

    $this->backendOf($index)->deleteAllIndexItems($index);
    $report = $this->check($index);
    $this->assertSame(Severity::Error, $this->finding($report, 'backend_empty')->severity);
    $this->assertSame(RepairType::Reindex, $this->finding($report, 'backend_empty')->repair);
  }

  /**
   * An edited item waits for reindexing and is not reported as a problem.
   */
  public function testEntityIsUpdatedNotMissing(): void {
    $ids = $this->createEntities(2);
    $this->indexAll($this->index);
    $entity = $this->loadEntity($ids[0]);
    $entity->set('name', 'Northwind item renamed')->save();
    $report = $this->check($this->index);
    // The changed item waits for reindexing; nothing is missing or stale.
    $this->assertSame(1, $this->trackerFacts($report)->remaining);
    $this->assertSame([], $this->codes($report, Severity::Warning));
  }

}
