<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Plugin\search_api_integrity\inspector;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Backend\BackendInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api_integrity\Attribute\IntegrityInspector;
use Drupal\search_api_integrity\Inspector\BackendFacts;
use Drupal\search_api_integrity\Inspector\InspectorInterface;
use Drupal\search_api_integrity\Inspector\ScanPage;
use Drupal\search_api_integrity\Report\Finding;
use Drupal\search_api_integrity\Report\Severity;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Inspects any backend through the Search API query API.
 *
 * This is the fallback for backends without their own inspector (Elastic,
 * OpenSearch, Typesense and so on). It counts what the index's searches see
 * with the same unprocessed, tagged query Search API uses for the "Server
 * index status" line, and samples item IDs from search results. It cannot
 * see documents that searches do not return, such as other sites' documents.
 */
#[IntegrityInspector(
  id: 'generic',
  label: new TranslatableMarkup('Generic (Search API queries)'),
  description: new TranslatableMarkup('Counts and samples documents through ordinary Search API queries. Works with any backend.'),
  weight: -100,
)]
class GenericInspector extends PluginBase implements InspectorInterface, ContainerFactoryPluginInterface {

  /**
   * How many IDs to look up per query, kept under common clause limits.
   */
  protected const LOOKUP_CHUNK = 100;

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
    return new static($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public function applies(BackendInterface $backend): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function inspect(IndexInterface $index): BackendFacts {
    $server = $index->getServerInstance();
    $endpoint = $server ? (string) $server->label() : NULL;
    try {
      $count = (int) $this->createQuery($index)->range(0, 0)->execute()->getResultCount();
    }
    catch (\Throwable $e) {
      return BackendFacts::unavailable(static::safeMessage($e), $endpoint);
    }
    return new BackendFacts(
      available: TRUE,
      visible: $count,
      current: $count,
      endpoint: $endpoint,
      findings: [
        new Finding(
          'limited_check',
          Severity::Info,
          new TranslatableMarkup('This backend has no inspector of its own, so counts and samples come from ordinary search queries: site hashes, schema problems and write times were not checked, documents that searches cannot see are invisible here, and engines that cap result counts or paging depth (Elasticsearch and OpenSearch stop at 10,000 results by default) can make large indexes read short.'),
        ),
      ],
    );
  }

  /**
   * {@inheritdoc}
   */
  public function sampleItemIds(IndexInterface $index, int $limit): array {
    if ($limit < 1) {
      return [];
    }
    $query = $this->createQuery($index);
    $server = $index->getServerInstance();
    if ($server && $server->supportsFeature('search_api_random_sort')) {
      $query->sort('search_api_random');
      $query->setOption('search_api_random_sort', ['seed' => random_int(1, PHP_INT_MAX)]);
      $query->range(0, $limit);
    }
    else {
      // Without random sorting, read one contiguous block at a random offset.
      $count = (int) $this->createQuery($index)->range(0, 0)->execute()->getResultCount();
      $offset = $count > $limit ? random_int(0, $count - $limit) : 0;
      $query->sort('search_api_id');
      $query->range($offset, $limit);
    }
    return array_map('strval', array_keys($query->execute()->getResultItems()));
  }

  /**
   * {@inheritdoc}
   */
  public function filterPresent(IndexInterface $index, array $item_ids): array {
    $present = [];
    foreach (array_chunk(array_values($item_ids), static::LOOKUP_CHUNK) as $chunk) {
      $query = $this->createQuery($index);
      $query->addCondition('search_api_id', $chunk, 'IN');
      $query->range(0, count($chunk));
      foreach (array_keys($query->execute()->getResultItems()) as $id) {
        $present[] = (string) $id;
      }
    }
    return array_values(array_intersect($item_ids, $present));
  }

  /**
   * {@inheritdoc}
   */
  public function scanItemIds(IndexInterface $index, ?string $cursor, int $limit): ScanPage {
    $offset = max(0, (int) $cursor);
    $query = $this->createQuery($index);
    $query->sort('search_api_id');
    $query->range($offset, $limit);
    $ids = array_map('strval', array_keys($query->execute()->getResultItems()));
    $next = count($ids) < $limit ? NULL : (string) ($offset + count($ids));
    return new ScanPage($ids, $next);
  }

  /**
   * {@inheritdoc}
   */
  public function continueAfterDelete(ScanPage $page, ?string $cursor, int $deleted): ?string {
    if ($page->nextCursor === NULL) {
      return NULL;
    }
    // Deleted documents no longer occupy offsets, so step back over them.
    return (string) max(0, (int) $page->nextCursor - $deleted);
  }

  /**
   * {@inheritdoc}
   *
   * Asks the backend directly. Search API's Server::deleteItems() returns as
   * if it had deleted when it only queued a task: after a backend error, and
   * whenever an older task for the server keeps failing. A repair would then
   * report documents as deleted that are still found, and an offset scan
   * would read them again.
   *
   * @throws \Drupal\search_api\SearchApiException
   *   When the backend does not delete.
   */
  public function deleteItemIds(IndexInterface $index, array $item_ids): void {
    if ($item_ids && ($server = $index->getServerInstance())) {
      $server->getBackend()->deleteItems($index, array_values($item_ids));
      // As Server::deleteItems() does after deleting.
      Cache::invalidateTags(['search_api_list:' . $index->id()]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function indexedTimes(IndexInterface $index, array $item_ids): ?array {
    // Search API has no generic notion of when a document was written.
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function supportsSiteHashes(): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function deleteSiteHash(IndexInterface $index, string $hash): int {
    throw new \LogicException(sprintf('The "%s" inspector does not support site hashes.', $this->getPluginId()));
  }

  /**
   * Creates a query that sees what the backend holds, unfiltered.
   *
   * The "server_index_status" tag is the one Search API itself uses for the
   * filter-less count on an index's page; backends and listeners are asked
   * not to alter such queries, and Solr skips its language limiting for it.
   */
  protected function createQuery(IndexInterface $index): QueryInterface {
    $query = $index->query();
    $query->setProcessingLevel(QueryInterface::PROCESSING_NONE);
    $query->addTag('server_index_status');
    $query->addTag('search_api_integrity');
    $query->setOption('search_api_bypass_access', TRUE);
    $query->setOption('search_api_retrieved_field_values', ['search_api_id' => 'search_api_id']);
    return $query;
  }

  /**
   * Returns an exception message that is safe to show and store.
   *
   * Connection errors can embed URLs; strip any user:password@ part so
   * credentials never reach the screen, logs or JSON output.
   */
  public static function safeMessage(\Throwable $e): string {
    $message = $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
    $message = (string) preg_replace('#(\w+://)[^/@\s]+@#', '$1', $message);
    return mb_strimwidth(trim($message), 0, 500, '…');
  }

}
