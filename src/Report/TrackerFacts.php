<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Report;

/**
 * What Search API's tracker believes about an index.
 *
 * This is the bookkeeping that "100% indexed" is computed from. It lives in
 * the database, so a database clone carries it to environments whose backend
 * never received the documents.
 */
final class TrackerFacts {

  /**
   * Constructs a TrackerFacts object.
   *
   * @param int $total
   *   Items tracked.
   * @param int $indexed
   *   Items the tracker marks as indexed.
   * @param int $remaining
   *   Items waiting to be indexed.
   * @param int|null $oldestRemaining
   *   Unix time of the oldest waiting change, when the tracker table can be
   *   read directly; NULL otherwise or when nothing is waiting.
   * @param array<string, array{total: int, indexed: int}> $datasources
   *   The same totals per datasource.
   */
  public function __construct(
    public readonly int $total,
    public readonly int $indexed,
    public readonly int $remaining,
    public readonly ?int $oldestRemaining = NULL,
    public readonly array $datasources = [],
  ) {}

  /**
   * Returns a JSON-safe representation.
   *
   * @return array<string, mixed>
   *   The facts as plain data.
   */
  public function export(): array {
    return [
      'total' => $this->total,
      'indexed' => $this->indexed,
      'remaining' => $this->remaining,
      'oldest_remaining' => $this->oldestRemaining,
      'datasources' => $this->datasources,
    ];
  }

}
