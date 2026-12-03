<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Render;

use Drupal\Component\Utility\Html;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Datetime\FormattedDateDiff;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Link;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Repair\RepairType;
use Drupal\search_api_integrity\Report\Finding;
use Drupal\search_api_integrity\Report\IndexReport;
use Drupal\search_api_integrity\Report\ItemSample;
use Drupal\search_api_integrity\Report\Severity;

/**
 * Builds the render arrays for reports.
 *
 * Severity is always written out as text next to its color, every table has
 * a caption and header cells, and nothing on the page updates by itself, so
 * no live region is needed. Pages built from live checks are never cached.
 */
class ReportBuilder {

  use StringTranslationTrait;

  /**
   * Constructs a ReportBuilder.
   */
  public function __construct(
    protected DateFormatterInterface $dateFormatter,
    protected AccountInterface $currentUser,
    protected LanguageManagerInterface $languageManager,
  ) {}

  /**
   * Formats a number for the current language.
   *
   * Uses ICU's rules (grouping and decimal marks differ between locales)
   * when PHP's intl extension is present; otherwise plain digits with a
   * point, which no locale misreads as a thousands separator.
   */
  public function formatNumber(int|float $number, int $decimals = 0): string {
    if (class_exists(\NumberFormatter::class)) {
      $formatter = new \NumberFormatter($this->languageManager->getCurrentLanguage()->getId(), \NumberFormatter::DECIMAL);
      $formatter->setAttribute(\NumberFormatter::FRACTION_DIGITS, $decimals);
      $formatted = $formatter->format($number);
      if (is_string($formatted)) {
        return $formatted;
      }
    }
    return number_format($number, $decimals, '.', '');
  }

  /**
   * Builds the report of one index.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function buildIndexReport(IndexInterface $index, IndexReport $report): array {
    $severity = $report->severity();
    $problems = count($report->findingsAtLeast(Severity::Warning));
    $build = [
      '#attached' => ['library' => ['search_api_integrity/report']],
      '#cache' => ['max-age' => 0],
    ];

    $build['summary'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => [
          'search-api-integrity-summary',
          'search-api-integrity-summary--' . $severity->machineName(),
        ],
      ],
      'status' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['class' => ['search-api-integrity-summary__status']],
        '#value' => match (TRUE) {
          $problems > 0 => $this->formatPlural($problems, '@severity: 1 problem found.', '@severity: @count problems found.', ['@severity' => $severity->label()]),
          // Info is not an all-clear: it also says what was not checked.
          $severity === Severity::Info => $this->t('@severity: no problems found, but not everything could be checked. Read the notes below.', ['@severity' => $severity->label()]),
          default => $this->t('@severity: no problems found.', ['@severity' => $severity->label()]),
        },
      ],
      'meta' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Checked @date in @ms ms with the @inspector inspector.', [
          '@date' => $this->dateFormatter->format($report->checkedAt, 'short'),
          '@ms' => $report->durationMs,
          '@inspector' => $report->inspectorId ?: $this->t('no'),
        ]),
      ],
    ];
    if ($report->backend?->endpoint) {
      $build['summary']['endpoint'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Backend checked: @endpoint', ['@endpoint' => $report->backend->endpoint]),
      ];
    }

    $build['findings'] = $this->scrollable($this->findingsTable($index, $report));
    $build['counts'] = $this->scrollable($this->countsTable($report));
    if ($report->backend && $report->backend->siteHashes) {
      $build['hashes'] = $this->scrollable($this->hashesTable($index, $report));
    }
    if ($report->samples) {
      $build['samples'] = $this->samplesSection($report);
    }
    $build['again'] = [
      '#type' => 'link',
      '#title' => $this->t('Check again'),
      '#url' => Url::fromRoute('search_api_integrity.index', ['search_api_index' => $index->id()]),
      '#attributes' => ['class' => ['button']],
    ];
    return $build;
  }

  /**
   * Builds the overview of every index, from stored reports.
   *
   * @param array<string, \Drupal\search_api\IndexInterface> $indexes
   *   All indexes, keyed by ID.
   * @param array<string, \Drupal\search_api_integrity\Report\IndexReport|null> $reports
   *   The latest report made in this environment, per index ID.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function buildOverview(array $indexes, array $reports): array {
    $rows = [];
    foreach ($indexes as $index_id => $index) {
      $report = $reports[$index_id] ?? NULL;
      $link = Link::fromTextAndUrl($index->label() ?? $index_id, Url::fromRoute('search_api_integrity.index', ['search_api_index' => $index_id]));
      if (!$report) {
        $rows[] = [
          $link,
          $index->getServerId() ?? $this->t('None'),
          $this->t('Not checked in this environment yet'),
          '',
          '',
        ];
        continue;
      }
      $problems = array_map(static fn (Finding $finding): string => $finding->code, $report->findingsAtLeast(Severity::Warning));
      $rows[] = [
        $link,
        $report->serverId ?? $this->t('None'),
        ['data' => $this->severityLabel($report->severity())],
        $problems ? implode(', ', $problems) : $this->t('None'),
        $this->t('@time ago', ['@time' => $this->interval($report->checkedAt)]),
      ];
    }
    $table = [
      '#type' => 'table',
      '#caption' => $this->t('Search indexes'),
      '#header' => [
        ['data' => $this->t('Index'), 'scope' => 'col'],
        ['data' => $this->t('Server'), 'scope' => 'col'],
        ['data' => $this->t('Status'), 'scope' => 'col'],
        ['data' => $this->t('Problems'), 'scope' => 'col'],
        ['data' => $this->t('Last checked'), 'scope' => 'col'],
      ],
      '#rows' => $rows,
      '#empty' => $this->t('There are no search indexes yet.'),
    ];
    return $this->scrollable($table) + [
      '#attached' => ['library' => ['search_api_integrity/report']],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Wraps a table so it scrolls sideways on narrow screens.
   *
   * Tables keep their shape on a phone instead of being restacked; the
   * wrapper is a focusable, labeled region so keyboard users can scroll it
   * (WCAG 2.1.1).
   *
   * @param array<string, mixed> $table
   *   A table render array with a caption.
   *
   * @return array<string, mixed>
   *   The wrapped table.
   */
  public function scrollable(array $table): array {
    return [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['search-api-integrity-scroll'],
        'role' => 'region',
        'tabindex' => '0',
        'aria-label' => (string) ($table['#caption'] ?? ''),
      ],
      'table' => $table,
    ];
  }

  /**
   * Builds a severity label: text plus a class for color.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function severityLabel(Severity $severity): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#value' => $severity->label(),
      '#attributes' => [
        'class' => [
          'search-api-integrity-severity',
          'search-api-integrity-severity--' . $severity->machineName(),
        ],
      ],
    ];
  }

  /**
   * Whether the current user may run repairs.
   */
  public function canRepair(): bool {
    return $this->currentUser->hasPermission('repair search api integrity') || $this->currentUser->hasPermission('administer search_api');
  }

  /**
   * Whether the delete-hash route can carry a site hash.
   *
   * A hash set in settings.php, or written by another program sharing the
   * core, may hold any characters; the route accepts only these, and
   * generating its URL for anything else throws. Such a hash is deleted with
   * Drush, whose command the report shows.
   */
  public static function hashFitsRoute(string $hash): bool {
    return (bool) preg_match('/^[A-Za-z0-9_-]+$/', $hash);
  }

  /**
   * Returns the URL that performs (or confirms) a finding's repair.
   */
  public function repairUrl(IndexInterface $index, Finding $finding): ?Url {
    $hash = (string) ($finding->repairArguments['hash'] ?? '');
    return match ($finding->repair) {
      NULL => NULL,
      RepairType::RebuildTracker => Url::fromRoute('entity.search_api_index.rebuild_tracker', ['search_api_index' => $index->id()]),
      RepairType::DeleteHash => static::hashFitsRoute($hash) ? Url::fromRoute('search_api_integrity.delete_hash', [
        'search_api_index' => $index->id(),
        'hash' => $hash,
      ]) : NULL,
      default => Url::fromRoute('search_api_integrity.repair', [
        'search_api_index' => $index->id(),
        'repair' => $finding->repair->value,
      ]),
    };
  }

  /**
   * Builds the findings table.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function findingsTable(IndexInterface $index, IndexReport $report): array {
    $can_repair = $this->canRepair();
    $rows = [];
    foreach ($report->findingsAtLeast(Severity::Ok) as $finding) {
      $repair = [];
      $url = $this->repairUrl($index, $finding);
      if ($finding->repair && $url && $url->access($this->currentUser)) {
        if ($can_repair || $finding->repair === RepairType::RebuildTracker) {
          $repair['link'] = [
            '#type' => 'link',
            '#title' => $finding->repair->label(),
            '#url' => $url,
            '#attributes' => ['class' => ['button', 'button--small']],
          ];
        }
      }
      if ($finding->repair) {
        $repair['command'] = [
          '#type' => 'html_tag',
          '#tag' => 'code',
          // The command carries the site hash Solr returned: text, not markup.
          '#value' => Html::escape($finding->repair->drushCommand((string) $index->id(), $finding->repairArguments)),
          '#attributes' => ['class' => ['search-api-integrity-command']],
        ];
      }
      $rows[] = [
        'class' => ['search-api-integrity-finding--' . $finding->severity->machineName()],
        'data' => [
          ['data' => $this->severityLabel($finding->severity)],
          ['data' => ['#markup' => $finding->message]],
          ['data' => $repair],
        ],
      ];
    }
    return [
      '#type' => 'table',
      '#caption' => $this->t('Findings'),
      '#header' => [
        ['data' => $this->t('Severity'), 'scope' => 'col'],
        ['data' => $this->t('Finding'), 'scope' => 'col'],
        ['data' => $this->t('Repair'), 'scope' => 'col'],
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No problems found: the tracker, the content and the backend agree.'),
      '#attributes' => ['class' => ['search-api-integrity-findings']],
    ];
  }

  /**
   * Builds the table of the three accounts of the index.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function countsTable(IndexReport $report): array {
    $unknown = $this->t('Unknown');
    $format = fn (?int $value): string|TranslatableMarkup => $value === NULL ? $unknown : $this->formatNumber($value);
    $tracker = $report->tracker;
    $backend = $report->backend;
    $rows = [
      [$this->t('Items the tracker knows'), $format($tracker?->total)],
      [$this->t('Indexed, according to the tracker'), $format($tracker?->indexed)],
      [$this->t('Waiting to be indexed'), $format($tracker?->remaining)],
      [$this->t('Items in the content'), $format($report->content['total'])],
      [$this->t("Documents this index's searches see"), $format($backend?->visible)],
    ];
    if ($backend?->siteHash !== NULL) {
      $rows[] = [
        $this->t('Documents written by this site (site hash @hash)', ['@hash' => $backend->siteHash]),
        $format($backend->current),
      ];
      $rows[] = [$this->t('Documents in the whole core or collection'), $format($backend->collectionTotal)];
    }
    else {
      $rows[] = [$this->t('Documents in the backend'), $format($backend?->current)];
    }
    return [
      '#type' => 'table',
      '#caption' => $this->t('Counts'),
      '#header' => [
        ['data' => $this->t('What'), 'scope' => 'col'],
        ['data' => $this->t('Count'), 'scope' => 'col'],
      ],
      '#rows' => array_map(static fn (array $row): array => [
        ['data' => $row[0], 'header' => TRUE, 'scope' => 'row'],
        $row[1],
      ], $rows),
      '#attributes' => ['class' => ['search-api-integrity-counts']],
    ];
  }

  /**
   * Builds the documents-per-site-hash table.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function hashesTable(IndexInterface $index, IndexReport $report): array {
    $backend = $report->backend;
    assert($backend !== NULL);
    $stale = [];
    $active = [];
    foreach ($report->findings as $finding) {
      if ($finding->code === 'stale_hash') {
        $stale[(string) ($finding->repairArguments['hash'] ?? '')] = $finding;
      }
      elseif ($finding->code === 'active_other_hash') {
        $active[(string) ($finding->details['hash'] ?? '')] = $finding;
      }
    }
    $can_repair = $this->canRepair();
    $rows = [];
    foreach ($backend->siteHashes as $hash => $info) {
      $hash = (string) $hash;
      if ($hash === $backend->siteHash) {
        $status = $this->t('This site');
      }
      elseif (isset($stale[$hash])) {
        $status = $this->t('Stale');
      }
      elseif (isset($active[$hash])) {
        $status = $this->t('Another site (written recently)');
      }
      else {
        $status = $this->t('Another site (trusted)');
      }
      $action = '';
      if (isset($stale[$hash]) && $can_repair && static::hashFitsRoute($hash)) {
        $action = [
          'data' => [
            '#type' => 'link',
            '#title' => $this->formatPlural($info['count'], 'Delete 1 document', 'Delete @count documents'),
            '#url' => Url::fromRoute('search_api_integrity.delete_hash', [
              'search_api_index' => $index->id(),
              'hash' => $hash,
            ]),
            '#attributes' => ['class' => ['button', 'button--small', 'button--danger']],
          ],
        ];
      }
      elseif (isset($active[$hash]) && $can_repair && static::hashFitsRoute($hash)) {
        // Not a repair: the form shows what would go and asks the person to
        // confirm that no live site uses the hash.
        $action = [
          'data' => [
            '#type' => 'link',
            '#title' => $this->t('Review deletion'),
            '#url' => Url::fromRoute('search_api_integrity.delete_hash', [
              'search_api_index' => $index->id(),
              'hash' => $hash,
            ]),
          ],
        ];
      }
      $rows[] = [
        // A value read from the backend: escaped, not just filtered.
        ['data' => ['#type' => 'html_tag', '#tag' => 'code', '#value' => Html::escape($hash)]],
        $this->formatNumber($info['count']),
        $info['last_written'] !== NULL ? $this->dateFormatter->format($info['last_written'], 'short') : $this->t('Unknown'),
        $status,
        $action,
      ];
    }
    return [
      '#type' => 'table',
      '#caption' => $this->t('Documents of this index per site hash'),
      '#attributes' => ['class' => ['search-api-integrity-hashes']],
      '#header' => [
        ['data' => $this->t('Site hash'), 'scope' => 'col'],
        ['data' => $this->t('Documents'), 'scope' => 'col'],
        ['data' => $this->t('Last written'), 'scope' => 'col'],
        ['data' => $this->t('Belongs to'), 'scope' => 'col'],
        ['data' => $this->t('Action'), 'scope' => 'col'],
      ],
      '#rows' => $rows,
    ];
  }

  /**
   * Describes the sample checks in sentences, with example IDs.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function samplesSection(IndexReport $report): array {
    $items = [];
    if ($sample = $report->samples['missing'] ?? NULL) {
      $items[] = $this->sampleSentence($sample, 'missing', $this->t('Tracked as indexed, looked up in the backend'));
    }
    if ($sample = $report->samples['orphans'] ?? NULL) {
      $items[] = $this->sampleSentence($sample, 'orphaned', $this->t('Read from the backend, looked up in the content'));
    }
    $section = [
      '#type' => 'details',
      '#title' => $this->t('Sample checks'),
      '#open' => FALSE,
      'list' => [
        '#theme' => 'item_list',
        '#items' => $items,
      ],
    ];
    foreach ($report->samples as $key => $sample) {
      foreach ($sample->examples as $outcome => $ids) {
        if (!$ids) {
          continue;
        }
        $section['examples_' . $key . '_' . $outcome] = [
          '#theme' => 'item_list',
          '#title' => $this->t('Examples: @outcome', ['@outcome' => $this->outcomeLabel($outcome)]),
          '#items' => array_map(static fn (string $id): array => [
            '#type' => 'html_tag',
            '#tag' => 'code',
            '#value' => Html::escape($id),
          ], $ids),
        ];
      }
    }
    return $section;
  }

  /**
   * Builds one sentence describing a sample.
   */
  protected function sampleSentence(ItemSample $sample, string $outcome, TranslatableMarkup $what): TranslatableMarkup {
    $bound = $sample->upperBoundPercent($outcome);
    $label = $this->outcomeLabel($outcome);
    if ($sample->isExhaustive()) {
      return $this->t('@what: all @sampled checked, @count @outcome.', [
        '@what' => $what,
        '@sampled' => $sample->sampled,
        '@count' => $sample->count($outcome),
        '@outcome' => $label,
      ]);
    }
    if ($bound !== NULL) {
      return $this->t('@what: @sampled of @population checked, none @outcome (with 95% confidence fewer than @bound%).', [
        '@what' => $what,
        '@sampled' => $sample->sampled,
        '@population' => $sample->population,
        '@outcome' => $label,
        '@bound' => $this->formatNumber($bound, 1),
      ]);
    }
    return $this->t('@what: @sampled of @population checked, @count @outcome (about @estimate in total).', [
      '@what' => $what,
      '@sampled' => $sample->sampled,
      '@population' => $sample->population,
      '@count' => $sample->count($outcome),
      '@outcome' => $label,
      '@estimate' => $sample->estimate($outcome),
    ]);
  }

  /**
   * Returns a readable name for a sample outcome.
   */
  protected function outcomeLabel(string $outcome): TranslatableMarkup|string {
    return match ($outcome) {
      'missing' => $this->t('missing'),
      'rejected' => $this->t('excluded by processors'),
      'gone' => $this->t('no longer existing'),
      'orphaned' => $this->t('orphaned'),
      'untracked' => $this->t('not tracked'),
      'unavailable' => $this->t('of a datasource that cannot be loaded'),
      default => $outcome,
    };
  }

  /**
   * How long ago a time was, as text.
   */
  protected function interval(int $time): string {
    // Documented as a string, but returned as translatable markup.
    $diff = $this->dateFormatter->formatTimeDiffSince($time);
    return $diff instanceof FormattedDateDiff ? $diff->getString() : (string) $diff;
  }

}
