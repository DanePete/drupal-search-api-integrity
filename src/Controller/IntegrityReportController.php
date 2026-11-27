<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Check\IntegrityChecker;
use Drupal\search_api_integrity\Form\CheckAllForm;
use Drupal\search_api_integrity\Render\ReportBuilder;
use Drupal\search_api_integrity\Report\ReportStore;

/**
 * Serves the per-index Integrity tab and the overview of all indexes.
 */
class IntegrityReportController extends ControllerBase {

  /**
   * Constructs an IntegrityReportController.
   */
  public function __construct(
    protected IntegrityChecker $checker,
    protected ReportStore $reportStore,
    protected ReportBuilder $reportBuilder,
  ) {}

  /**
   * Checks one index live and shows the result.
   *
   * The tab always checks afresh: showing a stored "all clear" is exactly
   * the mistake this module exists to prevent. A check is read-only and
   * costs a handful of backend queries.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function index(IndexInterface $search_api_index): array {
    $report = $this->checker->checkAndStore($search_api_index);
    return $this->reportBuilder->buildIndexReport($search_api_index, $report);
  }

  /**
   * Returns the title of the Integrity tab.
   */
  public function indexTitle(IndexInterface $search_api_index): TranslatableMarkup {
    return $this->t('Integrity of %index', ['%index' => (string) $search_api_index->label()]);
  }

  /**
   * Lists every index with its latest report from this environment.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function overview(): array {
    /** @var array<string, \Drupal\search_api\IndexInterface> $indexes */
    $indexes = $this->entityTypeManager()->getStorage('search_api_index')->loadMultiple();
    ksort($indexes);
    $reports = [];
    foreach ($indexes as $index_id => $index) {
      $reports[$index_id] = $this->reportStore->get($index);
    }
    return [
      'intro' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t("Each index is compared three ways: what Search API's tracker believes, what the content holds, and what the search backend really contains. Open an index to check it now."),
      ],
      'check_all' => $this->formBuilder()->getForm(CheckAllForm::class),
      'table' => $this->reportBuilder->buildOverview($indexes, $reports),
      '#cache' => ['max-age' => 0],
    ];
  }

}
