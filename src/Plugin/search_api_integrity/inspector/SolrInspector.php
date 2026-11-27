<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Plugin\search_api_integrity\inspector;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Backend\BackendInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Attribute\IntegrityInspector;
use Drupal\search_api_integrity\Inspector\BackendFacts;
use Drupal\search_api_integrity\Inspector\ScanPage;
use Drupal\search_api_integrity\Report\Finding;
use Drupal\search_api_integrity\Report\Severity;
use Drupal\search_api_integrity\Solr\LukeFieldComparator;
use Drupal\search_api_solr\SolrBackendInterface;
use Drupal\search_api_solr\SolrCloudConnectorInterface;
use Solarium\Core\Client\Endpoint;
use Solarium\QueryType\Luke\Query as LukeQuery;
use Solarium\QueryType\Select\Query\Query as SelectQuery;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Inspects Search API Solr backends with raw Solr queries.
 *
 * Search API Solr stamps every document with "index_id" and "hash" (the site
 * hash). Deletes ("Clear all indexed data") are scoped to the current hash,
 * but searches only filter on it when the server's "Retrieve results for
 * this site only" option is on, so documents left under an old hash after a
 * database clone keep appearing in results and survive every clear. This
 * inspector counts documents per hash with one JSON facet request, reads the
 * schema version, and compares Luke's schema and segment flags to find the
 * fields every write will be rejected for.
 *
 * The class only refers to Search API Solr types inside method bodies, so it
 * loads without that module; applies() is then simply FALSE.
 */
#[IntegrityInspector(
  id: 'solr',
  label: new TranslatableMarkup('Solr'),
  description: new TranslatableMarkup('Counts Search API Solr documents per site hash, deletes one stale hash at a time, and checks the schema version and index-option conflicts.'),
  weight: 10,
)]
class SolrInspector extends GenericInspector {

  /**
   * IDs per lookup query; kept below Solr's default maxBooleanClauses.
   */
  protected const LOOKUP_CHUNK = 250;

  /**
   * The state service, where Search API Solr records its last write.
   */
  protected StateInterface $state;

  /**
   * The time service.
   */
  protected TimeInterface $time;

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
    $instance->state = $container->get('state');
    $instance->time = $container->get('datetime.time');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function applies(BackendInterface $backend): bool {
    return $backend instanceof SolrBackendInterface;
  }

  /**
   * {@inheritdoc}
   */
  public function inspect(IndexInterface $index): BackendFacts {
    try {
      $backend = $this->backend($index);
      $connector = $backend->getSolrConnector();
      $endpoint = $backend->getCollectionEndpoint($index);
      $endpoint_name = $this->describe($endpoint);
    }
    catch (\Throwable $e) {
      return BackendFacts::unavailable(static::safeMessage($e));
    }

    $index_id = (string) $backend->getTargetedIndexId($index);
    $current_hash = (string) $backend->getTargetedSiteHash($index);
    $filters_by_hash = !empty($backend->getConfiguration()['site_hash']);

    // One request: the whole collection, faceted by hash, then by index ID,
    // with the newest write timestamp of each bucket. Raw JSON facets are
    // parsed from the response array to stay independent of Solarium's
    // facet result classes.
    try {
      $query = $connector->getSelectQuery();
      assert($query instanceof SelectQuery);
      $query->setQuery('*:*');
      $query->setRows(0);
      $query->setOmitHeader(FALSE);
      $query->addParam('json.facet', json_encode([
        'hashes' => [
          'type' => 'terms',
          'field' => 'hash',
          'limit' => -1,
          'facet' => [
            'indexes' => [
              'type' => 'terms',
              'field' => 'index_id',
              'limit' => -1,
              'facet' => ['last' => 'max(timestamp)'],
            ],
          ],
        ],
      ], JSON_THROW_ON_ERROR));
      $data = $this->select($backend, $endpoint, $query);
    }
    catch (\Throwable $e) {
      return BackendFacts::unavailable(static::safeMessage($e), $endpoint_name);
    }

    $collection_total = (int) ($data['response']['numFound'] ?? 0);
    $site_hashes = [];
    $other_indexes = [];
    $bucketed = 0;
    foreach ($data['facets']['hashes']['buckets'] ?? [] as $hash_bucket) {
      $hash = (string) ($hash_bucket['val'] ?? '');
      foreach ($hash_bucket['indexes']['buckets'] ?? [] as $index_bucket) {
        $count = (int) ($index_bucket['count'] ?? 0);
        $bucketed += $count;
        $bucket_index = (string) ($index_bucket['val'] ?? '');
        if ($bucket_index === $index_id) {
          $site_hashes[$hash] = [
            'count' => $count,
            'last_written' => static::parseSolrDate($index_bucket['last'] ?? NULL),
          ];
        }
        else {
          $other_indexes[] = ['hash' => $hash, 'index' => $bucket_index, 'count' => $count];
        }
      }
    }
    $current = $site_hashes[$current_hash]['count'] ?? 0;
    $visible = $filters_by_hash ? $current : array_sum(array_column($site_hashes, 'count'));

    $findings = [];
    $extra = [
      'index_id' => $index_id,
      'documents_without_index' => max(0, $collection_total - $bucketed),
    ];
    try {
      $findings = array_merge($findings, $this->checkSchemaVersion($backend));
    }
    catch (\Throwable $e) {
      // A check that could not run must never read as a check that passed:
      // hosted Solr services often block these endpoints for a limited
      // credential, and silence here would show the index as healthy.
      $extra['schema_version_error'] = static::safeMessage($e);
      $findings[] = new Finding(
        'schema_unchecked',
        Severity::Warning,
        new TranslatableMarkup("Solr's schema version could not be read, so the configset was not checked against what Search API Solr needs: @error", ['@error' => static::safeMessage($e)]),
        ['error' => static::safeMessage($e)],
      );
    }
    try {
      [$luke_findings, $luke_extra] = $this->checkIndexOptions($backend, $endpoint);
      $findings = array_merge($findings, $luke_findings);
      $extra += $luke_extra;
    }
    catch (\Throwable $e) {
      $extra['luke_error'] = static::safeMessage($e);
      $findings[] = new Finding(
        'luke_unchecked',
        Severity::Warning,
        new TranslatableMarkup('Solr did not answer the request that lists the fields of the index (the Luke handler), so index-option conflicts were not checked: @error. A credential that may not read /admin/luke causes this.', ['@error' => static::safeMessage($e)]),
        ['error' => static::safeMessage($e)],
      );
    }

    $last_write = $this->state->get('search_api_solr.' . $index->id() . '.last_update');

    return new BackendFacts(
      available: TRUE,
      visible: $visible,
      current: $current,
      siteHash: $current_hash,
      filtersBySiteHash: $filters_by_hash,
      siteHashes: $site_hashes,
      collectionTotal: $collection_total,
      otherIndexes: $other_indexes,
      endpoint: $endpoint_name,
      lastWrite: is_numeric($last_write) ? (int) $last_write : NULL,
      findings: $findings,
      extra: $extra,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function sampleItemIds(IndexInterface $index, int $limit): array {
    if ($limit < 1) {
      return [];
    }
    $backend = $this->backend($index);
    $id_field = $this->idField($backend, $index);
    $query = $this->selectForSite($backend, $index);
    $query->setFields([$id_field]);
    $query->setRows($limit);
    // The Drupal schema defines random_* as a RandomSortField; each seed in
    // the field name gives a different, stable order.
    $query->addSort('random_' . random_int(1, PHP_INT_MAX), SelectQuery::SORT_ASC);
    $data = $this->select($backend, $backend->getCollectionEndpoint($index), $query);
    return $this->idsFromDocs($data['response']['docs'] ?? [], $id_field);
  }

  /**
   * {@inheritdoc}
   */
  public function filterPresent(IndexInterface $index, array $item_ids): array {
    if (!$item_ids) {
      return [];
    }
    $backend = $this->backend($index);
    $id_field = $this->idField($backend, $index);
    $connector = $backend->getSolrConnector();
    $helper = $connector->getQueryHelper();
    $endpoint = $backend->getCollectionEndpoint($index);
    $present = [];
    foreach (array_chunk(array_values($item_ids), static::LOOKUP_CHUNK) as $chunk) {
      $query = $this->selectForSite($backend, $index);
      $query->setQuery($id_field . ':(' . implode(' OR ', array_map([$helper, 'escapePhrase'], $chunk)) . ')');
      $query->setFields([$id_field]);
      $query->setRows(count($chunk));
      $data = $this->select($backend, $endpoint, $query);
      $present = array_merge($present, $this->idsFromDocs($data['response']['docs'] ?? [], $id_field));
    }
    return array_values(array_intersect($item_ids, $present));
  }

  /**
   * {@inheritdoc}
   */
  public function scanItemIds(IndexInterface $index, ?string $cursor, int $limit): ScanPage {
    $backend = $this->backend($index);
    $id_field = $this->idField($backend, $index);
    $query = $this->selectForSite($backend, $index);
    $query->setFields([$id_field]);
    $query->setRows($limit);
    // Cursor paging needs a sort on the unique key and stays correct while
    // documents behind the cursor are deleted.
    $query->addSort('id', SelectQuery::SORT_ASC);
    $cursor = $cursor ?: '*';
    $query->addParam('cursorMark', $cursor);
    $data = $this->select($backend, $backend->getCollectionEndpoint($index), $query);
    $ids = $this->idsFromDocs($data['response']['docs'] ?? [], $id_field);
    $next = isset($data['nextCursorMark']) ? (string) $data['nextCursorMark'] : NULL;
    if (!$ids || $next === NULL || $next === $cursor) {
      $next = NULL;
    }
    return new ScanPage($ids, $next);
  }

  /**
   * {@inheritdoc}
   */
  public function continueAfterDelete(ScanPage $page, ?string $cursor, int $deleted): ?string {
    return $page->nextCursor;
  }

  /**
   * {@inheritdoc}
   *
   * Deletes directly instead of through the server: Search API Solr's own
   * deleteItems() silently does nothing for an hour after an "index-parallel"
   * run marked the index as empty, which would make orphans undeletable.
   */
  public function deleteItemIds(IndexInterface $index, array $item_ids): void {
    if (!$item_ids) {
      return;
    }
    $backend = $this->backend($index);
    $connector = $backend->getSolrConnector();
    $endpoint = $backend->getCollectionEndpoint($index);
    $helper = $connector->getQueryHelper();
    $id_field = $this->idField($backend, $index);
    foreach (array_chunk(array_values($item_ids), static::LOOKUP_CHUNK) as $chunk) {
      // Resolve Solr's unique keys first, so nested child documents (which
      // share the parent's _root_) go with their parent, as in Search API
      // Solr's own deleteItems().
      $query = $this->selectForSite($backend, $index);
      $query->setQuery($id_field . ':(' . implode(' OR ', array_map([$helper, 'escapePhrase'], $chunk)) . ')');
      $query->setFields(['id']);
      $query->setRows(count($chunk) * 2);
      $data = $this->select($backend, $endpoint, $query);
      $solr_ids = $this->idsFromDocs($data['response']['docs'] ?? [], 'id');
      if (!$solr_ids) {
        continue;
      }
      $update = $connector->getUpdateQuery();
      foreach (array_chunk($solr_ids, 30) as $ids) {
        $update->addDeleteQuery('_root_:(' . implode(' OR ', array_map([$helper, 'escapePhrase'], $ids)) . ')');
        $update->addDeleteByIds($ids);
      }
      $update->addCommit(NULL, TRUE);
      $connector->update($update, $endpoint);
    }
    $this->state->set('search_api_solr.' . $index->id() . '.last_update', $this->time->getCurrentTime());
  }

  /**
   * {@inheritdoc}
   *
   * Search API Solr stamps each document with "timestamp", the time of the
   * request that indexed it.
   */
  public function indexedTimes(IndexInterface $index, array $item_ids): ?array {
    if (!$item_ids) {
      return [];
    }
    $backend = $this->backend($index);
    $id_field = $this->idField($backend, $index);
    $helper = $backend->getSolrConnector()->getQueryHelper();
    $endpoint = $backend->getCollectionEndpoint($index);
    $times = [];
    foreach (array_chunk(array_values($item_ids), static::LOOKUP_CHUNK) as $chunk) {
      $query = $this->selectForSite($backend, $index);
      $query->setQuery($id_field . ':(' . implode(' OR ', array_map([$helper, 'escapePhrase'], $chunk)) . ')');
      $query->setFields([$id_field, 'timestamp']);
      $query->setRows(count($chunk));
      $data = $this->select($backend, $endpoint, $query);
      foreach ($data['response']['docs'] ?? [] as $doc) {
        $id = $this->idsFromDocs([$doc], $id_field)[0] ?? NULL;
        $time = static::parseSolrDate(is_array($doc) ? ($doc['timestamp'] ?? NULL) : NULL);
        if ($id !== NULL && $time !== NULL) {
          $times[$id] = $time;
        }
      }
    }
    return $times;
  }

  /**
   * {@inheritdoc}
   */
  public function supportsSiteHashes(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function deleteSiteHash(IndexInterface $index, string $hash): int {
    $backend = $this->backend($index);
    if ($hash === '' || $hash === (string) $backend->getTargetedSiteHash($index)) {
      throw new \InvalidArgumentException('Refusing to delete the current site hash or an empty hash.');
    }
    $connector = $backend->getSolrConnector();
    $endpoint = $backend->getCollectionEndpoint($index);
    $helper = $connector->getQueryHelper();
    $index_id = (string) $backend->getTargetedIndexId($index);
    // Both terms are required ("+"), so this can only ever match this one
    // index's documents under this one hash.
    $filter = '+index_id:' . $helper->escapeTerm($index_id) . ' +hash:' . $helper->escapeTerm($hash);

    $before = $this->countMatching($backend, $endpoint, $filter);
    if ($before === 0) {
      return 0;
    }
    $update = $connector->getUpdateQuery();
    $update->addDeleteQuery($filter);
    $update->addCommit(NULL, TRUE);
    $connector->update($update, $endpoint);

    // Streaming expression checkpoints are kept per index and hash too.
    if ($connector instanceof SolrCloudConnectorInterface) {
      try {
        $connector->deleteCheckpoints($index_id, $hash);
      }
      catch (\Throwable) {
        // A missing checkpoints collection is the normal case.
      }
    }
    return $before - $this->countMatching($backend, $endpoint, $filter);
  }

  /**
   * Reports schemas older than Search API Solr supports, or not Drupal's.
   *
   * Mirrors the check on the server's own page, so the same verdict reaches
   * Drush and the status report.
   *
   * @return list<\Drupal\search_api_integrity\Report\Finding>
   *   Zero or one finding.
   */
  protected function checkSchemaVersion(SolrBackendInterface $backend): array {
    if ($backend->isNonDrupalOrOutdatedConfigSetAllowed()) {
      return [];
    }
    // Reset: Search API Solr caches this in state, which a cloned database
    // brings along from the source environment's core.
    $version = $this->schemaVersion($backend);
    if (preg_match('/^drupal-(.*?)-solr/', $version, $matches)) {
      if (version_compare($matches[1], SolrBackendInterface::SEARCH_API_SOLR_MIN_SCHEMA_VERSION, '<')) {
        return [
          new Finding(
            'schema_outdated',
            Severity::Error,
            new TranslatableMarkup('The Solr configset (@version) is older than this version of Search API Solr supports (@min). Generate a new configset from the server page and deploy it.', [
              '@version' => $version,
              '@min' => SolrBackendInterface::SEARCH_API_SOLR_MIN_SCHEMA_VERSION,
            ]),
            ['schema_version' => $version],
          ),
        ];
      }
      return [];
    }
    return [
      new Finding(
        'schema_incompatible',
        Severity::Error,
        new TranslatableMarkup('The Solr core does not run a Drupal configset (schema "@version"). Generate a configset from the server page and deploy it.', ['@version' => $version]),
        ['schema_version' => $version],
      ),
    ];
  }

  /**
   * Finds fields whose segments contradict the schema, via Luke.
   *
   * @return array{0: list<\Drupal\search_api_integrity\Report\Finding>, 1: array<string, mixed>}
   *   The findings and index-level facts (document and segment counts).
   */
  protected function checkIndexOptions(SolrBackendInterface $backend, Endpoint $endpoint): array {
    $data = $this->lukeData($backend, $endpoint);
    $extra = [];
    foreach (['numDocs', 'maxDoc', 'deletedDocs', 'segmentCount'] as $key) {
      if (isset($data['index'][$key]) && is_numeric($data['index'][$key])) {
        $extra['luke_' . strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $key))] = (int) $data['index'][$key];
      }
    }
    $conflicts = LukeFieldComparator::conflicts(is_array($data['fields'] ?? NULL) ? $data['fields'] : []);
    if (!$conflicts) {
      return [[], $extra];
    }
    $names = array_column($conflicts, 'field');
    return [
      [
        new Finding(
          'index_options_conflict',
          Severity::Error,
          new PluralTranslatableMarkup(count($names),
            'Solr will reject every new document for 1 field (@fields), on every index of this core, not only this one: the schema now indexes it differently from the documents already stored ("cannot change field … to inconsistent index options"). Clearing the index alone does not fix this. See "Index options conflict" in this module\'s README for the repair sequence.',
            'Solr will reject every new document for @count fields (@fields), on every index of this core, not only this one: the schema now indexes them differently from the documents already stored ("cannot change field … to inconsistent index options"). Clearing the index alone does not fix this. See "Index options conflict" in this module\'s README for the repair sequence.',
            ['@fields' => implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ', …' : '')],
          ),
          ['fields' => $conflicts],
        ),
      ],
      $extra,
    ];
  }

  /**
   * Reads the schema version string from the core.
   *
   * A separate method so a test can make the request fail the way a blocked
   * endpoint does.
   *
   * @throws \Throwable
   *   When the request fails.
   */
  protected function schemaVersion(SolrBackendInterface $backend): string {
    return (string) $backend->getSolrConnector()->getSchemaVersionString(TRUE);
  }

  /**
   * Asks Luke for the fields and segments of the core.
   *
   * @return array<string, mixed>
   *   Luke's decoded response.
   *
   * @throws \Throwable
   *   When the request fails.
   */
  protected function lukeData(SolrBackendInterface $backend, Endpoint $endpoint): array {
    $luke = new LukeQuery();
    $luke->setNumTerms(0);
    $data = $backend->getSolrConnector()->execute($luke, $endpoint)->getData();
    return is_array($data) ? $data : [];
  }

  /**
   * Returns the index's Solr backend.
   *
   * @throws \LogicException
   *   When the index is not on a Solr backend.
   */
  protected function backend(IndexInterface $index): SolrBackendInterface {
    $backend = $index->getServerInstance()?->getBackend();
    if (!$backend instanceof SolrBackendInterface) {
      throw new \LogicException('The index is not on a Search API Solr backend.');
    }
    return $backend;
  }

  /**
   * The Solr field holding the Search API item ID.
   */
  protected function idField(SolrBackendInterface $backend, IndexInterface $index): string {
    return (string) ($backend->getSolrFieldNames($index)['search_api_id'] ?? 'ss_search_api_id');
  }

  /**
   * Creates a select query limited to this index and the current site hash.
   */
  protected function selectForSite(SolrBackendInterface $backend, IndexInterface $index): SelectQuery {
    $connector = $backend->getSolrConnector();
    $helper = $connector->getQueryHelper();
    $query = $connector->getSelectQuery();
    assert($query instanceof SelectQuery);
    $query->setQuery('*:*');
    $query->createFilterQuery('search_api_integrity_site')->setQuery(
      '+index_id:' . $helper->escapeTerm((string) $backend->getTargetedIndexId($index))
      . ' +hash:' . $helper->escapeTerm((string) $backend->getTargetedSiteHash($index))
    );
    return $query;
  }

  /**
   * Runs a select query and returns the decoded response.
   *
   * Goes through the connector's search(), which honors the server's HTTP
   * method setting and switches long lookups to POST ("AUTO"); plain
   * execute() would send a few hundred IDs as one over-long GET URL (HTTP
   * 414).
   *
   * @return array<string, mixed>
   *   The decoded JSON response.
   */
  protected function select(SolrBackendInterface $backend, Endpoint $endpoint, SelectQuery $query): array {
    $response = $backend->getSolrConnector()->search($query, $endpoint);
    $data = json_decode((string) $response->getBody(), TRUE);
    if (!is_array($data)) {
      throw new \UnexpectedValueException('Solr returned a response that is not JSON.');
    }
    return $data;
  }

  /**
   * Counts documents matching a filter.
   */
  protected function countMatching(SolrBackendInterface $backend, Endpoint $endpoint, string $filter): int {
    $connector = $backend->getSolrConnector();
    $query = $connector->getSelectQuery();
    assert($query instanceof SelectQuery);
    $query->setQuery('*:*');
    $query->setRows(0);
    $query->createFilterQuery('search_api_integrity_count')->setQuery($filter);
    $data = $this->select($backend, $endpoint, $query);
    return (int) ($data['response']['numFound'] ?? 0);
  }

  /**
   * Extracts single-valued string field values from response documents.
   *
   * @param array<mixed> $docs
   *   The "docs" element of a select response.
   * @param string $field
   *   The field to read.
   *
   * @return list<string>
   *   The values, in response order.
   */
  protected function idsFromDocs(array $docs, string $field): array {
    $ids = [];
    foreach ($docs as $doc) {
      $value = is_array($doc) ? ($doc[$field] ?? NULL) : NULL;
      if (is_array($value)) {
        $value = reset($value);
      }
      if (is_scalar($value) && (string) $value !== '') {
        $ids[] = (string) $value;
      }
    }
    return $ids;
  }

  /**
   * Describes an endpoint by URL, without credentials.
   */
  protected function describe(Endpoint $endpoint): string {
    try {
      return $endpoint->getBaseUri();
    }
    catch (\Throwable) {
      return $endpoint->getServerUri();
    }
  }

  /**
   * Converts a Solr date (ISO string or epoch milliseconds) to Unix time.
   */
  public static function parseSolrDate(mixed $value): ?int {
    if (is_int($value) || is_float($value)) {
      // JSON facet aggregations on date fields may return epoch milliseconds.
      return (int) floor($value / ($value > 100000000000 ? 1000 : 1));
    }
    if (is_string($value) && $value !== '') {
      $time = strtotime($value);
      return $time === FALSE ? NULL : $time;
    }
    return NULL;
  }

}
