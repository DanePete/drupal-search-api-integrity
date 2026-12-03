<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Hook;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Datetime\FormattedDateDiff;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\search_api_integrity\Check\IntegrityChecker;
use Drupal\search_api_integrity\Report\IndexReport;
use Drupal\search_api_integrity\Report\ReportStore;
use Drupal\search_api_integrity\Report\Severity;

/**
 * Status report entry summarizing every index.
 */
class SearchApiIntegrityRequirements {

  use StringTranslationTrait;

  /**
   * Seconds after which the status report starts no further live check.
   *
   * The status report is a web request; each live check asks the backend
   * a dozen questions, and a backend that is down makes each wait for a
   * connector timeout.
   */
  public const LIVE_CHECK_TIME_BUDGET = 10;

  /**
   * Constructs the requirements hook class.
   */
  public function __construct(
    protected IntegrityChecker $checker,
    protected ReportStore $reportStore,
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * Uses the stored reports. Where an index has none from this environment
   * (typically right after a database clone, when the stored ones describe
   * the source environment and are ignored), a limited number of indexes are
   * checked live, because that is exactly when the answer matters.
   *
   * @return array<string, array<string, mixed>>
   *   The requirement.
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    /** @var array<string, \Drupal\search_api\IndexInterface> $indexes */
    $indexes = $this->entityTypeManager->getStorage('search_api_index')->loadMultiple();
    if (!$indexes) {
      return [];
    }
    ksort($indexes);
    $budget = (int) $this->configFactory->get('search_api_integrity.settings')->get('status_report_live_limit');

    $deadline = hrtime(TRUE) + (int) ($this->liveCheckTimeBudget() * 1e9);
    $reports = [];
    $unchecked = [];
    $outdated = [];
    foreach ($indexes as $index_id => $index) {
      $report = $this->reportStore->get($index);
      $old = NULL;
      if ($report && $this->reportStore->isStale($report)) {
        // An all-clear that nobody renewed says nothing about now.
        $old = $report;
        $report = NULL;
      }
      if (!$report && $budget > 0 && hrtime(TRUE) < $deadline) {
        $report = $this->checker->checkAndStore($index);
        $budget--;
      }
      if ($report) {
        $reports[$index_id] = $report;
      }
      elseif ($old) {
        // Plain text: the list is escaped once, as a whole, below.
        $outdated[] = PlainTextOutput::renderFromHtml((string) $this->t('@index (last checked @ago ago)', [
          '@index' => $index->label() ?? $index_id,
          '@ago' => $this->age($old->checkedAt),
        ]));
      }
      else {
        $unchecked[] = $index->label() ?? $index_id;
      }
    }

    $severity = Severity::worst(array_map(static fn (IndexReport $report): Severity => $report->severity(), $reports));
    $troubled = array_filter($reports, static fn (IndexReport $report): bool => $report->severity()->atLeast(Severity::Warning));

    $items = [];
    foreach ($troubled as $index_id => $report) {
      $codes = array_map(static fn ($finding): string => $finding->code, $report->findingsAtLeast(Severity::Warning));
      $items[] = $this->t('<a href=":url">%index</a>: @severity (@codes), checked @ago ago.', [
        ':url' => Url::fromRoute('search_api_integrity.index', ['search_api_index' => $index_id])->toString(),
        '%index' => $report->indexLabel,
        '@severity' => $report->severity()->label(),
        '@codes' => implode(', ', $codes),
        '@ago' => $this->age($report->checkedAt),
      ]);
    }
    if ($outdated) {
      $severity = Severity::worst([$severity, Severity::Warning]);
      $items[] = $this->t('Not checked recently enough to trust: @indexes. Run <code>drush search-api-integrity:check</code>, turn on scheduled checks in the <a href=":settings">settings</a>, or open the <a href=":url">overview</a>.', [
        '@indexes' => implode(', ', $outdated),
        ':settings' => Url::fromRoute('search_api_integrity.settings')->toString(),
        ':url' => Url::fromRoute('search_api_integrity.overview')->toString(),
      ]);
    }
    if ($unchecked) {
      $severity = Severity::worst([$severity, Severity::Warning]);
      $items[] = $this->t('Not yet checked in this environment: %indexes. Run <code>drush search-api-integrity:check</code> or open the <a href=":url">overview</a>.', [
        '%indexes' => implode(', ', $unchecked),
        ':url' => Url::fromRoute('search_api_integrity.overview')->toString(),
      ]);
    }

    // Info is not an all-clear: such a check also says what it could not
    // look at (a read-only or disabled index, sampling off), as the Integrity
    // tab does.
    $noted = array_filter($reports, static fn (IndexReport $report): bool => $report->severity() === Severity::Info);
    if (!$troubled && !$unchecked && !$outdated && $noted) {
      foreach ($noted as $index_id => $report) {
        $items[] = $this->t('<a href=":url">%index</a>: @codes, checked @ago ago.', [
          ':url' => Url::fromRoute('search_api_integrity.index', ['search_api_index' => $index_id])->toString(),
          '%index' => $report->indexLabel,
          '@codes' => implode(', ', array_map(static fn ($finding): string => $finding->code, $report->findingsAtLeast(Severity::Info))),
          '@ago' => $this->age($report->checkedAt),
        ]);
      }
      $value = $this->formatPlural(count($noted), 'No problems found, but not everything could be checked for 1 index', 'No problems found, but not everything could be checked for @count indexes');
    }
    elseif (!$troubled && !$unchecked && !$outdated) {
      $oldest = $reports ? min(array_map(static fn (IndexReport $report): int => $report->checkedAt, $reports)) : 0;
      $value = $this->formatPlural(
        count($reports),
        'The index agrees with its backend (checked @ago ago)',
        'All @count indexes agree with their backends (oldest check @ago ago)',
        ['@ago' => $this->age($oldest)],
      );
    }
    elseif ($troubled) {
      $value = $this->formatPlural(count($troubled), '1 of @total indexes has problems', '@count of @total indexes have problems', ['@total' => count($indexes)]);
    }
    elseif (!$reports) {
      $value = $outdated ? $this->t('Not checked recently') : $this->t('Not checked in this environment yet');
    }
    else {
      $value = $this->formatPlural(count($unchecked) + count($outdated), '1 index has not been checked recently', '@count indexes have not been checked recently');
    }

    $requirement = [
      'title' => $this->t('Search API integrity'),
      'value' => $value,
      'severity' => $severity === Severity::Info ? RequirementSeverity::OK : $severity->requirementSeverity(),
    ];
    if ($items) {
      $requirement['description'] = [
        '#theme' => 'item_list',
        '#items' => $items,
      ];
    }
    return ['search_api_integrity' => $requirement];
  }

  /**
   * How long ago a time was, as text.
   */
  protected function age(int $time): string {
    $ago = $this->dateFormatter->formatTimeDiffSince($time);
    return $ago instanceof FormattedDateDiff ? $ago->getString() : (string) $ago;
  }

  /**
   * Seconds the status report may spend on live checks.
   */
  protected function liveCheckTimeBudget(): float {
    return (float) self::LIVE_CHECK_TIME_BUDGET;
  }

}
