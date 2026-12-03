<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Kernel;

use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Inspector\InspectorManager;
use Drupal\search_api_integrity\Plugin\search_api_integrity\inspector\GenericInspector;
use Drupal\search_api_integrity\Repair\RepairException;
use Drupal\search_api_integrity\Repair\RepairManager;
use Drupal\search_api_integrity\Repair\RepairType;
use Drupal\search_api_integrity\Report\Severity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the query-API inspector against a backend it knows nothing about.
 */
#[CoversClass(GenericInspector::class)]
#[CoversClass(InspectorManager::class)]
#[Group('search_api_integrity')]
#[RunTestsInSeparateProcesses]
class GenericInspectorTest extends IntegrityKernelTestBase {

  /**
   * The index under test.
   */
  protected IndexInterface $index;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createMemoryServer();
    $this->index = $this->createIndex('acme_memory');
  }

  /**
   * The generic inspector is chosen and counts through ordinary queries.
   */
  public function testCountsAndSamples(): void {
    $this->createEntities(7);
    $this->indexAll($this->index);
    $manager = $this->container()->get(InspectorManager::class);
    // Search API Solr is not installed here: its inspector is still
    // discovered, simply never applies, and nothing breaks.
    $this->assertArrayHasKey('solr', $manager->getDefinitions());
    $this->assertFalse($this->container()->get('module_handler')->moduleExists('search_api_solr'));
    $this->assertSame('generic', $manager->getInspectorFor($this->backendOf($this->index))->getPluginId());
    $this->assertSame('database', $manager->getInspectorFor($this->createDatabaseServer()->getBackend())->getPluginId());

    $report = $this->check($this->index);
    $this->assertSame('generic', $report->inspectorId);
    $this->assertSame(7, $this->backendFacts($report)->visible);
    $this->assertSame(7, $this->backendFacts($report)->current);
    // Healthy, but the report says how little a query-based check can see.
    $this->assertSame(['limited_check'], $this->codes($report, Severity::Ok));
    $limited = $this->finding($report, 'limited_check');
    $this->assertSame(Severity::Info, $limited->severity);
    $this->assertStringContainsString('10,000 results', (string) $limited->message);
    $this->assertStringContainsString('site hashes, schema problems and write times were not checked', (string) $limited->message);
  }

  /**
   * Missing items and orphans are found and repaired through the query API.
   */
  public function testMissingAndOrphansThroughQueries(): void {
    $ids = $this->createEntities(9);
    $this->indexAll($this->index);
    $backend = $this->backendOf($this->index);
    $backend->deleteItems($this->index, [$this->itemId($ids[2])]);
    $this->reloadIndex()->set('read_only', TRUE)->save();
    $storage = $this->container()->get('entity_type.manager')->getStorage(static::ENTITY_TYPE);
    $storage->delete($storage->loadMultiple([$ids[4], $ids[5]]));
    $this->reloadIndex()->set('read_only', FALSE)->save();

    $report = $this->check($this->index);
    $this->assertSame(1, $report->samples['missing']->count('missing'));
    $this->assertSame(2, $report->samples['orphans']->count('orphaned'));

    $repair = $this->container()->get(RepairManager::class);
    // Offset paging must not skip documents after deleting some of a page.
    $this->assertSame(['checked' => 8, 'affected' => 2], $repair->runScan($this->reloadIndex(), RepairType::DeleteOrphans));
    $this->assertSame(['checked' => 7, 'affected' => 1], $repair->runScan($this->reloadIndex(), RepairType::RequeueMissing));
    $this->indexAll($this->reloadIndex());
    $this->assertSame(['limited_check'], $this->codes($this->check($this->index), Severity::Ok));
  }

  /**
   * An orphan delete either happens or fails aloud; it is never only queued.
   *
   * Search API's Server::deleteItems() turns a backend error into a queued
   * task and returns as if it had deleted, and it queues instead of deleting
   * while any older task for the same server keeps failing. Counting such a
   * delete as done reports a repair that never happened, and an offset scan
   * that steps back over documents still there re-reads them.
   */
  public function testOrphanDeletesAreNeverOnlyQueued(): void {
    $ids = $this->createEntities(6);
    $this->indexAll($this->index);
    $this->reloadIndex()->set('read_only', TRUE)->save();
    $storage = $this->container()->get('entity_type.manager')->getStorage(static::ENTITY_TYPE);
    $storage->delete($storage->loadMultiple([$ids[1], $ids[2]]));
    $this->reloadIndex()->set('read_only', FALSE)->save();
    $orphans = [$this->itemId($ids[1]), $this->itemId($ids[2])];

    // Another index on the same server leaves a task that keeps failing.
    $state = $this->container()->get('state');
    $this->createIndex('acme_memory', ['id' => 'acme_other', 'name' => 'Acme other']);
    $state->set('search_api_integrity_test.refuse_deletes', ['acme_other']);
    $this->serverOf($this->reloadIndex())->deleteItems($this->reloadIndex('acme_other'), [$this->itemId($ids[0])]);
    $tasks = $this->container()->get('search_api.task_manager');
    $this->assertSame(1, $tasks->getTasksCount(['server_id' => 'acme_memory']));

    $repair = $this->container()->get(RepairManager::class);
    $inspector = $this->container()->get(InspectorManager::class)->getInspector('generic');
    $this->assertSame(['checked' => 6, 'affected' => 2], $repair->runScan($this->reloadIndex(), RepairType::DeleteOrphans));
    $this->assertSame([], $inspector->filterPresent($this->reloadIndex(), $orphans), 'The orphans counted as deleted are gone from the backend.');

    // A backend that refuses this index's deletes fails the repair.
    $this->reloadIndex()->set('read_only', TRUE)->save();
    $storage->delete($storage->loadMultiple([$ids[3]]));
    $this->reloadIndex()->set('read_only', FALSE)->save();
    $state->set('search_api_integrity_test.refuse_deletes', ['acme_content']);
    try {
      $repair->runScan($this->reloadIndex(), RepairType::DeleteOrphans);
      $this->fail('A delete the backend refused was reported as done.');
    }
    catch (RepairException $e) {
      $this->assertStringContainsString('not allowed', $e->getMessage());
    }
    $this->assertSame([$this->itemId($ids[3])], $inspector->filterPresent($this->reloadIndex(), [$this->itemId($ids[3])]));
  }

  /**
   * A page full of orphans that a failing task keeps queueing ends the scan.
   *
   * The offset scan steps back over the documents it deleted. Had they only
   * been queued, it would read the same page again, forever.
   */
  public function testScanOfQueuedDeletesEnds(): void {
    $this->createEntities(1);
    $this->indexAll($this->index);
    // A page of documents for items that never existed, written straight to
    // the backend: saving that many test entities takes a second each.
    $index = $this->reloadIndex();
    $fields_helper = $this->container()->get('search_api.fields_helper');
    $orphans = [];
    for ($n = 1; $n <= RepairManager::PAGE_SIZE; $n++) {
      $orphans[$this->itemId(90000 + $n)] = $fields_helper->createItem($index, $this->itemId(90000 + $n));
    }
    $this->backendOf($index)->indexItems($index, $orphans);
    $this->createIndex('acme_memory', ['id' => 'acme_other', 'name' => 'Acme other']);
    $this->container()->get('state')->set('search_api_integrity_test.refuse_deletes', ['acme_other']);
    $this->serverOf($this->reloadIndex())->deleteItems($this->reloadIndex('acme_other'), ['x']);

    $pages = 0;
    $result = $this->container()->get(RepairManager::class)->runScan($this->reloadIndex(), RepairType::DeleteOrphans, function () use (&$pages): void {
      if (++$pages > 5) {
        throw new \RuntimeException('The scan keeps reading the same page.');
      }
    });
    $this->assertSame(RepairManager::PAGE_SIZE, $result['affected']);
    $this->assertSame(1, $this->check($this->index)->backend?->current);
  }

  /**
   * Offset scans visit every document across pages.
   */
  public function testScanCoversEveryPage(): void {
    $this->createEntities(5);
    $this->indexAll($this->index);
    $inspector = $this->container()->get(InspectorManager::class)->getInspector('generic');
    $seen = [];
    $cursor = NULL;
    do {
      $page = $inspector->scanItemIds($this->reloadIndex(), $cursor, 2);
      array_push($seen, ...$page->itemIds);
      $cursor = $page->nextCursor;
    } while ($cursor !== NULL);
    $this->assertCount(5, array_unique($seen));
    $this->assertSame('3', $inspector->continueAfterDelete($inspector->scanItemIds($this->reloadIndex(), '2', 2), '2', 1));
  }

  /**
   * A backend that is down is an error with a credential-free message.
   */
  public function testUnavailableBackend(): void {
    $this->createEntities(2);
    $this->indexAll($this->index);
    $this->container()->get('state')->set('search_api_integrity_test.unavailable', TRUE);

    $report = $this->check($this->index);
    $this->assertSame(Severity::Error, $report->severity());
    $finding = $this->finding($report, 'backend_unavailable');
    $this->assertStringContainsString('memory.example.test', (string) $finding->message);
    $this->assertStringNotContainsString('secret', (string) $finding->message);
    $this->assertFalse((bool) $this->backendFacts($report)->available);
    $this->assertSame([], $report->samples);
  }

}
