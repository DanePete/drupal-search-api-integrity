<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Report\Finding;
use Drupal\search_api_integrity\Report\IndexReport;

/**
 * Dispatched after an index was checked, before the report is stored.
 *
 * Subscribers can add findings (checks for a backend this module does not
 * know in depth), remove findings a site deliberately accepts, or forward
 * problems to alerting. The facts are read-only.
 *
 * @see \Drupal\search_api_integrity\Event\SearchApiIntegrityEvents::INDEX_CHECKED
 */
class IndexCheckedEvent extends Event {

  /**
   * Constructs an IndexCheckedEvent.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The checked index.
   * @param \Drupal\search_api_integrity\Report\IndexReport $report
   *   The report as computed, with its findings.
   * @param list<\Drupal\search_api_integrity\Report\Finding> $findings
   *   The findings, which subscribers may change.
   */
  public function __construct(
    protected IndexInterface $index,
    protected IndexReport $report,
    protected array $findings,
  ) {}

  /**
   * Returns the checked index.
   */
  public function getIndex(): IndexInterface {
    return $this->index;
  }

  /**
   * Returns the report as computed by this module (facts and findings).
   */
  public function getReport(): IndexReport {
    return $this->report;
  }

  /**
   * Returns the current findings.
   *
   * @return list<\Drupal\search_api_integrity\Report\Finding>
   *   The findings.
   */
  public function getFindings(): array {
    return $this->findings;
  }

  /**
   * Adds a finding.
   */
  public function addFinding(Finding $finding): static {
    $this->findings[] = $finding;
    return $this;
  }

  /**
   * Removes every finding with a code.
   */
  public function removeFinding(string $code): static {
    $this->findings = array_values(array_filter($this->findings, static fn (Finding $finding): bool => $finding->code !== $code));
    return $this;
  }

}
