<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Inspector;

use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\search_api\Backend\BackendInterface;
use Drupal\search_api\IndexInterface;

/**
 * Reads what a search backend really holds for an index.
 *
 * Every method except the two delete methods must be read-only: checks run
 * from cron and the status report and must never change search results.
 * Methods may throw \Drupal\search_api\SearchApiException (or any exception)
 * when the backend cannot be reached; the checker reports that as an error.
 */
interface InspectorInterface extends PluginInspectionInterface {

  /**
   * Whether this inspector understands the given backend.
   */
  public function applies(BackendInterface $backend): bool;

  /**
   * Reads counts and backend-specific facts for an index.
   */
  public function inspect(IndexInterface $index): BackendFacts;

  /**
   * Returns a random sample of item IDs the backend holds for this site.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param int $limit
   *   The maximum number of IDs to return.
   *
   * @return list<string>
   *   Search API item IDs.
   */
  public function sampleItemIds(IndexInterface $index, int $limit): array;

  /**
   * Returns which of the given items the backend holds for this site.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param list<string> $item_ids
   *   Search API item IDs to look for.
   *
   * @return list<string>
   *   The subset of $item_ids the backend holds.
   */
  public function filterPresent(IndexInterface $index, array $item_ids): array;

  /**
   * Reads one page of the item IDs the backend holds, for full scans.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param string|null $cursor
   *   NULL for the first page, then the previous page's next cursor.
   * @param int $limit
   *   The page size.
   */
  public function scanItemIds(IndexInterface $index, ?string $cursor, int $limit): ScanPage;

  /**
   * Returns the cursor to continue a scan after deleting some of a page.
   *
   * Offset-based scans must step back by the number of deleted documents or
   * they would skip that many; key-based scans just continue.
   *
   * @param \Drupal\search_api_integrity\Inspector\ScanPage $page
   *   The page that was scanned.
   * @param string|null $cursor
   *   The cursor the page was read from.
   * @param int $deleted
   *   How many of the page's items were deleted.
   */
  public function continueAfterDelete(ScanPage $page, ?string $cursor, int $deleted): ?string;

  /**
   * Deletes this site's documents for the given items.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param list<string> $item_ids
   *   Search API item IDs.
   */
  public function deleteItemIds(IndexInterface $index, array $item_ids): void;

  /**
   * Returns when the backend wrote this site's documents for some items.
   *
   * Used to find documents older than the content they describe. Backends
   * that keep no write time return NULL.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param list<string> $item_ids
   *   Search API item IDs the backend holds.
   *
   * @return array<string, int>|null
   *   Unix times keyed by item ID, or NULL when not supported.
   */
  public function indexedTimes(IndexInterface $index, array $item_ids): ?array;

  /**
   * Whether the backend partitions documents by site hash.
   */
  public function supportsSiteHashes(): bool;

  /**
   * Deletes this index's documents written under one other site hash.
   *
   * Must be scoped to the index and the hash; never a delete-everything.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param string $hash
   *   The stale site hash. Callers have checked it is not the current one.
   *
   * @return int
   *   How many documents were deleted, verified by counting afterwards.
   *
   * @throws \LogicException
   *   When the backend has no site hashes.
   */
  public function deleteSiteHash(IndexInterface $index, string $hash): int;

}
