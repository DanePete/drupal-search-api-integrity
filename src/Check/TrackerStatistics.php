<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Check;

use Drupal\Core\Database\Query\SelectInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Tracker\TrackerPluginBase;
use Drupal\search_api_integrity\Inspector\ScanPage;
use Drupal\search_api_integrity\Report\TrackerFacts;

/**
 * Reads Search API's tracker, the source of "100% indexed".
 *
 * Totals come from the tracker plugin API, so any tracker works. Sampling,
 * scanning and the oldest waiting change need the search_api_item table that
 * every tracker extending TrackerPluginBase uses (Search API's "default" and
 * Search API Solr's "index_parallel"); for other trackers those parts are
 * skipped rather than guessed.
 */
class TrackerStatistics {

  /**
   * Collects tracker totals for an index, or NULL without a usable tracker.
   *
   * For trackers on the search_api_item table, one grouped query replaces
   * the five separate counts the tracker API would run (they dominate the
   * cost of a check at 100,000 items); other trackers go through the API.
   */
  public function collect(IndexInterface $index): ?TrackerFacts {
    $tracker = $index->getTrackerInstanceIfAvailable();
    if (!$tracker) {
      return NULL;
    }
    $datasources = array_fill_keys($index->getDatasourceIds(), ['total' => 0, 'indexed' => 0]);
    $oldest = NULL;
    $select = $this->select($index);
    if ($select) {
      $select->addField('sai', 'datasource');
      $select->addField('sai', 'status');
      $select->addExpression('COUNT(*)', 'items');
      $select->addExpression('MIN([sai].[changed])', 'oldest');
      $select->groupBy('sai.datasource');
      $select->groupBy('sai.status');
      foreach ($select->execute()?->fetchAll() ?? [] as $row) {
        $datasource = (string) $row->datasource;
        $datasources[$datasource] ??= ['total' => 0, 'indexed' => 0];
        $datasources[$datasource]['total'] += (int) $row->items;
        if ((int) $row->status === TrackerPluginBase::STATUS_INDEXED) {
          $datasources[$datasource]['indexed'] += (int) $row->items;
        }
        elseif (is_numeric($row->oldest)) {
          $oldest = $oldest === NULL ? (int) $row->oldest : min($oldest, (int) $row->oldest);
        }
      }
      $total = array_sum(array_column($datasources, 'total'));
      $indexed = array_sum(array_column($datasources, 'indexed'));
      return new TrackerFacts(
        total: $total,
        indexed: $indexed,
        remaining: $total - $indexed,
        oldestRemaining: $oldest,
        datasources: $datasources,
      );
    }
    foreach (array_keys($datasources) as $datasource_id) {
      $datasources[$datasource_id] = [
        'total' => (int) $tracker->getTotalItemsCount($datasource_id),
        'indexed' => (int) $tracker->getIndexedItemsCount($datasource_id),
      ];
    }
    return new TrackerFacts(
      total: (int) $tracker->getTotalItemsCount(),
      indexed: (int) $tracker->getIndexedItemsCount(),
      remaining: (int) $tracker->getRemainingItemsCount(),
      datasources: $datasources,
    );
  }

  /**
   * Whether the tracker's table can be read directly.
   */
  public function isReadable(IndexInterface $index): bool {
    return $index->getTrackerInstanceIfAvailable() instanceof TrackerPluginBase;
  }

  /**
   * Returns a random sample of item IDs the tracker marks as indexed.
   *
   * @return list<string>|null
   *   Item IDs, or NULL when the tracker table cannot be read.
   */
  public function sampleIndexed(IndexInterface $index, int $limit): ?array {
    $select = $this->select($index);
    if (!$select) {
      return NULL;
    }
    $select->addField('sai', 'item_id');
    $select->condition('sai.status', TrackerPluginBase::STATUS_INDEXED);
    $select->orderRandom();
    $select->range(0, max(0, $limit));
    return array_values(array_map('strval', $select->execute()?->fetchCol() ?? []));
  }

  /**
   * Returns which of the given item IDs the tracker knows, in any state.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param list<string> $item_ids
   *   Item IDs.
   *
   * @return list<string>|null
   *   The tracked subset, or NULL when the tracker table cannot be read.
   */
  public function filterTracked(IndexInterface $index, array $item_ids): ?array {
    if (!$this->isReadable($index)) {
      return NULL;
    }
    $tracked = [];
    foreach (array_chunk(array_values($item_ids), 500) as $chunk) {
      $select = $this->select($index);
      assert($select !== NULL);
      $select->addField('sai', 'item_id');
      $select->condition('sai.item_id', $chunk, 'IN');
      foreach ($select->execute()?->fetchCol() ?? [] as $id) {
        $tracked[] = (string) $id;
      }
    }
    return array_values(array_intersect($item_ids, $tracked));
  }

  /**
   * Returns when the tracker last heard of a change to each item.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param list<string> $item_ids
   *   Item IDs.
   *
   * @return array<string, int>|null
   *   Unix timestamps keyed by item ID, for the tracked items among them, or
   *   NULL when the tracker table cannot be read.
   */
  public function changedTimes(IndexInterface $index, array $item_ids): ?array {
    if (!$this->isReadable($index)) {
      return NULL;
    }
    $times = [];
    foreach (array_chunk(array_values($item_ids), 500) as $chunk) {
      $select = $this->select($index);
      assert($select !== NULL);
      $select->fields('sai', ['item_id', 'changed']);
      $select->condition('sai.item_id', $chunk, 'IN');
      foreach ($select->execute()?->fetchAllKeyed() ?? [] as $id => $changed) {
        $times[(string) $id] = (int) $changed;
      }
    }
    return $times;
  }

  /**
   * Reads one page of the item IDs marked as indexed, ordered by ID.
   */
  public function scanIndexed(IndexInterface $index, ?string $cursor, int $limit): ScanPage {
    $select = $this->select($index);
    if (!$select) {
      return new ScanPage([], NULL);
    }
    $select->addField('sai', 'item_id');
    $select->condition('sai.status', TrackerPluginBase::STATUS_INDEXED);
    if ($cursor !== NULL && $cursor !== '') {
      $select->condition('sai.item_id', $cursor, '>');
    }
    $select->orderBy('sai.item_id');
    $select->range(0, $limit);
    $ids = array_values(array_map('strval', $select->execute()?->fetchCol() ?? []));
    return new ScanPage($ids, count($ids) < $limit ? NULL : (string) end($ids));
  }

  /**
   * Builds a select on the tracker table for one index.
   */
  protected function select(IndexInterface $index): ?SelectInterface {
    $tracker = $index->getTrackerInstanceIfAvailable();
    if (!$tracker instanceof TrackerPluginBase) {
      return NULL;
    }
    return $tracker->getDatabaseConnection()
      ->select('search_api_item', 'sai')
      ->condition('sai.index_id', $index->id());
  }

}
