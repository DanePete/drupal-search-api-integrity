<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Traits;

use Drupal\search_api\Entity\Server;
use Drupal\search_api\ServerInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Gives each Solr-backed test its own SolrCloud collection.
 *
 * Tests run concurrently against one Solr node, so every test creates a
 * uniquely named collection (and configset) and deletes exactly that one
 * afterwards: in tearDown(), from a shutdown function if the process dies,
 * and, failing both, from a registry of this trait's own collections that
 * the next run reaps once their creating process is gone. Nothing else on
 * the node is ever touched.
 *
 * Solr is found through SEARCH_API_INTEGRITY_SOLR_URL (for example
 * "http://user:password@solr:8983"); without it, "http://solr:8983" is tried
 * anonymously and with the ddev-solr add-on's default credentials. Tests are
 * skipped with a message when no SolrCloud node answers. Set the variable to
 * "none" to skip them deliberately.
 */
trait SolrCollectionTrait {

  /**
   * The detected endpoint, or the reason there is none.
   *
   * @var array{scheme: string, host: string, port: int, user: string, pass: string, major: int}|string|null
   */
  protected static array|string|null $solrEndpoint = NULL;

  /**
   * Whether servers use a SolrCloud connector or a standard (core) one.
   *
   * A standard connector pointed at a collection exercises the code path of
   * standalone Solr cores (no collection API, no checkpoints).
   */
  protected bool $solrCloudConnector = TRUE;

  /**
   * Collections this test created, keyed by name.
   *
   * @var array<string, true>
   */
  protected array $solrCollections = [];

  /**
   * Skips the test unless a SolrCloud node is reachable.
   */
  protected function requireSolrCloud(): void {
    $endpoint = static::solrEndpoint();
    if (is_string($endpoint)) {
      $this->markTestSkipped($endpoint);
    }
    static::reapLeakedCollections();
  }

  /**
   * Finds a SolrCloud node, once per process.
   *
   * @return array{scheme: string, host: string, port: int, user: string, pass: string, major: int}|string
   *   The endpoint, or why there is none.
   */
  protected static function solrEndpoint(): array|string {
    if (static::$solrEndpoint !== NULL) {
      return static::$solrEndpoint;
    }
    $configured = getenv('SEARCH_API_INTEGRITY_SOLR_URL');
    if ($configured === 'none') {
      return static::$solrEndpoint = 'Solr-backed tests are disabled (SEARCH_API_INTEGRITY_SOLR_URL=none).';
    }
    $candidates = $configured ? [$configured] : ['http://solr:8983', 'http://solr:SolrRocks@solr:8983'];
    $reasons = [];
    foreach ($candidates as $candidate) {
      $parts = parse_url($candidate);
      if (!is_array($parts) || empty($parts['host'])) {
        $reasons[] = 'unparseable URL';
        continue;
      }
      $endpoint = [
        'scheme' => $parts['scheme'] ?? 'http',
        'host' => $parts['host'],
        'port' => (int) ($parts['port'] ?? 8983),
        'user' => urldecode($parts['user'] ?? ''),
        'pass' => urldecode($parts['pass'] ?? ''),
        'major' => 0,
      ];
      try {
        $response = static::solrClient($endpoint)->get('/solr/admin/info/system', ['query' => ['wt' => 'json']]);
      }
      catch (GuzzleException $e) {
        $reasons[] = sprintf('%s://%s:%d: %s', $endpoint['scheme'], $endpoint['host'], $endpoint['port'], $e->getCode() === 401 ? 'needs credentials' : 'not reachable');
        continue;
      }
      $info = json_decode((string) $response->getBody(), TRUE);
      if (($info['mode'] ?? '') !== 'solrcloud') {
        return static::$solrEndpoint = 'The Solr node is not running in SolrCloud mode; these tests create a throwaway collection, which needs SolrCloud.';
      }
      $endpoint['major'] = (int) ($info['lucene']['solr-spec-version'] ?? 9);
      return static::$solrEndpoint = $endpoint;
    }
    return static::$solrEndpoint = 'No SolrCloud node is reachable (' . implode('; ', array_unique($reasons)) . '). Set SEARCH_API_INTEGRITY_SOLR_URL=http://user:password@host:8983 to run the Solr-backed tests.';
  }

  /**
   * Returns an HTTP client for the Solr node.
   *
   * @param array{scheme: string, host: string, port: int, user: string, pass: string, major: int} $endpoint
   *   The endpoint.
   * @param int $timeout
   *   Seconds to wait for a response.
   */
  protected static function solrClient(array $endpoint, int $timeout = 10): Client {
    $options = [
      'base_uri' => sprintf('%s://%s:%d', $endpoint['scheme'], $endpoint['host'], $endpoint['port']),
      'connect_timeout' => 2,
      'timeout' => $timeout,
      'http_errors' => TRUE,
    ];
    if ($endpoint['user'] !== '') {
      $options['auth'] = [$endpoint['user'], $endpoint['pass']];
    }
    return new Client($options);
  }

  /**
   * Returns the detected endpoint; only valid after requireSolrCloud().
   *
   * @return array{scheme: string, host: string, port: int, user: string, pass: string, major: int}
   *   The endpoint.
   */
  protected function endpoint(): array {
    $endpoint = static::solrEndpoint();
    if (is_string($endpoint)) {
      $this->fail($endpoint);
    }
    return $endpoint;
  }

  /**
   * Creates a collection from Search API Solr's own jump-start configset.
   *
   * @param callable(string): void|null $alter
   *   Optionally changes the unpacked configset directory before upload.
   *
   * @return string
   *   The collection (and configset) name.
   */
  protected function createSolrCollection(?callable $alter = NULL): string {
    $name = 'sai_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
    // Register first, so even a half-made collection is cleaned up.
    $this->solrCollections[$name] = TRUE;
    static::registerCollection($name);
    $collections = &$this->solrCollections;
    register_shutdown_function(static function () use (&$collections): void {
      foreach (array_keys($collections) as $leftover) {
        static::deleteSolrCollection($leftover);
      }
    });

    $this->uploadConfigset($name, $alter, FALSE);
    static::solrClient($this->endpoint(), 90)->get('/solr/admin/collections', [
      'query' => [
        'action' => 'CREATE',
        'name' => $name,
        'numShards' => 1,
        'replicationFactor' => 1,
        'collection.configName' => $name,
        'waitForFinalState' => 'true',
        'wt' => 'json',
      ],
    ]);
    return $name;
  }

  /**
   * Uploads (or replaces) a collection's configset.
   *
   * @param string $name
   *   The configset name.
   * @param callable(string): void|null $alter
   *   Optionally changes the unpacked configset directory before upload.
   * @param bool $overwrite
   *   Whether to replace an existing configset (then reload the collection).
   */
  protected function uploadConfigset(string $name, ?callable $alter = NULL, bool $overwrite = FALSE): void {
    $source = DRUPAL_ROOT . '/' . \Drupal::service('extension.list.module')->getPath('search_api_solr') . '/jump-start/solr' . $this->endpoint()['major'] . '/cloud-config-set';
    $this->assertDirectoryExists($source, 'Search API Solr ships a configset for this Solr version.');
    $work = sys_get_temp_dir() . '/' . $name . '-' . bin2hex(random_bytes(3));
    mkdir($work);
    foreach (scandir($source) ?: [] as $file) {
      if (is_file("$source/$file")) {
        copy("$source/$file", "$work/$file");
      }
    }
    if ($alter) {
      $alter($work);
    }
    $zip_file = $work . '.zip';
    $zip = new \ZipArchive();
    $zip->open($zip_file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    foreach (scandir($work) ?: [] as $file) {
      if (is_file("$work/$file")) {
        $zip->addFile("$work/$file", $file);
      }
    }
    $zip->close();
    try {
      static::solrClient($this->endpoint(), 60)->post('/solr/admin/configs', [
        'query' => [
          'action' => 'UPLOAD',
          'name' => $name,
          'overwrite' => $overwrite ? 'true' : 'false',
          'cleanup' => $overwrite ? 'true' : 'false',
          'wt' => 'json',
        ],
        'headers' => ['Content-Type' => 'application/octet-stream'],
        'body' => (string) file_get_contents($zip_file),
      ]);
    }
    finally {
      foreach (scandir($work) ?: [] as $file) {
        if (is_file("$work/$file")) {
          unlink("$work/$file");
        }
      }
      rmdir($work);
      unlink($zip_file);
    }
    if ($overwrite) {
      static::solrClient($this->endpoint(), 60)->get('/solr/admin/collections', [
        'query' => ['action' => 'RELOAD', 'name' => $name, 'wt' => 'json'],
      ]);
    }
  }

  /**
   * Deletes every collection this test created.
   */
  protected function deleteSolrCollections(): void {
    foreach (array_keys($this->solrCollections) as $name) {
      static::deleteSolrCollection($name);
      unset($this->solrCollections[$name]);
    }
  }

  /**
   * Deletes one collection and its configset.
   *
   * The name stays in the registry unless Solr confirmed both are gone, so
   * that a collection Solr could not delete (because it was down or failing)
   * is deleted by the next run's reaper instead of being forgotten.
   */
  protected static function deleteSolrCollection(string $name): void {
    $endpoint = static::solrEndpoint();
    if (is_string($endpoint) || !str_starts_with($name, 'sai_test_')) {
      return;
    }
    $client = static::solrClient($endpoint, 60);
    $gone = TRUE;
    foreach (['collections', 'configs'] as $api) {
      try {
        $client->get("/solr/admin/$api", ['query' => ['action' => 'DELETE', 'name' => $name, 'wt' => 'json']]);
      }
      catch (ClientException $e) {
        // Solr answers 400 for a name it does not have (never created, or
        // already deleted); anything else means it is still there.
        if (!in_array($e->getResponse()->getStatusCode(), [400, 404], TRUE)) {
          $gone = FALSE;
        }
      }
      catch (GuzzleException) {
        // Unreachable or failing: keep it registered for the reaper.
        $gone = FALSE;
      }
    }
    if ($gone) {
      static::unregisterCollection($name);
    }
  }

  /**
   * Creates a Search API Solr server on a collection.
   *
   * @param string $id
   *   The server ID.
   * @param string $collection
   *   The collection.
   * @param array<string, mixed> $backend_overrides
   *   Backend configuration to override, e.g. ['site_hash' => TRUE].
   * @param array<string, mixed> $connector_overrides
   *   Connector configuration to override, e.g. ['port' => 1].
   */
  protected function createSolrServer(string $id, string $collection, array $backend_overrides = [], array $connector_overrides = []): ServerInterface {
    $server = Server::create([
      'id' => $id,
      'name' => 'Acme Solr',
      'backend' => 'search_api_solr',
      'backend_config' => $backend_overrides + [
        'connector' => $this->connectorId(),
        'connector_config' => $this->connectorConfig($collection, $connector_overrides),
        'site_hash' => FALSE,
        'retrieve_data' => FALSE,
        'highlight_data' => FALSE,
        'server_prefix' => '',
        'domain' => 'generic',
        'environment' => 'default',
        'optimize' => FALSE,
        'fallback_multiple' => FALSE,
        'rows' => 10,
        'index_single_documents_fallback_count' => 10,
        'index_empty_text_fields' => FALSE,
        'index_items_with_warnings' => TRUE,
        'suppress_missing_languages' => TRUE,
      ],
    ]);
    $server->save();
    return $server;
  }

  /**
   * Returns the Search API Solr connector plugin to use.
   */
  protected function connectorId(): string {
    $auth = $this->endpoint()['user'] !== '';
    if ($this->solrCloudConnector) {
      return $auth ? 'solr_cloud_basic_auth' : 'solr_cloud';
    }
    return $auth ? 'basic_auth' : 'standard';
  }

  /**
   * Builds the connector configuration for a collection.
   *
   * @param string $collection
   *   The collection.
   * @param array<string, mixed> $overrides
   *   Values to override.
   *
   * @return array<string, mixed>
   *   The configuration.
   */
  protected function connectorConfig(string $collection, array $overrides = []): array {
    $endpoint = $this->endpoint();
    $config = $overrides + [
      'scheme' => $endpoint['scheme'],
      'host' => $endpoint['host'],
      'port' => $endpoint['port'],
      'path' => '/',
      'core' => $collection,
      'timeout' => 10,
      'index_timeout' => 15,
      'optimize_timeout' => 15,
      'finalize_timeout' => 30,
      'solr_version' => '',
      'http_method' => 'AUTO',
      'commit_within' => 0,
      'jmx' => FALSE,
      'jts' => FALSE,
      'solr_install_dir' => '',
      'skip_schema_check' => TRUE,
    ];
    if ($this->solrCloudConnector) {
      $config += [
        'checkpoints_collection' => '',
        'stats_cache' => 'org.apache.solr.search.stats.LRUStatsCache',
        'distrib' => TRUE,
        'context' => 'solr',
      ];
    }
    if ($endpoint['user'] !== '') {
      $config += ['username' => $endpoint['user'], 'password' => $endpoint['pass']];
    }
    return $config;
  }

  /**
   * Commits a collection, so writes are visible to searches.
   */
  protected function solrCommit(string $collection): void {
    static::solrClient($this->endpoint(), 30)->get("/solr/$collection/update", [
      'query' => ['commit' => 'true', 'wt' => 'json'],
    ]);
  }

  /**
   * Counts documents matching filter queries, straight from Solr.
   *
   * @param string $collection
   *   The collection.
   * @param list<string> $filters
   *   Filter queries.
   */
  protected function solrCount(string $collection, array $filters = []): int {
    $query = 'q=' . rawurlencode('*:*') . '&rows=0&wt=json';
    foreach ($filters as $filter) {
      $query .= '&fq=' . rawurlencode($filter);
    }
    $response = static::solrClient($this->endpoint())->get("/solr/$collection/select?$query");
    $data = json_decode((string) $response->getBody(), TRUE);
    return (int) ($data['response']['numFound'] ?? -1);
  }

  /**
   * Adds raw documents and commits.
   *
   * @param string $collection
   *   The collection.
   * @param list<array<string, mixed>> $documents
   *   Solr documents.
   */
  protected function solrAdd(string $collection, array $documents): void {
    static::solrClient($this->endpoint(), 30)->post("/solr/$collection/update", [
      'query' => ['commit' => 'true', 'wt' => 'json'],
      'json' => $documents,
    ]);
  }

  /**
   * Path of the registry of collections created by this trait.
   */
  protected static function registryFile(): string {
    return sys_get_temp_dir() . '/search_api_integrity_solr_test_collections.json';
  }

  /**
   * Records a created collection with the creating process.
   */
  protected static function registerCollection(string $name): void {
    static::updateRegistry(static function (array $entries) use ($name): array {
      $entries[$name] = ['pid' => (int) getmypid(), 'created' => time()];
      return $entries;
    });
  }

  /**
   * Forgets a deleted collection.
   */
  protected static function unregisterCollection(string $name): void {
    static::updateRegistry(static function (array $entries) use ($name): array {
      unset($entries[$name]);
      return $entries;
    });
  }

  /**
   * Deletes collections whose creating test process died before cleanup.
   */
  protected static function reapLeakedCollections(): void {
    $leaked = [];
    static::updateRegistry(static function (array $entries) use (&$leaked): array {
      foreach ($entries as $name => $entry) {
        $alive = function_exists('posix_kill') ? posix_kill((int) $entry['pid'], 0) : (time() - (int) $entry['created'] < 3600);
        if (!$alive && time() - (int) $entry['created'] > 60) {
          $leaked[] = (string) $name;
        }
      }
      return $entries;
    });
    foreach ($leaked as $name) {
      static::deleteSolrCollection($name);
    }
  }

  /**
   * Changes the registry under an exclusive lock.
   *
   * @param callable(array<string, array{pid: int, created: int}>): array<string, array{pid: int, created: int}> $change
   *   Receives and returns the entries.
   */
  protected static function updateRegistry(callable $change): void {
    $handle = fopen(static::registryFile(), 'c+');
    if (!$handle) {
      return;
    }
    try {
      flock($handle, LOCK_EX);
      $entries = json_decode((string) stream_get_contents($handle), TRUE);
      $entries = $change(is_array($entries) ? $entries : []);
      ftruncate($handle, 0);
      rewind($handle);
      fwrite($handle, (string) json_encode($entries));
      fflush($handle);
      flock($handle, LOCK_UN);
    }
    finally {
      fclose($handle);
    }
  }

}
