<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Kernel;

use Drupal\Component\Uuid\Php as Uuid;
use Drupal\Core\Database\Database;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Check\IntegrityChecker;
use Drupal\search_api_integrity\Report\Severity;
use Drupal\search_api_solr\SolrBackendInterface;
use Drupal\search_api_solr\Utility\Utility as SolrUtility;
use Drupal\Tests\search_api_integrity\Traits\SolrCollectionTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Guards the cost of a check, and measures it at scale on request.
 *
 * The guard runs everywhere: the number of database queries a check makes
 * must not grow with the index. The benchmark builds an index of the size
 * given in SEARCH_API_INTEGRITY_BENCHMARK (rows are copied in bulk, then
 * checked as usual), asserts the time budgets, and writes its measurements
 * to search_api_integrity_benchmark.json in the temporary directory.
 */
#[CoversClass(IntegrityChecker::class)]
#[Group('search_api_integrity')]
#[RunTestsInSeparateProcesses]
class PerformanceTest extends IntegrityKernelTestBase {

  use SolrCollectionTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'field',
    'language',
    'search_api',
    'search_api_db',
    'search_api_solr',
    'search_api_integrity',
    'search_api_integrity_test',
    'system',
    'text',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->deleteSolrCollections();
    parent::tearDown();
  }

  /**
   * A check's query count is the same for 25 and 250 items.
   */
  public function testQueryCountDoesNotGrowWithTheIndex(): void {
    $this->createDatabaseServer();
    $index = $this->createIndex('acme_db');
    $this->config('search_api_integrity.settings')->set('sample_size', 10)->save();

    $this->createEntities(25);
    $this->indexAll($index);
    $small = $this->countQueries($index);

    $this->createEntities(225, 'Northwind bulk');
    $this->indexAll($this->reloadIndex());
    $large = $this->countQueries($index);

    $this->assertSame($small, $large, sprintf('A check made %d queries on 25 items and %d on 250.', $small, $large));
    // The absolute number is pinned too, so a new query per check is a
    // deliberate change.
    $this->assertLessThanOrEqual(40, $large);
  }

  /**
   * Measures checks at scale against the database backend and Solr.
   */
  public function testBenchmark(): void {
    $size = (int) getenv('SEARCH_API_INTEGRITY_BENCHMARK');
    if ($size < 1) {
      $this->markTestSkipped('Set SEARCH_API_INTEGRITY_BENCHMARK=100000 (an item count) to run the benchmark.');
    }
    $results = ['items' => $size, 'sample_size' => 200];

    // Create the indexes while there is one entity, so tracking and indexing
    // through Search API stay small; the bulk rows are copied in afterwards.
    $this->createDatabaseServer();
    $indexes = [
      'database' => $this->createIndex('acme_db', ['id' => 'acme_db_content', 'name' => 'Acme database content']),
    ];
    $collection = NULL;
    if (is_array(static::solrEndpoint())) {
      static::reapLeakedCollections();
      $this->installConfig(['search_api_solr']);
      $collection = $this->createSolrCollection();
      $this->createSolrServer('acme_solr', $collection);
      $indexes['solr'] = $this->createIndex('acme_solr', ['id' => 'acme_solr_content', 'name' => 'Acme Solr content']);
    }
    $this->createEntities(1);
    foreach ($indexes as $index) {
      $this->indexAll($index);
    }
    $this->cloneEntities($size);

    $this->fillTracker($indexes['database'], $size);
    $info = $this->container()->get('keyvalue')->get('search_api_db.indexes')->get('acme_db_content');
    $this->fillDatabaseIndex((string) $info['index_table'], $size);
    $results['database'] = $this->time($indexes['database']);
    $this->writeResults($results);
    $report = $this->check($indexes['database']);
    $this->assertSame([], $this->codes($report, Severity::Warning), 'The bulk-built database index is healthy: ' . implode(' / ', array_map(static fn ($f): string => (string) $f->message, $report->findings)));
    $this->assertLessThan(1000, $results['database']['ms_max'], 'A database check stays within its one-second budget.');

    if ($collection !== NULL) {
      $this->fillTracker($indexes['solr'], $size);
      $this->fillSolr($indexes['solr'], $collection, $size);
      $results['solr'] = $this->time($indexes['solr']);
      $this->writeResults($results);
      $report = $this->check($indexes['solr']);
      $this->assertSame([], $this->codes($report, Severity::Warning), 'The bulk-built Solr index is healthy: ' . implode(' / ', array_map(static fn ($f): string => (string) $f->message, $report->findings)));
      $this->assertLessThan(1000, $results['solr']['ms_max'], 'A Solr check stays within its one-second budget.');
    }
    $this->writeResults($results);
  }

  /**
   * Writes the measurements where the person running the benchmark finds them.
   *
   * @param array<string, mixed> $results
   *   The measurements so far.
   */
  protected function writeResults(array $results): void {
    $file = sys_get_temp_dir() . '/search_api_integrity_benchmark-' . Database::getConnection()->driver() . '.json';
    file_put_contents($file, json_encode($results, JSON_PRETTY_PRINT));
  }

  /**
   * Counts the database queries of one check.
   */
  protected function countQueries(IndexInterface $index): int {
    $index = $this->reloadIndex((string) $index->id());
    // Warm caches outside the measurement, as on a real site.
    $this->container()->get(IntegrityChecker::class)->check($index);
    Database::startLog('search_api_integrity');
    $this->container()->get(IntegrityChecker::class)->check($index);
    return count(Database::getLog('search_api_integrity'));
  }

  /**
   * Runs five checks and returns their timings.
   *
   * @return array{ms_min: int, ms_median: int, ms_max: int, memory_mb: float}
   *   Milliseconds and peak memory.
   */
  protected function time(IndexInterface $index): array {
    $timings = [];
    for ($run = 0; $run < 5; $run++) {
      $start = hrtime(TRUE);
      $this->check($index, 200);
      $timings[] = (int) round((hrtime(TRUE) - $start) / 1e6);
    }
    sort($timings);
    // One more run with query logging, to show where the time goes.
    Database::startLog('search_api_integrity_benchmark');
    $this->check($index, 200);
    $queries = Database::getLog('search_api_integrity_benchmark');
    usort($queries, static fn (array $a, array $b): int => $b['time'] <=> $a['time']);
    $slowest = [];
    foreach (array_slice($queries, 0, 5) as $query) {
      $slowest[] = [
        'ms' => (int) round($query['time'] * 1000),
        'query' => mb_strimwidth((string) $query['query'], 0, 160, '…'),
      ];
    }
    return [
      'ms_min' => $timings[0],
      'ms_median' => $timings[2],
      'ms_max' => $timings[4],
      'memory_mb' => round(memory_get_peak_usage(TRUE) / 1048576, 1),
      'queries' => count($queries),
      'query_ms' => (int) round(array_sum(array_column($queries, 'time')) * 1000),
      'slowest' => $slowest,
    ];
  }

  /**
   * Copies the first test entity's rows until there are $size entities.
   */
  protected function cloneEntities(int $size): void {
    $database = $this->container()->get('database');
    $storage = $this->container()->get('entity_type.manager')->getStorage(static::ENTITY_TYPE);
    assert($storage instanceof SqlEntityStorageInterface);
    $uuid = new Uuid();
    foreach ($storage->getTableMapping()->getTableNames() as $table) {
      if (!$database->schema()->fieldExists($table, 'id')) {
        continue;
      }
      $template = $database->select($table, 't')->fields('t')->condition('id', 1)->execute()?->fetchAssoc();
      if (!$template) {
        continue;
      }
      foreach (array_chunk(range(2, $size), 500) as $ids) {
        $insert = $database->insert($table)->fields(array_keys($template));
        foreach ($ids as $id) {
          $row = $template;
          $row['id'] = $id;
          if (array_key_exists('revision_id', $row)) {
            $row['revision_id'] = $id;
          }
          if (array_key_exists('uuid', $row)) {
            $row['uuid'] = $uuid->generate();
          }
          if (array_key_exists('name', $row)) {
            $row['name'] = "Northwind item $id";
          }
          $insert->values($row);
        }
        $insert->execute();
      }
    }
  }

  /**
   * Marks $size items as tracked and indexed.
   */
  protected function fillTracker(IndexInterface $index, int $size): void {
    $database = $this->container()->get('database');
    $database->delete('search_api_item')->condition('index_id', $index->id())->execute();
    foreach (array_chunk(range(1, $size), 1000) as $ids) {
      $insert = $database->insert('search_api_item')->fields(['index_id', 'datasource', 'item_id', 'changed', 'status']);
      foreach ($ids as $id) {
        $insert->values([$index->id(), static::DATASOURCE, $this->itemId($id), 1, 0]);
      }
      $insert->execute();
    }
  }

  /**
   * Fills the database backend's index table with $size rows.
   */
  protected function fillDatabaseIndex(string $table, int $size): void {
    $database = $this->container()->get('database');
    $database->truncate($table)->execute();
    foreach (array_chunk(range(1, $size), 1000) as $ids) {
      $insert = $database->insert($table)->fields(['item_id']);
      foreach ($ids as $id) {
        $insert->values([$this->itemId($id)]);
      }
      $insert->execute();
    }
  }

  /**
   * Writes $size documents shaped like Search API Solr's into a collection.
   */
  protected function fillSolr(IndexInterface $index, string $collection, int $size): void {
    $backend = $this->backendOf($this->reloadIndex((string) $index->id()));
    $this->assertInstanceOf(SolrBackendInterface::class, $backend);
    $index_id = (string) $backend->getTargetedIndexId($this->reloadIndex((string) $index->id()));
    $hash = SolrUtility::getSiteHash();
    // Written now, so no document is older than its (cloned) content.
    $written = gmdate('Y-m-d\TH:i:s\Z', $this->container()->get('datetime.time')->getRequestTime());
    foreach (array_chunk(range(1, $size), 5000) as $ids) {
      $documents = [];
      foreach ($ids as $id) {
        $documents[] = [
          'id' => "$hash-$index_id-" . $this->itemId($id),
          'index_id' => $index_id,
          'hash' => $hash,
          'ss_search_api_id' => $this->itemId($id),
          'ss_search_api_datasource' => static::DATASOURCE,
          'timestamp' => $written,
        ];
      }
      static::solrClient($this->endpoint(), 120)->post("/solr/$collection/update", [
        'query' => ['wt' => 'json'],
        'json' => $documents,
      ]);
    }
    $this->solrCommit($collection);
  }

}
