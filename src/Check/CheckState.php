<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Check;

use Drupal\search_api_integrity\Inspector\BackendFacts;
use Drupal\search_api_integrity\Report\Finding;
use Drupal\search_api_integrity\Report\TrackerFacts;

/**
 * Facts and findings gathered during one check, before they become a report.
 *
 * @internal
 */
final class CheckState {

  /**
   * Tracker totals.
   */
  public ?TrackerFacts $tracker = NULL;

  /**
   * Expected item counts from the content.
   *
   * @var array{total: int|null, datasources: array<string, int|null>}
   */
  public array $content = ['total' => NULL, 'datasources' => []];

  /**
   * What the backend holds.
   */
  public ?BackendFacts $backend = NULL;

  /**
   * The inspector that read the backend.
   */
  public string $inspectorId = '';

  /**
   * Sample results, keyed "missing" and "orphans".
   *
   * @var array<string, \Drupal\search_api_integrity\Report\ItemSample|null>
   */
  public array $samples = [];

  /**
   * Findings so far.
   *
   * @var list<\Drupal\search_api_integrity\Report\Finding>
   */
  public array $findings = [];

  /**
   * Whether a finding with a code was already raised.
   */
  public function hasFinding(string $code): bool {
    foreach ($this->findings as $finding) {
      if ($finding instanceof Finding && $finding->code === $code) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
