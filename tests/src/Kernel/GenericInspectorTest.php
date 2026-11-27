<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Kernel;

use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Inspector\InspectorManager;
use Drupal\search_api_integrity\Plugin\search_api_integrity\inspector\GenericInspector;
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
