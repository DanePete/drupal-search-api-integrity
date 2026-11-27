<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Report;

use Drupal\Core\Database\Connection;
use Drupal\search_api\IndexInterface;

/**
 * Identifies the environment and backend a stored report was made in.
 *
 * Stored reports live in the database, so a database clone carries them to
 * another environment, exactly like the tracker this module distrusts. The
 * fingerprint is built only from things that do not travel with the
 * database: the connection settings from settings.php and the effective
 * (override-applied) server configuration. A report whose fingerprint does
 * not match is treated as never having been made here. Only a hash is kept,
 * so no credentials are stored.
 */
class EnvironmentFingerprint {

  /**
   * Constructs an EnvironmentFingerprint.
   */
  public function __construct(
    protected Connection $database,
  ) {}

  /**
   * Returns the fingerprint for checks of an index in this environment.
   */
  public function forIndex(IndexInterface $index): string {
    return hash('sha256', serialize($this->parts($index)));
  }

  /**
   * Returns what the fingerprint is made of, for diagnosis.
   *
   * @return array<string, mixed>
   *   The parts, which may include credentials of the backend
   *   configuration: never print or log this.
   */
  public function parts(IndexInterface $index): array {
    $options = $this->database->getConnectionOptions();
    $parts = [
      // driver() rather than the "driver" option, which settings.php may give
      // as "mysql" or as the driver's namespace for the same connection.
      'driver' => $this->database->driver(),
      'host' => strtolower((string) ($options['host'] ?? '')),
      'port' => (string) ($options['port'] ?? ''),
      'database' => (string) ($options['database'] ?? ''),
      'prefix' => (string) ($options['prefix'] ?? ''),
      'index' => (string) $index->id(),
      'server' => (string) $index->getServerId(),
    ];
    $server = $index->getServerInstanceIfAvailable();
    if ($server) {
      $config = $server->getBackendConfig();
      ksort($config);
      $parts['backend'] = $server->getBackendId();
      $parts['backend_config'] = $config;
    }
    return $parts;
  }

}
