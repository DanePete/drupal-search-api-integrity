<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\entity_test\Entity\EntityTestMulRevChanged;
use Drupal\entity_test\EntityTestHelper;
use Drupal\KernelTests\KernelTestBase;
use Drupal\search_api\Backend\BackendInterface;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\ServerInterface;
use Drupal\search_api_integrity\Check\IntegrityChecker;
use Drupal\search_api_integrity\Inspector\BackendFacts;
use Drupal\search_api_integrity\Report\Finding;
use Drupal\search_api_integrity\Report\IndexReport;
use Drupal\search_api_integrity\Report\Severity;
use Drupal\search_api_integrity\Report\TrackerFacts;

/**
 * Shared set-up: a database server, an index and made-up content.
 */
abstract class IntegrityKernelTestBase extends KernelTestBase {

  /**
   * The entity type the test indexes hold.
   */
  protected const ENTITY_TYPE = 'entity_test_mulrev_changed';

  /**
   * The datasource ID of that entity type.
   */
  protected const DATASOURCE = 'entity:entity_test_mulrev_changed';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'field',
    'search_api',
    'search_api_db',
    'search_api_integrity',
    'search_api_integrity_test',
    'system',
    'text',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('search_api', ['search_api_item']);
    $this->installEntitySchema('user');
    $this->installEntitySchema(static::ENTITY_TYPE);
    $this->installEntitySchema('search_api_task');
    $this->installConfig(['search_api', 'search_api_integrity']);
    EntityTestHelper::createBundle('item', NULL, static::ENTITY_TYPE);
    EntityTestHelper::createBundle('article', NULL, static::ENTITY_TYPE);
    // Track existing items at once instead of in a batch nobody runs.
    $this->container()->get('state')->set('search_api_use_tracking_batch', FALSE);
  }

  /**
   * Returns the test container.
   *
   * Drupal 12 types the container property as nullable, so reading it through
   * here keeps the type non-null on both supported core majors.
   */
  protected function container(): ContainerBuilder {
    $container = $this->container;
    if (!$container instanceof ContainerBuilder) {
      throw new \LogicException('The test container is not booted yet.');
    }
    return $container;
  }

  /**
   * Creates a Search API database server.
   */
  protected function createDatabaseServer(string $id = 'acme_db'): ServerInterface {
    $server = Server::create([
      'id' => $id,
      'name' => 'Acme database',
      'backend' => 'search_api_db',
      'backend_config' => [
        'database' => 'default:default',
        'min_chars' => 3,
        'matching' => 'words',
      ],
    ]);
    $server->save();
    return $server;
  }

  /**
   * Creates a server on the in-memory test backend.
   */
  protected function createMemoryServer(string $id = 'acme_memory'): ServerInterface {
    $server = Server::create([
      'id' => $id,
      'name' => 'Acme memory',
      'backend' => 'search_api_integrity_test_memory',
      'backend_config' => [],
    ]);
    $server->save();
    return $server;
  }

  /**
   * Creates an index of the test entities on a server.
   *
   * @param string|null $server_id
   *   The server, or NULL for none.
   * @param array<string, mixed> $values
   *   Values to override.
   */
  protected function createIndex(?string $server_id, array $values = []): IndexInterface {
    $index = Index::create($values + [
      'id' => 'acme_content',
      'name' => 'Acme content',
      'server' => $server_id,
      'datasource_settings' => [static::DATASOURCE => []],
      'tracker_settings' => ['default' => []],
      'field_settings' => [
        'name' => [
          'label' => 'Name',
          'type' => 'text',
          'datasource_id' => static::DATASOURCE,
          'property_path' => 'name',
        ],
        'type' => [
          'label' => 'Type',
          'type' => 'string',
          'datasource_id' => static::DATASOURCE,
          'property_path' => 'type',
        ],
      ],
      'options' => ['index_directly' => FALSE, 'cron_limit' => 50],
    ]);
    $index->save();
    return $index;
  }

  /**
   * Creates made-up entities.
   *
   * @return list<int>
   *   The new entity IDs.
   */
  protected function createEntities(int $count, string $prefix = 'Northwind item', string $bundle = 'item'): array {
    $ids = [];
    for ($i = 1; $i <= $count; $i++) {
      $entity = EntityTestMulRevChanged::create(['name' => "$prefix $i", 'type' => $bundle]);
      $entity->save();
      $ids[] = (int) $entity->id();
    }
    return $ids;
  }

  /**
   * Indexes everything the tracker has queued.
   */
  protected function indexAll(IndexInterface $index): int {
    $total = 0;
    do {
      $indexed = $index->indexItems(100);
      $total += $indexed;
    } while ($indexed > 0);
    return $total;
  }

  /**
   * Reloads an index so its plugins see current configuration.
   */
  protected function reloadIndex(string $id = 'acme_content'): IndexInterface {
    $this->container()->get('entity_type.manager')->getStorage('search_api_index')->resetCache([$id]);
    $this->container()->get('entity_type.manager')->getStorage('search_api_server')->resetCache();
    $index = Index::load($id);
    $this->assertInstanceOf(IndexInterface::class, $index);
    return $index;
  }

  /**
   * Checks an index.
   */
  protected function check(IndexInterface $index, ?int $sample_size = NULL): IndexReport {
    return $this->container()->get(IntegrityChecker::class)->check($this->reloadIndex((string) $index->id()), $sample_size);
  }

  /**
   * Returns the finding codes of a report at or above a severity.
   *
   * @return list<string>
   *   Codes, worst first.
   */
  protected function codes(IndexReport $report, Severity $at_least = Severity::Info): array {
    return array_map(static fn (Finding $finding): string => $finding->code, $report->findingsAtLeast($at_least));
  }

  /**
   * Returns a finding that must exist.
   */
  protected function finding(IndexReport $report, string $code): Finding {
    $finding = $report->getFinding($code);
    $this->assertNotNull($finding, sprintf('Finding "%s" was raised; got: %s', $code, implode(', ', $this->codes($report, Severity::Ok))));
    return $finding;
  }

  /**
   * Returns an index's backend plugin.
   */
  protected function backendOf(IndexInterface $index): BackendInterface {
    $server = $index->getServerInstance();
    $this->assertNotNull($server);
    return $server->getBackend();
  }

  /**
   * Returns an index's server.
   */
  protected function serverOf(IndexInterface $index): ServerInterface {
    $server = $index->getServerInstance();
    $this->assertNotNull($server);
    return $server;
  }

  /**
   * Returns a report's tracker facts, which must exist.
   */
  protected function trackerFacts(IndexReport $report): TrackerFacts {
    $this->assertNotNull($report->tracker);
    return $report->tracker;
  }

  /**
   * Returns a report's backend facts, which must exist.
   */
  protected function backendFacts(IndexReport $report): BackendFacts {
    $this->assertNotNull($report->backend);
    return $report->backend;
  }

  /**
   * Loads a test entity, which must exist.
   */
  protected function loadEntity(int $id): EntityTestMulRevChanged {
    $this->container()->get('entity_type.manager')->getStorage(static::ENTITY_TYPE)->resetCache([$id]);
    $entity = EntityTestMulRevChanged::load($id);
    $this->assertInstanceOf(EntityTestMulRevChanged::class, $entity);
    return $entity;
  }

  /**
   * Returns the item ID of a test entity.
   */
  protected function itemId(int $entity_id, string $langcode = 'en'): string {
    return static::DATASOURCE . '/' . $entity_id . ':' . $langcode;
  }

}
