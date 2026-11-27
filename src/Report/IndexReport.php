<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Report;

use Drupal\search_api_integrity\Inspector\BackendFacts;

/**
 * The result of checking one index: the facts and what they add up to.
 */
final class IndexReport {

  /**
   * The version of the stored shape.
   *
   * Bumped whenever the shape changes, so old stored reports are discarded
   * instead of being unserialized into a different class shape.
   */
  public const VERSION = 1;

  /**
   * The shape version this object was created with.
   */
  public readonly int $version;

  /**
   * Constructs an IndexReport.
   *
   * @param string $indexId
   *   The index ID.
   * @param string $indexLabel
   *   The index label at check time.
   * @param string|null $serverId
   *   The server the index was on.
   * @param string $inspectorId
   *   The inspector plugin that read the backend ("" when none ran).
   * @param int $checkedAt
   *   Unix time of the check.
   * @param int $durationMs
   *   How long the check took, in milliseconds.
   * @param string $fingerprint
   *   The environment fingerprint the check ran in.
   * @param \Drupal\search_api_integrity\Report\TrackerFacts|null $tracker
   *   Tracker counts, if the tracker could be read.
   * @param array{total: int|null, datasources: array<string, int|null>} $content
   *   Expected item counts computed from the datasources' own storage.
   * @param \Drupal\search_api_integrity\Inspector\BackendFacts|null $backend
   *   What the backend holds, if it was reached.
   * @param array<string, \Drupal\search_api_integrity\Report\ItemSample> $samples
   *   Sample checks, keyed "missing" and "orphans".
   * @param list<\Drupal\search_api_integrity\Report\Finding> $findings
   *   Everything worth reporting.
   */
  public function __construct(
    public readonly string $indexId,
    public readonly string $indexLabel,
    public readonly ?string $serverId,
    public readonly string $inspectorId,
    public readonly int $checkedAt,
    public readonly int $durationMs,
    public readonly string $fingerprint,
    public readonly ?TrackerFacts $tracker,
    public readonly array $content,
    public readonly ?BackendFacts $backend,
    public readonly array $samples,
    public readonly array $findings,
  ) {
    $this->version = self::VERSION;
  }

  /**
   * The worst severity among the findings; Ok when there are none.
   */
  public function severity(): Severity {
    return Severity::worst(array_map(static fn (Finding $finding): Severity => $finding->severity, $this->findings));
  }

  /**
   * Findings at or above a severity, worst first.
   *
   * @return list<\Drupal\search_api_integrity\Report\Finding>
   *   The matching findings.
   */
  public function findingsAtLeast(Severity $severity): array {
    $findings = array_values(array_filter($this->findings, static fn (Finding $finding): bool => $finding->severity->atLeast($severity)));
    usort($findings, static fn (Finding $a, Finding $b): int => $b->severity->value <=> $a->severity->value);
    return $findings;
  }

  /**
   * Returns the first finding with a code, if any.
   */
  public function getFinding(string $code): ?Finding {
    foreach ($this->findings as $finding) {
      if ($finding->code === $code) {
        return $finding;
      }
    }
    return NULL;
  }

  /**
   * Returns a JSON-safe representation, as printed by Drush.
   *
   * @return array<string, mixed>
   *   The report as plain data.
   */
  public function export(): array {
    return [
      'index' => $this->indexId,
      'label' => $this->indexLabel,
      'server' => $this->serverId,
      'status' => $this->severity()->machineName(),
      'checked' => gmdate('c', $this->checkedAt),
      'duration_ms' => $this->durationMs,
      'inspector' => $this->inspectorId,
      'tracker' => $this->tracker?->export(),
      'content' => $this->content,
      'backend' => $this->backend?->export($this->indexId),
      'samples' => array_map(static fn (ItemSample $sample): array => $sample->export(), $this->samples),
      'findings' => array_map(fn (Finding $finding): array => $finding->export($this->indexId), $this->findingsAtLeast(Severity::Ok)),
    ];
  }

}
