<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Check\IntegrityChecker;
use Drupal\search_api_integrity\Report\ReportStore;

/**
 * Hook implementations for Search API Integrity.
 */
class SearchApiIntegrityHooks {

  /**
   * The state key holding the time of the last scheduled check.
   */
  public const LAST_CRON = 'search_api_integrity.last_cron';

  /**
   * Seconds after which a cron run starts no further index check.
   */
  public const CRON_TIME_BUDGET = 120;

  /**
   * Constructs the hook class.
   */
  public function __construct(
    protected IntegrityChecker $checker,
    protected ReportStore $reportStore,
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected StateInterface $state,
    protected TimeInterface $time,
    protected KeyValueFactoryInterface $keyValueFactory,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Checks every index once per interval. An index without a report made in
   * this environment (a fresh install, or a database that was just cloned
   * in) is checked on the next run regardless of the interval, because the
   * "last run" timestamp itself arrives with the cloned database.
   */
  #[Hook('cron')]
  public function cron(): void {
    $interval = (int) $this->configFactory->get('search_api_integrity.settings')->get('cron_interval');
    if ($interval <= 0) {
      return;
    }
    $now = $this->time->getRequestTime();
    $last = (int) $this->state->get(self::LAST_CRON, 0);
    if ($now - $last < $interval && !$this->hasUncheckedIndex()) {
      return;
    }
    $this->state->set(self::LAST_CRON, $now);
    $total = count($this->entityTypeManager->getStorage('search_api_index')->getQuery()->accessCheck(FALSE)->execute());
    $reports = $this->checker->checkAll(NULL, TRUE, $this->cronTimeBudget());
    if (count($reports) < $total) {
      // The budget ran out: leave the schedule as it was, so the next run
      // carries on with the indexes checked longest ago.
      $this->state->set(self::LAST_CRON, $last);
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for search_api_index.
   */
  #[Hook('search_api_index_delete')]
  public function indexDelete(IndexInterface $index): void {
    $this->reportStore->delete((string) $index->id());
  }

  /**
   * Implements hook_module_preuninstall().
   *
   * Uninstall cleanup lives here because hook_uninstall() cannot be
   * implemented as a hook class method.
   */
  #[Hook('module_preuninstall')]
  public function modulePreuninstall(string $module): void {
    if ($module !== 'search_api_integrity') {
      return;
    }
    $this->keyValueFactory->get(ReportStore::COLLECTION)->deleteAll();
    $this->state->delete(self::LAST_CRON);
    // Scan claims are named after their index; a killed scan can leave one.
    $claims = array_filter(
      array_keys($this->keyValueFactory->get('state')->getAll()),
      static fn (string|int $name): bool => str_starts_with((string) $name, 'search_api_integrity.scan.'),
    );
    $this->state->deleteMultiple(array_map('strval', $claims));
  }

  /**
   * Seconds after which a cron run starts no further index check.
   */
  protected function cronTimeBudget(): float {
    return (float) self::CRON_TIME_BUDGET;
  }

  /**
   * Whether an enabled index has no report from this environment.
   */
  protected function hasUncheckedIndex(): bool {
    /** @var \Drupal\search_api\IndexInterface $index */
    foreach ($this->entityTypeManager->getStorage('search_api_index')->loadMultiple() as $index) {
      if ($index->status() && !$this->reportStore->get($index)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
