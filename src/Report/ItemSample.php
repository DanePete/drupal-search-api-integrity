<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Report;

/**
 * The outcome of checking a random sample of items, with honest estimates.
 *
 * Checks sample instead of scanning everything so that their cost stays flat
 * as an index grows; the price is that small problems can be missed, which
 * upperBoundPercent() states instead of hiding.
 */
final class ItemSample {

  /**
   * Constructs an ItemSample.
   *
   * @param int $population
   *   How many items the sample was drawn from.
   * @param int $sampled
   *   How many were actually checked.
   * @param array<string, int> $counts
   *   Outcome counts within the sample, keyed by outcome (e.g. "missing").
   * @param array<string, list<string>> $examples
   *   A few item IDs per outcome, for drill-down.
   */
  public function __construct(
    public readonly int $population,
    public readonly int $sampled,
    public readonly array $counts = [],
    public readonly array $examples = [],
  ) {}

  /**
   * How many sampled items had the given outcome.
   */
  public function count(string $outcome): int {
    return $this->counts[$outcome] ?? 0;
  }

  /**
   * Whether every item of the population was checked.
   */
  public function isExhaustive(): bool {
    return $this->sampled >= $this->population;
  }

  /**
   * Extrapolates an outcome count to the whole population.
   */
  public function estimate(string $outcome): int {
    $count = $this->count($outcome);
    if ($this->sampled === 0 || $this->isExhaustive()) {
      return $count;
    }
    return (int) round($count / $this->sampled * $this->population);
  }

  /**
   * The share of the population, in percent, an outcome is estimated at.
   */
  public function percent(string $outcome): float {
    if ($this->sampled === 0) {
      return 0.0;
    }
    return $this->count($outcome) / $this->sampled * 100;
  }

  /**
   * A 95% upper bound on an outcome the sample did not see at all.
   *
   * Uses the "rule of three": with zero hits in n independent draws, the true
   * rate is below 3/n with 95% confidence. Returns NULL when the outcome was
   * seen or the sample covered everything, because then no bound is needed.
   */
  public function upperBoundPercent(string $outcome): ?float {
    if ($this->sampled === 0 || $this->count($outcome) > 0 || $this->isExhaustive()) {
      return NULL;
    }
    return min(100.0, 3 / $this->sampled * 100);
  }

  /**
   * Returns a JSON-safe representation.
   *
   * @return array<string, mixed>
   *   The sample as plain data.
   */
  public function export(): array {
    $estimates = [];
    foreach (array_keys($this->counts) as $outcome) {
      $estimates[$outcome] = $this->estimate($outcome);
    }
    return [
      'population' => $this->population,
      'sampled' => $this->sampled,
      'exhaustive' => $this->isExhaustive(),
      'counts' => $this->counts,
      'estimates' => $estimates,
      'examples' => $this->examples,
    ];
  }

}
