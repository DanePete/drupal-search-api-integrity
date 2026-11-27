<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Kernel;

use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Check\IntegrityChecker;
use Drupal\search_api_integrity\Check\ItemSampler;
use Drupal\search_api_integrity\Repair\RepairException;
use Drupal\search_api_integrity\Repair\RepairManager;
use Drupal\search_api_integrity\Repair\RepairType;
use Drupal\search_api_integrity\Report\Severity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the guards around the repairs that delete or rewrite.
 */
#[CoversClass(RepairManager::class)]
#[CoversClass(ItemSampler::class)]
#[Group('search_api_integrity')]
#[RunTestsInSeparateProcesses]
class RepairSafetyTest extends IntegrityKernelTestBase {

  /**
   * Item IDs of a datasource that is not installed.
   */
  protected const FOREIGN = [
    'entity:entity_test_gone/1:en',
    'entity:entity_test_gone/2:en',
    'entity:entity_test_gone/3:en',
  ];

  /**
   * The index under test, on the in-memory backend.
   */
  protected IndexInterface $index;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createMemoryServer();
    $this->index = $this->createIndex('acme_memory');
    $this->createEntities(3);
    $this->indexAll($this->index);
    // Documents of a datasource no module provides right now.
    $store = $this->container()->get('keyvalue')->get('search_api_integrity_test.memory');
    $ids = $store->get('acme_content', []);
    foreach (static::FOREIGN as $id) {
      $ids[$id] = TRUE;
    }
    $store->set('acme_content', $ids);
  }

  /**
   * Returns the documents the memory backend holds for the index.
   *
   * @return list<string>
   *   The item IDs.
   */
  protected function documents(): array {
    return array_map('strval', array_keys($this->container()->get('keyvalue')->get('search_api_integrity_test.memory')->get('acme_content', [])));
  }

  /**
   * Returns the index configured with, or without, the missing datasource.
   */
  protected function indexWith(bool $configured): IndexInterface {
    $index = $this->reloadIndex();
    $settings = [static::DATASOURCE => []];
    if ($configured) {
      $settings['entity:entity_test_gone'] = [];
    }
    return $index->set('datasource_settings', $settings);
  }

  /**
   * An index whose datasource cannot load is reported, and never cleaned.
   *
   * A custom datasource whose module is switched off would otherwise make
   * every one of its documents look like an orphan.
   */
  public function testIndexWithUnloadableDatasourceIsNeverCleaned(): void {
    $index = $this->indexWith(TRUE);
    $report = $this->container()->get(IntegrityChecker::class)->check($index);
    $finding = $this->finding($report, 'datasource_missing');
    $this->assertSame(Severity::Error, $finding->severity);
    $this->assertNull($report->getFinding('check_failed'), 'The cause is named, not a generic failure.');
    $this->assertNull($report->getFinding('orphans'));

    foreach ([RepairType::DeleteOrphans, RepairType::RequeueMissing] as $repair) {
      try {
        $this->container()->get(RepairManager::class)->runScan($this->indexWith(TRUE), $repair);
        $this->fail('A scan ran on an index whose datasource cannot load.');
      }
      catch (RepairException $e) {
        $this->assertStringContainsString('cannot be loaded', $e->getMessage());
      }
    }
    $this->assertCount(6, $this->documents(), 'Nothing was deleted.');
  }

  /**
   * Where Search API answers "not available" with NULL, it is an outage too.
   *
   * Search API 1.43 throws instead; the interface allows NULL, and a version
   * that returns it must not turn every document of that datasource into an
   * orphan.
   */
  public function testNullFromIndexIsNotTreatedAsGone(): void {
    $index = $this->createMock(IndexInterface::class);
    $index->method('get')->with('datasource_settings')->willReturn([
      static::DATASOURCE => [],
      'entity:entity_test_gone' => [],
    ]);
    $index->method('getDatasourceIfAvailable')->willReturn(NULL);
    $sampler = $this->container()->get(ItemSampler::class);
    $this->assertSame(static::FOREIGN, $sampler->findUnavailable($index, static::FOREIGN));
    $this->assertSame([], $sampler->findUnloadable($index, static::FOREIGN));

    // An ID of a datasource the index is not configured with is a real orphan.
    $orphan = 'entity:entity_test_never/1:en';
    $this->assertSame([$orphan], $sampler->findUnloadable($index, [$orphan]));
    $this->assertSame([], $sampler->findUnavailable($index, [$orphan]));
  }

  /**
   * A datasource the index no longer has is a real orphan, and is deleted.
   */
  public function testDocumentsOfRemovedDatasourceAreOrphans(): void {
    $index = $this->indexWith(FALSE);
    $report = $this->container()->get(IntegrityChecker::class)->check($index);
    $this->assertNull($report->getFinding('datasource_missing'));
    $this->assertSame(3, $report->samples['orphans']->count('orphaned'));

    $totals = $this->container()->get(RepairManager::class)->runScan($index, RepairType::DeleteOrphans);
    $this->assertSame(3, $totals['affected']);
    $this->assertCount(3, $this->documents());
  }

  /**
   * Only one scan of an index runs at a time, however many requests it takes.
   */
  public function testOnlyOneScanPerIndex(): void {
    $repair = $this->container()->get(RepairManager::class);
    $index = $this->indexWith(FALSE);
    $repair->claimScan($index, 'batch-a');
    $repair->claimScan($index, 'batch-a');
    try {
      $repair->deleteOrphansPage($index, NULL, FALSE, 'batch-b');
      $this->fail('A second operator\'s scan ran beside the first.');
    }
    catch (RepairException $e) {
      $this->assertStringContainsString('Another repair of this index is running', $e->getMessage());
    }
    $this->assertCount(6, $this->documents(), 'The refused scan deleted nothing.');

    // A refused scan cannot release the first one's claim.
    $repair->releaseScan($index, 'batch-b');
    try {
      $repair->claimScan($index, 'batch-b');
      $this->fail('The claim was released by a scan that never held it.');
    }
    catch (RepairException) {
    }
    // Its owner can, and then the other may start.
    $repair->releaseScan($index, 'batch-a');
    $repair->claimScan($index, 'batch-b');
    $this->addToAssertionCount(1);
  }

  /**
   * A claim that nobody renews lapses, so a closed browser tab blocks nothing.
   */
  public function testLapsedClaimIsTakenOver(): void {
    $repair = $this->container()->get(RepairManager::class);
    $index = $this->indexWith(FALSE);
    $now = $this->container()->get('datetime.time')->getCurrentTime();
    $key = 'search_api_integrity.scan.acme_content';
    $lapsed = $now - RepairManager::SCAN_CLAIM_TTL - 1;
    $this->container()->get('state')->set($key, ['token' => 'abandoned', 'time' => $lapsed]);
    $repair->claimScan($index, 'new');
    $this->assertSame('new', $this->container()->get('state')->get($key)['token']);
  }

  /**
   * Drush's scan holds the claim while it runs, and gives it back after.
   */
  public function testRunScanRespectsAndReleasesClaim(): void {
    $repair = $this->container()->get(RepairManager::class);
    $index = $this->indexWith(FALSE);
    $key = 'search_api_integrity.scan.acme_content';
    $state = $this->container()->get('state');

    $now = $this->container()->get('datetime.time')->getCurrentTime();
    $state->set($key, ['token' => 'someone-else', 'time' => $now]);
    try {
      $repair->runScan($index, RepairType::DeleteOrphans);
      $this->fail('A scan ran while another held the claim.');
    }
    catch (RepairException) {
    }
    $this->assertCount(6, $this->documents());
    $this->assertSame('someone-else', $state->get($key)['token'], 'The other scan keeps its claim.');

    $state->delete($key);
    $repair->runScan($index, RepairType::DeleteOrphans);
    $this->assertNull($state->get($key), 'The claim is released.');
  }

  /**
   * A dry run counts what a scan would do and does none of it.
   */
  public function testDryRunScanChangesNothing(): void {
    $repair = $this->container()->get(RepairManager::class);
    $index = $this->indexWith(FALSE);
    $totals = $repair->runScan($index, RepairType::DeleteOrphans, NULL, TRUE);
    $this->assertSame(['checked' => 6, 'affected' => 3], $totals);
    $this->assertCount(6, $this->documents());
    $this->assertSame(3, $index->getTrackerInstance()->getTotalItemsCount());
  }

}
