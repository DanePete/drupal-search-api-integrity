<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Plugin\search_api_integrity\inspector;

use Drupal\Core\Database\Connection;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Backend\BackendInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_db\Plugin\search_api\backend\Database;
use Drupal\search_api_integrity\Attribute\IntegrityInspector;
use Drupal\search_api_integrity\Inspector\BackendFacts;
use Drupal\search_api_integrity\Inspector\ScanPage;
use Drupal\search_api_integrity\Report\Finding;
use Drupal\search_api_integrity\Report\Severity;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Inspects the Search API database backend by reading its tables directly.
 *
 * The database backend keeps one denormalized table per index plus one table
 * per field, recorded in the "search_api_db.indexes" key-value collection.
 * Reading that table directly gives exact counts, cheap ID lookups and
 * key-based scans. The backend has no site hash: every environment's
 * documents live in that environment's own database.
 */
#[IntegrityInspector(
  id: 'database',
  label: new TranslatableMarkup('Database'),
  description: new TranslatableMarkup('Reads the Search API database backend tables directly, and checks that they exist.'),
  weight: 10,
)]
class DatabaseInspector extends GenericInspector {

  /**
   * The key-value collection the database backend records its tables in.
   */
  protected const DB_INFO_COLLECTION = 'search_api_db.indexes';

  /**
   * The key-value factory.
   */
  protected KeyValueFactoryInterface $keyValueFactory;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->keyValueFactory = $container->get('keyvalue');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function applies(BackendInterface $backend): bool {
    return $backend instanceof Database;
  }

  /**
   * {@inheritdoc}
   */
  public function inspect(IndexInterface $index): BackendFacts {
    try {
      $connection = $this->connection($index);
      $info = $this->dbInfo($index);
    }
    catch (\Throwable $e) {
      return BackendFacts::unavailable(static::safeMessage($e));
    }

    $table = $info['index_table'] ?? NULL;
    $endpoint = $table ? sprintf('%s (%s)', $table, $connection->getKey() . ':' . $connection->getTarget()) : NULL;
    if (!$table) {
      return new BackendFacts(
        available: TRUE,
        endpoint: $endpoint,
        findings: [
          new Finding(
            'storage_missing',
            Severity::Error,
            new TranslatableMarkup('The database backend has no storage recorded for this index, so nothing can be indexed or found. Edit the index, save it with no server, then save it with its server again to have the tables created.'),
          ),
        ],
      );
    }

    $missing_tables = [];
    $schema = $connection->schema();
    if (!$schema->tableExists($table)) {
      $missing_tables[] = $table;
    }
    foreach ($info['field_tables'] ?? [] as $field) {
      if (isset($field['table']) && $field['table'] !== $table && !$schema->tableExists($field['table'])) {
        $missing_tables[] = $field['table'];
      }
    }
    if ($missing_tables) {
      return new BackendFacts(
        available: TRUE,
        endpoint: $endpoint,
        findings: [
          new Finding(
            'storage_missing',
            Severity::Error,
            new TranslatableMarkup('@count database tables of this index are missing, so searches fail or return nothing. A database dump that skipped search tables causes this. Edit the index, save it with no server, then save it with its server again: the tables are recreated and everything is queued for reindexing.', ['@count' => count($missing_tables)]),
            ['tables' => $missing_tables],
          ),
        ],
      );
    }

    $count = (int) $connection->select($table, 't')->countQuery()->execute()?->fetchField();
    return new BackendFacts(
      available: TRUE,
      visible: $count,
      current: $count,
      endpoint: $endpoint,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function sampleItemIds(IndexInterface $index, int $limit): array {
    $table = $this->indexTable($index);
    if ($table === NULL || $limit < 1) {
      return [];
    }
    $query = $this->connection($index)->select($table, 't');
    $query->addField('t', 'item_id');
    $query->orderRandom();
    $query->range(0, $limit);
    return array_values(array_map('strval', $query->execute()?->fetchCol() ?? []));
  }

  /**
   * {@inheritdoc}
   */
  public function filterPresent(IndexInterface $index, array $item_ids): array {
    $table = $this->indexTable($index);
    if ($table === NULL || !$item_ids) {
      return [];
    }
    $connection = $this->connection($index);
    $present = [];
    foreach (array_chunk(array_values($item_ids), 500) as $chunk) {
      $found = $connection->select($table, 't')
        ->fields('t', ['item_id'])
        ->condition('t.item_id', $chunk, 'IN')
        ->execute()
        ?->fetchCol() ?? [];
      foreach ($found as $id) {
        $present[] = (string) $id;
      }
    }
    return array_values(array_intersect($item_ids, $present));
  }

  /**
   * {@inheritdoc}
   */
  public function scanItemIds(IndexInterface $index, ?string $cursor, int $limit): ScanPage {
    $table = $this->indexTable($index);
    if ($table === NULL) {
      return new ScanPage([], NULL);
    }
    $query = $this->connection($index)->select($table, 't');
    $query->fields('t', ['item_id']);
    if ($cursor !== NULL && $cursor !== '') {
      $query->condition('t.item_id', $cursor, '>');
    }
    $query->orderBy('t.item_id');
    $query->range(0, $limit);
    $ids = array_values(array_map('strval', $query->execute()?->fetchCol() ?? []));
    $next = count($ids) < $limit ? NULL : (string) end($ids);
    return new ScanPage($ids, $next);
  }

  /**
   * {@inheritdoc}
   */
  public function continueAfterDelete(ScanPage $page, ?string $cursor, int $deleted): ?string {
    // Key-based paging is unaffected by deletions behind the cursor.
    return $page->nextCursor;
  }

  /**
   * Returns the backend's database connection.
   *
   * @throws \LogicException
   *   When the index is not on a database backend.
   */
  protected function connection(IndexInterface $index): Connection {
    $backend = $index->getServerInstance()?->getBackend();
    if (!$backend instanceof Database) {
      throw new \LogicException('The index is not on a database backend.');
    }
    return $backend->getDatabase();
  }

  /**
   * Returns what the backend recorded about the index's tables.
   *
   * @return array<string, mixed>
   *   The stored information, or an empty array when there is none for this
   *   server (the backend ignores records written for another server too).
   */
  protected function dbInfo(IndexInterface $index): array {
    $info = $this->keyValueFactory->get(static::DB_INFO_COLLECTION)->get((string) $index->id(), []);
    if (!is_array($info) || ($info['server'] ?? NULL) !== $index->getServerId()) {
      return [];
    }
    return $info;
  }

  /**
   * Returns the index's main table name, if it exists.
   */
  protected function indexTable(IndexInterface $index): ?string {
    $table = $this->dbInfo($index)['index_table'] ?? NULL;
    if (!is_string($table) || !$this->connection($index)->schema()->tableExists($table)) {
      return NULL;
    }
    return $table;
  }

}
