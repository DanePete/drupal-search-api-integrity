<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity_test\Plugin\search_api\backend;

use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Attribute\SearchApiBackend;
use Drupal\search_api\Backend\BackendPluginBase;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Query\ConditionGroupInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api\SearchApiException;
use Drupal\search_api\Utility\FieldsHelperInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A backend that keeps item IDs in key-value storage.
 *
 * Stands in for a third-party backend (Elastic, Typesense, …) that this
 * module has no inspector for, so the generic inspector is exercised against
 * real Search API queries. Set state "search_api_integrity_test.unavailable"
 * to make it fail like a server that is down, or list index IDs in
 * "search_api_integrity_test.refuse_deletes" to make deletes from them fail.
 */
#[SearchApiBackend(
  id: 'search_api_integrity_test_memory',
  label: new TranslatableMarkup('Memory (test)'),
  description: new TranslatableMarkup('Keeps item IDs in key-value storage.'),
)]
class MemoryBackend extends BackendPluginBase {

  /**
   * The state service.
   */
  protected StateInterface $state;

  /**
   * The key-value factory.
   */
  protected KeyValueFactoryInterface $keyValueFactory;

  /**
   * The Search API fields helper.
   */
  protected FieldsHelperInterface $searchApiFieldsHelper;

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
    $backend = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $backend->state = $container->get('state');
    $backend->keyValueFactory = $container->get('keyvalue');
    $backend->searchApiFieldsHelper = $container->get('search_api.fields_helper');
    return $backend;
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param array<string, mixed> $items
   *   The items.
   *
   * @return list<string>
   *   The indexed item IDs.
   */
  public function indexItems(IndexInterface $index, array $items): array {
    $this->failIfDown();
    $ids = $this->store()->get((string) $index->id(), []);
    foreach (array_keys($items) as $id) {
      $ids[(string) $id] = TRUE;
    }
    $this->store()->set((string) $index->id(), $ids);
    return array_map('strval', array_keys($items));
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param array<string> $item_ids
   *   The item IDs.
   */
  public function deleteItems(IndexInterface $index, array $item_ids): void {
    $this->failIfDown();
    // Like a credential that may search an index but not delete from it.
    if (in_array((string) $index->id(), (array) $this->state->get('search_api_integrity_test.refuse_deletes', []), TRUE)) {
      throw new SearchApiException('Deleting from this index is not allowed.');
    }
    $ids = $this->store()->get((string) $index->id(), []);
    foreach ($item_ids as $id) {
      unset($ids[(string) $id]);
    }
    $this->store()->set((string) $index->id(), $ids);
  }

  /**
   * {@inheritdoc}
   */
  public function deleteAllIndexItems(IndexInterface $index, $datasource_id = NULL): void {
    $this->failIfDown();
    $this->store()->delete((string) $index->id());
  }

  /**
   * {@inheritdoc}
   */
  public function search(QueryInterface $query): void {
    $this->failIfDown();
    $ids = array_map('strval', array_keys($this->store()->get((string) $query->getIndex()->id(), [])));
    $wanted = $this->idCondition($query->getConditionGroup());
    if ($wanted !== NULL) {
      $ids = array_values(array_intersect($ids, $wanted));
    }
    sort($ids);
    $results = $query->getResults();
    $results->setResultCount(count($ids));
    $offset = (int) $query->getOption('offset', 0);
    $limit = $query->getOption('limit');
    $page = array_slice($ids, $offset, $limit === NULL ? NULL : (int) $limit);
    foreach ($page as $id) {
      $results->addResultItem($this->searchApiFieldsHelper->createItem($query->getIndex(), $id));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return !$this->state->get('search_api_integrity_test.unavailable', FALSE);
  }

  /**
   * Returns the IDs a "search_api_id IN (...)" condition asks for.
   *
   * @return list<string>|null
   *   The IDs, or NULL without such a condition.
   */
  protected function idCondition(ConditionGroupInterface $group): ?array {
    foreach ($group->getConditions() as $condition) {
      if ($condition instanceof ConditionGroupInterface) {
        $nested = $this->idCondition($condition);
        if ($nested !== NULL) {
          return $nested;
        }
      }
      elseif ($condition->getField() === 'search_api_id') {
        return array_values(array_map('strval', (array) $condition->getValue()));
      }
    }
    return NULL;
  }

  /**
   * Throws like a backend whose server is down.
   */
  protected function failIfDown(): void {
    if (!$this->isAvailable()) {
      throw new SearchApiException('Connection refused by http://admin:secret@memory.example.test:9200');
    }
  }

  /**
   * Returns the key-value store.
   */
  protected function store(): KeyValueStoreInterface {
    return $this->keyValueFactory->get('search_api_integrity_test.memory');
  }

}
