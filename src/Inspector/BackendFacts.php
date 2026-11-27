<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Inspector;

/**
 * What a search backend actually holds for one index, read from the backend.
 *
 * Every count is NULL when the backend cannot tell, so the checker never
 * mistakes "unknown" for "zero".
 */
final class BackendFacts {

  /**
   * Constructs a BackendFacts object.
   *
   * @param bool $available
   *   Whether the backend answered at all.
   * @param string|null $error
   *   Why it did not, in plain text without credentials.
   * @param int|null $visible
   *   Documents this index's own searches see. For Solr without the "this
   *   site only" option that includes every site hash.
   * @param int|null $current
   *   Documents for this index written by this site (current site hash).
   * @param string|null $siteHash
   *   The site hash documents are written under, if the backend uses one.
   * @param bool|null $filtersBySiteHash
   *   Whether searches only see documents of the current site hash.
   * @param array<string, array{count: int, last_written: int|null}> $siteHashes
   *   Documents of this index per site hash, including the current one.
   * @param int|null $collectionTotal
   *   All documents in the core or collection, of every index and site.
   * @param list<array{hash: string, index: string, count: int}> $otherIndexes
   *   Documents in the same collection that belong to other index IDs.
   * @param string|null $endpoint
   *   A human-readable name of what was queried (core URL, table), never
   *   containing credentials.
   * @param int|null $lastWrite
   *   Unix time of the last write the site made, when the backend records it.
   *   Used to allow for commit delays right after indexing.
   * @param list<\Drupal\search_api_integrity\Report\Finding> $findings
   *   Backend-specific findings, such as schema problems.
   * @param array<string, mixed> $extra
   *   Backend-specific facts for display and JSON output.
   */
  public function __construct(
    public readonly bool $available,
    public readonly ?string $error = NULL,
    public readonly ?int $visible = NULL,
    public readonly ?int $current = NULL,
    public readonly ?string $siteHash = NULL,
    public readonly ?bool $filtersBySiteHash = NULL,
    public readonly array $siteHashes = [],
    public readonly ?int $collectionTotal = NULL,
    public readonly array $otherIndexes = [],
    public readonly ?string $endpoint = NULL,
    public readonly ?int $lastWrite = NULL,
    public readonly array $findings = [],
    public readonly array $extra = [],
  ) {}

  /**
   * Builds the facts for a backend that could not be reached.
   */
  public static function unavailable(string $error, ?string $endpoint = NULL): self {
    return new self(available: FALSE, error: $error, endpoint: $endpoint);
  }

  /**
   * Whether the documents under a site hash may belong to a live site.
   *
   * A site that still writes to the core keeps its hash's newest document
   * recent, so a hash written to within the grace period is treated as
   * alive, and so is one whose write time is unknown: nothing then separates
   * a dead site from a live one, and deleting is irreversible.
   *
   * @param string $hash
   *   The site hash.
   * @param int $now
   *   The current Unix time.
   * @param int $grace
   *   Seconds since the last write within which a hash counts as alive; 0
   *   turns the guard off.
   */
  public function hashMayBeLive(string $hash, int $now, int $grace): bool {
    if ($grace <= 0) {
      return FALSE;
    }
    $last = $this->siteHashes[$hash]['last_written'] ?? NULL;
    return $last === NULL || ($now - $last) < $grace;
  }

  /**
   * Returns a JSON-safe representation.
   *
   * @param string $index_id
   *   The index, for the findings' repair commands.
   *
   * @return array<string, mixed>
   *   The facts as plain data.
   */
  public function export(string $index_id): array {
    return [
      'available' => $this->available,
      'error' => $this->error,
      'visible' => $this->visible,
      'current' => $this->current,
      'site_hash' => $this->siteHash,
      'filters_by_site_hash' => $this->filtersBySiteHash,
      'site_hashes' => $this->siteHashes,
      'collection_total' => $this->collectionTotal,
      'other_indexes' => $this->otherIndexes,
      'endpoint' => $this->endpoint,
      'last_write' => $this->lastWrite,
      'extra' => $this->extra,
    ];
  }

}
