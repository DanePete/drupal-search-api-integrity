<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Kernel;

use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Plugin\search_api_integrity\inspector\SolrInspector;
use Drupal\search_api_integrity\Render\ReportBuilder;
use Drupal\search_api_integrity\Repair\RepairException;
use Drupal\search_api_integrity\Repair\RepairManager;
use Drupal\search_api_integrity\Repair\RepairType;
use Drupal\search_api_integrity\Report\Severity;
use Drupal\search_api_integrity\Solr\LukeFieldComparator;
use Drupal\search_api_solr\SolrBackendInterface;
use Drupal\search_api_solr\Utility\Utility as SolrUtility;
use Drupal\Tests\search_api_integrity\Traits\SolrCollectionTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reproduces each failure mode against a real SolrCloud collection.
 *
 * Every test makes its own collection from Search API Solr's jump-start
 * configset and deletes it afterwards. Skipped when no SolrCloud is found.
 */
#[CoversClass(SolrInspector::class)]
#[CoversClass(LukeFieldComparator::class)]
#[Group('search_api_integrity')]
#[Group('search_api_integrity_solr')]
#[RunTestsInSeparateProcesses]
class SolrBackendCheckTest extends IntegrityKernelTestBase {

  use SolrCollectionTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'field',
    'language',
    'search_api',
    'search_api_solr',
    'search_api_integrity',
    'search_api_integrity_test',
    'system',
    'text',
    'user',
  ];

  /**
   * The collection the server points at.
   */
  protected string $collection;

  /**
   * The index under test.
   */
  protected IndexInterface $index;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->requireSolrCloud();
    $this->installConfig(['search_api_solr']);
    $this->collection = $this->createSolrCollection();
    $this->createSolrServer('acme_solr', $this->collection);
    $this->index = $this->createIndex('acme_solr');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->deleteSolrCollections();
    parent::tearDown();
  }

  /**
   * Indexes everything and commits.
   */
  protected function indexAndCommit(): int {
    // Indexing runs in a later request than the edits, as cron or Drush
    // does. The test entity type stamps saves with the wall clock, which a
    // slow run carries well past the request time Solr stamps documents with.
    $this->startRequest(time());
    $count = $this->indexAll($this->reloadIndex());
    $this->solrCommit($this->collection);
    return $count;
  }

  /**
   * Makes the request time a given moment, as a new request would.
   */
  protected function startRequest(int $time): void {
    $stack = $this->container()->get('request_stack');
    $request = Request::create('/');
    $request->server->set('REQUEST_TIME', $time);
    // The test's teardown reads the session from the current request.
    $current = $stack->getCurrentRequest();
    if ($current !== NULL && $current->hasSession()) {
      $request->setSession($current->getSession());
    }
    $stack->push($request);
  }

  /**
   * Content edited during a long indexing run is not called outdated.
   *
   * Search API Solr stamps every document with the time its indexing run
   * started, so content edited while a long run was going looks newer than
   * its document. The tracker heard of that edit, unlike a direct database
   * update (see testOutdatedDocumentAfterDirectUpdate).
   */
  public function testEditDuringLongRunIsNotOutdated(): void {
    $ids = $this->createEntities(3);
    $start = time();
    $this->startRequest($start);
    $this->indexAll($this->reloadIndex());
    $this->solrCommit($this->collection);
    $this->assertNull($this->check($this->index)->getFinding('items_outdated'));

    // An hour into a long run, an editor saves item 1 in their own request.
    $this->startRequest($start + 3600);
    $entity = $this->loadEntity($ids[0]);
    // A second past the request time: the test entity type swaps a changed
    // time equal to it for the wall clock.
    $entity->setName('Northwind item 1, edited')->setChangedTime($start + 3601)->save();
    // The long run, still on its own request time, indexes the edit.
    $this->container()->get('request_stack')->pop();
    $this->assertSame(1, $this->indexAll($this->reloadIndex()));
    $this->solrCommit($this->collection);
    $this->assertNull($this->check($this->index)->getFinding('items_outdated'), 'An edit Search API tracked is not outdated.');
  }

  /**
   * The targeted Solr index ID of the test index.
   */
  protected function solrIndexId(): string {
    $backend = $this->backendOf($this->reloadIndex());
    $this->assertInstanceOf(SolrBackendInterface::class, $backend);
    return (string) $backend->getTargetedIndexId($this->reloadIndex());
  }

  /**
   * A healthy index: counts from one facet request, Luke facts, no findings.
   */
  public function testHealthyIndex(): void {
    $this->createEntities(6);
    $this->assertSame(6, $this->indexAndCommit());

    $report = $this->check($this->index);
    $this->assertSame([], $this->codes($report, Severity::Ok));
    $this->assertSame('solr', $report->inspectorId);
    $backend = $report->backend;
    $this->assertNotNull($backend);
    $hash = SolrUtility::getSiteHash();
    $this->assertSame($hash, $backend->siteHash);
    $this->assertSame(6, $backend->current);
    $this->assertSame(6, $backend->visible);
    $this->assertSame(6, $backend->collectionTotal);
    $this->assertSame([$hash], array_keys($backend->siteHashes));
    $this->assertNotNull($backend->siteHashes[$hash]['last_written']);
    $this->assertEqualsWithDelta(time(), $backend->siteHashes[$hash]['last_written'], 600);
    $this->assertSame(6, $backend->extra['luke_num_docs']);
    $this->assertStringContainsString('/solr/' . $this->collection . '/', (string) $backend->endpoint);
    $this->assertStringNotContainsString('@', (string) $backend->endpoint);
    $this->assertSame(6, $report->samples['missing']->sampled);
    $this->assertSame(6, $report->samples['orphans']->sampled);
  }

  /**
   * Documents under another hash are counted, reported, and deleted alone.
   *
   * The documents are written straight to Solr in the shape Search API Solr
   * gives them, because Search API Solr caches the site hash for the life of
   * the process. The functional test reproduces the same state by indexing
   * under one hash, changing it, and indexing again.
   */
  public function testStaleHashIsReportedAndDeletedNarrowly(): void {
    $this->createEntities(4);
    $this->indexAndCommit();
    $index_id = $this->solrIndexId();
    $documents = [];
    foreach ([1, 2, 3] as $n) {
      $documents[] = [
        'id' => "old000-$index_id-entity:entity_test_mulrev_changed/$n:en",
        'index_id' => $index_id,
        'hash' => 'old000',
        'ss_search_api_id' => "entity:entity_test_mulrev_changed/$n:en",
        'timestamp' => '2024-03-01T10:00:00Z',
      ];
    }
    // Another index of the old site, and another live site's documents of
    // this index ID: neither may be touched.
    foreach (['x1', 'x2'] as $item) {
      $documents[] = [
        'id' => "old000-acme_other-$item",
        'index_id' => 'acme_other',
        'hash' => 'old000',
        'ss_search_api_id' => $item,
      ];
    }
    $documents[] = [
      'id' => "live99-$index_id-y1",
      'index_id' => $index_id,
      'hash' => 'live99',
      'ss_search_api_id' => 'y1',
      'timestamp' => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
    ];
    $this->solrAdd($this->collection, $documents);

    $report = $this->check($this->index);
    $backend = $report->backend;
    $this->assertNotNull($backend);
    $this->assertSame(4, $backend->current);
    // Without "this site only", searches see every hash of the index.
    $this->assertSame(8, $backend->visible);
    $this->assertSame(10, $backend->collectionTotal);
    $this->assertSame(3, $backend->siteHashes['old000']['count']);
    $this->assertSame(strtotime('2024-03-01T10:00:00Z'), $backend->siteHashes['old000']['last_written']);
    $this->assertContains(['hash' => 'old000', 'index' => 'acme_other', 'count' => 2], $backend->otherIndexes);
    // Only the hash nobody has written to for a long time is stale; the
    // other was written a minute ago, so a live site probably owns it.
    $stale = array_values(array_filter($report->findings, static fn ($f): bool => $f->code === 'stale_hash'));
    $this->assertCount(1, $stale);
    $this->assertSame('old000', $stale[0]->repairArguments['hash']);
    $this->assertSame(Severity::Error, $stale[0]->severity);
    $this->assertSame(RepairType::DeleteHash, $stale[0]->repair);
    $this->assertStringContainsString('2024-03-01', (string) $stale[0]->message);
    // Prevention is suggested too, since searches are not filtered by hash.
    $this->assertSame(Severity::Info, $this->finding($report, 'site_hash_unfiltered')->severity);

    $repair = $this->container()->get(RepairManager::class);
    // The current hash is never deletable this way.
    try {
      $repair->deleteSiteHash($this->reloadIndex(), (string) $backend->siteHash);
      $this->fail('The current site hash was accepted for deletion.');
    }
    catch (RepairException) {
    }
    // A trusted hash is reported as information and refused.
    $this->config('search_api_integrity.settings')->set('trusted_site_hashes', ['live99'])->save();
    $trusted = $this->check($this->index);
    $this->assertSame(Severity::Info, $this->finding($trusted, 'other_site_hash')->severity);
    // Even with the live-site guard waived, so the trust list alone refuses.
    try {
      $repair->deleteSiteHash($this->reloadIndex(), 'live99', TRUE);
      $this->fail('A trusted site hash was accepted for deletion.');
    }
    catch (RepairException $e) {
      $this->assertStringContainsString('trusted hashes', $e->getMessage());
    }
    $this->assertSame(1, $this->solrCount($this->collection, ['+hash:live99']));

    $this->assertSame(3, $repair->deleteSiteHash($this->reloadIndex(), 'old000'));
    $this->assertSame(0, $this->solrCount($this->collection, ['+index_id:' . $index_id . ' +hash:old000']));
    $this->assertSame(2, $this->solrCount($this->collection, ['+index_id:acme_other +hash:old000']));
    $this->assertSame(1, $this->solrCount($this->collection, ['+hash:live99']));
    $this->assertSame(4, $this->solrCount($this->collection, ['+hash:' . $backend->siteHash]));
    $after = $this->check($this->index);
    $this->assertNull($after->getFinding('stale_hash'));
    $this->assertSame(Severity::Info, $after->severity());
  }

  /**
   * With "Retrieve results for this site only", stale hashes are a warning.
   */
  public function testHiddenStaleHashIsWarning(): void {
    $server = $this->serverOf($this->reloadIndex());
    $config = $server->getBackendConfig();
    $config['site_hash'] = TRUE;
    $server->setBackendConfig($config)->save();
    $this->createEntities(2);
    $this->indexAndCommit();
    $index_id = $this->solrIndexId();
    $this->solrAdd($this->collection, [
      ['id' => "old000-$index_id-z1", 'index_id' => $index_id, 'hash' => 'old000', 'ss_search_api_id' => 'z1'],
    ]);

    $report = $this->check($this->index);
    $this->assertTrue($this->backendFacts($report)->filtersBySiteHash);
    $this->assertSame(2, $this->backendFacts($report)->visible);
    // Written seconds ago, so a live site's until the guard says otherwise.
    $this->assertSame(Severity::Warning, $this->finding($report, 'active_other_hash')->severity);
    $this->assertNull($report->getFinding('stale_hash'));
    $this->config('search_api_integrity.settings')->set('stale_hash_grace', 0)->save();
    $report = $this->check($this->index);
    $this->assertSame(Severity::Warning, $this->finding($report, 'stale_hash')->severity);
    $this->assertNull($report->getFinding('site_hash_unfiltered'));
  }

  /**
   * A cloned database pointed at a fresh core: tracker 100%, core empty.
   */
  public function testEmptyCoreAfterCloneIsReportedAndReindexed(): void {
    $this->createEntities(5);
    $this->indexAndCommit();
    $this->assertSame([], $this->codes($this->check($this->index), Severity::Warning));

    // The "other environment": same database (tracker says 5 indexed), its
    // own empty core.
    $fresh = $this->createSolrCollection();
    $server = $this->serverOf($this->reloadIndex());
    $config = $server->getBackendConfig();
    $config['connector_config']['core'] = $fresh;
    $server->setBackendConfig($config)->save();

    $report = $this->check($this->index);
    $this->assertSame(5, $this->trackerFacts($report)->indexed);
    $this->assertSame(0, $this->backendFacts($report)->current);
    $this->assertSame(Severity::Error, $report->severity());
    $this->assertSame(RepairType::Reindex, $this->finding($report, 'backend_empty')->repair);

    $this->assertSame(5, $this->container()->get(RepairManager::class)->reindex($this->reloadIndex()));
    $this->assertSame(5, $this->indexAll($this->reloadIndex()));
    $this->solrCommit($fresh);
    $this->assertSame(5, $this->solrCount($fresh));
    $this->assertSame([], $this->codes($this->check($this->index), Severity::Ok));
    // The original core was never touched.
    $this->assertSame(5, $this->solrCount($this->collection));
  }

  /**
   * Missing documents and orphans, found by sampling and repaired by scans.
   */
  public function testMissingAndOrphanedDocuments(): void {
    $ids = $this->createEntities(8);
    $this->indexAndCommit();
    // Two documents disappear from Solr while the tracker keeps them.
    $this->backendOf($this->reloadIndex())->deleteItems($this->reloadIndex(), [
      $this->itemId($ids[0]),
      $this->itemId($ids[1]),
    ]);
    $this->solrCommit($this->collection);
    // One entity is deleted while the index is read-only: its document stays.
    $this->reloadIndex()->set('read_only', TRUE)->save();
    $this->loadEntity($ids[7])->delete();
    $this->reloadIndex()->set('read_only', FALSE)->save();

    $report = $this->check($this->index);
    $this->assertSame(7, $this->trackerFacts($report)->indexed);
    $this->assertSame(6, $this->backendFacts($report)->current);
    $this->assertSame(2, $report->samples['missing']->count('missing'));
    $this->assertSame(1, $report->samples['orphans']->count('orphaned'));
    $this->finding($report, 'items_missing');
    $this->assertSame([$this->itemId($ids[7])], $this->finding($report, 'orphans')->details['examples']['orphaned']);

    $repair = $this->container()->get(RepairManager::class);
    $this->assertSame(['checked' => 7, 'affected' => 2], $repair->runScan($this->reloadIndex(), RepairType::RequeueMissing));
    $this->assertSame(['checked' => 6, 'affected' => 1], $repair->runScan($this->reloadIndex(), RepairType::DeleteOrphans));
    $this->indexAndCommit();
    $after = $this->check($this->index);
    $this->assertSame(7, $this->backendFacts($after)->current);
    $this->assertSame([], $this->codes($after, Severity::Ok));
  }

  /**
   * Content changed behind Drupal's back leaves outdated documents.
   */
  public function testOutdatedDocumentsAreReported(): void {
    $ids = $this->createEntities(4);
    $this->indexAndCommit();
    $this->assertNull($this->check($this->index)->getFinding('items_outdated'));

    // A direct database update: the content changes, the tracker never hears.
    $storage = $this->container()->get('entity_type.manager')->getStorage(static::ENTITY_TYPE);
    assert($storage instanceof SqlEntityStorageInterface);
    $later = $this->container()->get('datetime.time')->getRequestTime() + 3600;
    foreach ($storage->getTableMapping()->getTableNames() as $table) {
      if ($this->container()->get('database')->schema()->fieldExists($table, 'changed')) {
        $this->container()->get('database')->update($table)
          ->fields(['changed' => $later])
          ->condition('id', [$ids[1], $ids[2]], 'IN')
          ->execute();
      }
    }
    $storage->resetCache();

    $report = $this->check($this->index);
    $finding = $this->finding($report, 'items_outdated');
    $this->assertSame(Severity::Warning, $finding->severity);
    $this->assertSame(RepairType::Reindex, $finding->repair);
    $this->assertSame(2, $report->samples['missing']->count('outdated'));
    $this->assertEqualsCanonicalizing([$this->itemId($ids[1]), $this->itemId($ids[2])], $finding->details['examples']['outdated']);
    $this->assertStringStartsWith('2 items changed after their documents were written', (string) $finding->message);

    // The repair queues the items again. (Re-checking afterwards would not
    // prove anything here: the test request's clock cannot move past the
    // changed time written above.)
    $this->assertSame(4, $this->container()->get(RepairManager::class)->reindex($this->reloadIndex()));
  }

  /**
   * Orphans are deleted even while Search API Solr's "empty index" flag is on.
   *
   * After "drush search-api-solr:index-parallel" on an empty index, Search
   * API Solr's own deleteItems() does nothing for an hour.
   */
  public function testOrphansDeletedDespiteEmptyIndexFlag(): void {
    $ids = $this->createEntities(3);
    $this->indexAndCommit();
    $this->reloadIndex()->set('read_only', TRUE)->save();
    $this->loadEntity($ids[0])->delete();
    $this->reloadIndex()->set('read_only', FALSE)->save();
    $this->container()->get('state')->set('search_api.index.acme_content.indexing_empty', time());

    $result = $this->container()->get(RepairManager::class)->runScan($this->reloadIndex(), RepairType::DeleteOrphans);
    $this->assertSame(1, $result['affected']);
    $this->assertSame(2, $this->solrCount($this->collection));
  }

  /**
   * A schema change that makes Solr reject every write is detected.
   */
  public function testIndexOptionsConflictIsDetected(): void {
    $ids = $this->createEntities(3);
    $this->indexAndCommit();
    // Stop storing offsets for English text while the segments hold them.
    $this->uploadConfigset($this->collection, static function (string $dir): void {
      $file = "$dir/schema_extra_types.xml";
      $xml = (string) file_get_contents($file);
      $changed = str_replace('<fieldType name="text_en" class="solr.TextField" positionIncrementGap="100" storeOffsetsWithPositions="true">', '<fieldType name="text_en" class="solr.TextField" positionIncrementGap="100">', $xml);
      assert($changed !== $xml, 'The text_en field type was found.');
      file_put_contents($file, $changed);
    }, TRUE);

    $report = $this->check($this->index);
    $finding = $this->finding($report, 'index_options_conflict');
    $this->assertSame(Severity::Error, $finding->severity);
    $fields = array_column($finding->details['fields'], 'flags', 'field');
    $this->assertArrayHasKey('tm_X3b_en_name', $fields);
    $this->assertSame(['H' => 'index'], $fields['tm_X3b_en_name']);

    // And it is real: Solr now refuses the changed document.
    $this->loadEntity($ids[0])->set('name', 'Northwind item changed')->save();
    $this->indexAll($this->reloadIndex());
    $this->assertSame(1, $this->reloadIndex()->getTrackerInstance()->getRemainingItemsCount());
  }

  /**
   * An unreachable Solr is an error, and its message carries no password.
   */
  public function testUnreachableServer(): void {
    $overrides = ['host' => 'solr-down.example.test', 'timeout' => 2];
    if (str_contains($this->connectorId(), 'basic_auth')) {
      $overrides += ['username' => 'acme', 'password' => 'n0t-a-real-secret'];
    }
    $this->createSolrServer('acme_down', $this->collection, [], $overrides);
    $index = $this->createIndex('acme_down', ['id' => 'acme_down_content', 'name' => 'Acme down']);
    $report = $this->check($index);
    $finding = $this->finding($report, 'backend_unavailable');
    $this->assertSame(Severity::Error, $finding->severity);
    $this->assertStringNotContainsString('n0t-a-real-secret', (string) $finding->message);
    $this->assertStringNotContainsString('n0t-a-real-secret', (string) json_encode($report->export()));
  }

  /**
   * Writes documents of this index under another site hash.
   *
   * @param string $hash
   *   The hash.
   * @param int $count
   *   How many documents.
   * @param int $age
   *   Seconds since they were written.
   */
  protected function addDocumentsUnder(string $hash, int $count, int $age): void {
    $index_id = $this->solrIndexId();
    $documents = [];
    for ($n = 1; $n <= $count; $n++) {
      $documents[] = [
        'id' => "$hash-$index_id-z$n",
        'index_id' => $index_id,
        'hash' => $hash,
        'ss_search_api_id' => "entity:entity_test_mulrev_changed/9$n:en",
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z', time() - $age),
      ];
    }
    $this->solrAdd($this->collection, $documents);
  }

  /**
   * Another live site's documents are never offered as stale, nor deleted.
   *
   * Two live sites sharing a core and an index ID are a normal setup, and
   * the only thing that tells a dead hash from a live one is when its newest
   * document was written.
   */
  public function testRecentlyWrittenHashIsNotOfferedAndNeedsExplicitConsent(): void {
    $this->createEntities(3);
    $this->indexAndCommit();
    $this->addDocumentsUnder('acme4a', 4, 30);

    $report = $this->check($this->index);
    $this->assertNull($report->getFinding('stale_hash'), 'A hash written to seconds ago is not stale.');
    $finding = $this->finding($report, 'active_other_hash');
    $this->assertSame(Severity::Error, $finding->severity, 'Without "this site only", its documents are in this site\'s results.');
    $this->assertNull($finding->repair, 'No repair is offered.');
    $this->assertStringContainsString('acme4a', (string) $finding->message);
    $this->assertStringContainsString('trusted site hashes', (string) $finding->message);
    $this->assertSame(Severity::Info, $this->finding($report, 'site_hash_unfiltered')->severity);

    $repair = $this->container()->get(RepairManager::class);
    $facts = $repair->siteHashFacts($this->reloadIndex(), 'acme4a');
    $this->assertSame(4, $facts['count']);
    $this->assertTrue($facts['may_be_live']);
    try {
      $repair->deleteSiteHash($this->reloadIndex(), 'acme4a');
      $this->fail('Another live site\'s documents were deleted without consent.');
    }
    catch (RepairException $e) {
      $this->assertStringContainsString('another live site may still be using it', $e->getMessage());
    }
    $this->assertSame(4, $this->solrCount($this->collection, ['+hash:acme4a']), 'Nothing was deleted.');

    // With explicit consent it goes, and only it.
    $this->assertSame(4, $repair->deleteSiteHash($this->reloadIndex(), 'acme4a', TRUE));
    $this->assertSame(0, $this->solrCount($this->collection, ['+hash:acme4a']));
    $this->assertSame(3, $this->solrCount($this->collection, ['+hash:' . $this->backendFacts($this->check($this->index))->siteHash]));
  }

  /**
   * The grace period decides, and turning it off restores the old rule.
   */
  public function testGracePeriodDecidesWhetherHashIsStale(): void {
    $this->createEntities(2);
    $this->indexAndCommit();
    $this->addDocumentsUnder('acme5a', 2, 3600);
    $settings = $this->config('search_api_integrity.settings');

    $settings->set('stale_hash_grace', 7200)->save();
    $this->assertNotNull($this->check($this->index)->getFinding('active_other_hash'), 'An hour ago is within two hours.');
    $this->assertNull($this->check($this->index)->getFinding('stale_hash'));

    $settings->set('stale_hash_grace', 1800)->save();
    $report = $this->check($this->index);
    $this->assertNull($report->getFinding('active_other_hash'), 'An hour ago is outside half an hour.');
    $this->assertSame(RepairType::DeleteHash, $this->finding($report, 'stale_hash')->repair);
    $this->assertFalse($this->container()->get(RepairManager::class)->siteHashFacts($this->reloadIndex(), 'acme5a')['may_be_live']);

    $settings->set('stale_hash_grace', 0)->save();
    $this->addDocumentsUnder('acme6a', 1, 0);
    $report = $this->check($this->index);
    $this->assertNull($report->getFinding('active_other_hash'), 'Grace 0 turns the guard off.');
    $this->assertSame(1, $this->backendFacts($report)->siteHashes['acme6a']['count']);
    $this->assertSame(1, $this->container()->get(RepairManager::class)->deleteSiteHash($this->reloadIndex(), 'acme6a'));
  }

  /**
   * A hash the delete route cannot carry is shown, escaped, without a link.
   *
   * A site hash set in settings.php may hold any characters, and another
   * writer to a shared core may store anything in the hash field. Such a
   * hash is deleted with Drush only; the Integrity tab must still render,
   * and show what Solr returned as text, never as markup.
   */
  public function testUnusualHashIsShownWithoutLink(): void {
    $this->createEntities(2);
    $this->indexAndCommit();
    $this->addDocumentsUnder('acme.old', 2, 30 * 86400);
    $this->addDocumentsUnder('<em>acme</em>', 1, 30 * 86400);
    $this->setUpCurrentUser([], ['administer search_api']);
    // The report prints dates in the "short" format.
    $this->installConfig(['system']);

    $index = $this->reloadIndex();
    $report = $this->check($index);
    $stale = [];
    foreach ($report->findings as $finding) {
      if ($finding->code === 'stale_hash') {
        $stale[(string) ($finding->repairArguments['hash'] ?? '')] = $finding->repair;
      }
    }
    $this->assertSame(RepairType::DeleteHash, $stale['acme.old'] ?? NULL);
    $this->assertSame(RepairType::DeleteHash, $stale['<em>acme</em>'] ?? NULL);

    $build = $this->container()->get(ReportBuilder::class)->buildIndexReport($index, $report);
    $html = (string) $this->container()->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('acme.old', $html);
    $this->assertStringContainsString('search-api-integrity:repair', $html, 'The Drush command is offered instead.');
    $this->assertStringNotContainsString('/integrity/delete-hash/acme.old', $html);
    $this->assertStringNotContainsString('<em>acme</em>', $html, 'A value from Solr is never markup.');
    $this->assertStringContainsString('&lt;em&gt;acme&lt;/em&gt;', $html);
  }

  /**
   * A blocked schema or Luke request is a finding, never a green index.
   */
  public function testBlockedSchemaAndLukeRequestsAreReported(): void {
    $this->createEntities(3);
    $this->indexAndCommit();
    $this->assertSame([], $this->codes($this->check($this->index), Severity::Ok), 'Healthy when nothing is blocked.');

    // The test servers skip the schema check, as a site with a hand-made
    // configset does; switch it back on, so a blocked request matters.
    $server = $this->serverOf($this->reloadIndex());
    $config = $server->getBackendConfig();
    $config['connector_config']['skip_schema_check'] = FALSE;
    $server->setBackendConfig($config)->save();

    $this->container()->get('state')->set('search_api_integrity_test.blocked_solr', ['luke', 'schema']);
    $report = $this->check($this->index);
    $this->assertSame('search_api_integrity_test_blocked_solr', $report->inspectorId);
    $luke = $this->finding($report, 'luke_unchecked');
    $schema = $this->finding($report, 'schema_unchecked');
    $this->assertSame(Severity::Warning, $luke->severity);
    $this->assertSame(Severity::Warning, $schema->severity);
    $this->assertSame(Severity::Warning, $report->severity(), 'The index is not green.');
    $this->assertStringContainsString('403', (string) $luke->message);
    foreach ([$luke, $schema] as $finding) {
      $this->assertStringNotContainsString('n0t-a-real-secret', (string) $finding->message);
      $this->assertStringNotContainsString('n0t-a-real-secret', (string) json_encode($report->export()));
    }

    // Each is reported on its own.
    $this->container()->get('state')->set('search_api_integrity_test.blocked_solr', ['luke']);
    $report = $this->check($this->index);
    $this->assertNotNull($report->getFinding('luke_unchecked'));
    $this->assertNull($report->getFinding('schema_unchecked'));
    // The counts themselves were still checked.
    $this->assertSame(3, $this->backendFacts($report)->current);
  }

}
