<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Inspector;

/**
 * One page of item IDs read from a backend during a full scan.
 */
final class ScanPage {

  /**
   * Constructs a ScanPage.
   *
   * @param list<string> $itemIds
   *   Search API item IDs, such as "entity:node/12:en".
   * @param string|null $nextCursor
   *   Where the next page starts, or NULL when the scan is complete.
   */
  public function __construct(
    public readonly array $itemIds,
    public readonly ?string $nextCursor,
  ) {}

}
