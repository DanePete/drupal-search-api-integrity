<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Report;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\search_api\IndexInterface;

/**
 * Keeps the latest report per index, for the status report and overview.
 *
 * Reports are only returned when they were made in the current environment
 * (see EnvironmentFingerprint), so a cloned database never shows the source
 * environment's "all clear".
 */
class ReportStore {

  /**
   * The key-value collection reports are kept in.
   */
  public const COLLECTION = 'search_api_integrity.reports';

  /**
   * Constructs a ReportStore.
   */
  public function __construct(
    protected KeyValueFactoryInterface $keyValueFactory,
    protected EnvironmentFingerprint $fingerprint,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
  ) {}

  /**
   * How old, in seconds, a report may be and still stand for the index.
   *
   * A stored all-clear that never ages is the mistake this module exists to
   * prevent: with scheduled checks off, or cron stopped, a month-old report
   * would keep saying everything is fine. Three missed intervals (at least
   * an hour) is old with scheduled checks on, a day without them.
   */
  public function maxAge(): int {
    $interval = (int) $this->configFactory->get('search_api_integrity.settings')->get('cron_interval');
    return $interval > 0 ? max(3 * $interval, 3600) : 86400;
  }

  /**
   * Whether a report is too old to be trusted as the index's current state.
   */
  public function isStale(IndexReport $report): bool {
    return $this->time->getCurrentTime() - $report->checkedAt > $this->maxAge();
  }

  /**
   * Stores a report, replacing the index's previous one.
   */
  public function save(IndexReport $report): void {
    $this->store()->set($report->indexId, $report);
  }

  /**
   * Returns the latest report made for an index in this environment.
   */
  public function get(IndexInterface $index): ?IndexReport {
    $report = $this->getAny((string) $index->id());
    if ($report && $report->fingerprint === $this->fingerprint->forIndex($index)) {
      return $report;
    }
    return NULL;
  }

  /**
   * Returns the stored report for an index, whatever environment made it.
   */
  public function getAny(string $index_id): ?IndexReport {
    try {
      $report = $this->store()->get($index_id);
    }
    catch (\Throwable) {
      // A report stored by an incompatible version fails to unserialize.
      return NULL;
    }
    if (!$report instanceof IndexReport || $report->version !== IndexReport::VERSION) {
      return NULL;
    }
    return $report;
  }

  /**
   * Whether a stored report exists but was made somewhere else.
   */
  public function isFromElsewhere(IndexInterface $index): bool {
    $report = $this->getAny((string) $index->id());
    return $report !== NULL && $report->fingerprint !== $this->fingerprint->forIndex($index);
  }

  /**
   * Deletes the stored report of an index.
   */
  public function delete(string $index_id): void {
    $this->store()->delete($index_id);
  }

  /**
   * Deletes every stored report.
   */
  public function deleteAll(): void {
    $this->store()->deleteAll();
  }

  /**
   * Returns the key-value store.
   */
  protected function store(): KeyValueStoreInterface {
    return $this->keyValueFactory->get(self::COLLECTION);
  }

}
