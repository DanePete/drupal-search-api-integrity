<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Check;

use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Utility\FieldsHelperInterface;
use Drupal\search_api\Utility\Utility;
use Drupal\search_api_integrity\Inspector\InspectorInterface;
use Drupal\search_api_integrity\Report\ItemSample;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Checks random samples of items against the backend and the content.
 *
 * Two directions:
 * - "missing": items the tracker marks as indexed but the backend lacks.
 *   Items the index's processors would reject (an unpublished node, an
 *   excluded bundle) are tracked as indexed without ever reaching the
 *   backend; they are counted as "rejected", not missing. Search API's own
 *   status page gave up on such warnings because it could not tell the two
 *   apart.
 * - "orphans": backend documents whose item can no longer be loaded (the
 *   entity or translation was deleted, or its datasource removed), and
 *   documents whose item exists but is not tracked.
 *
 * Items are loaded through the datasources directly, never through
 * Index::loadItemsMultiple(), which removes unloadable items from tracking
 * and from the server as a side effect.
 */
class ItemSampler {

  /**
   * How many example IDs to keep per outcome for drill-down.
   */
  protected const EXAMPLES = 10;

  /**
   * Seconds a change may postdate its document before it counts as outdated.
   *
   * Absorbs clock differences between the web servers that save content and
   * the ones that index it.
   */
  public const OUTDATED_GRACE = 60;

  /**
   * Constructs an ItemSampler.
   */
  public function __construct(
    protected TrackerStatistics $trackerStatistics,
    protected FieldsHelperInterface $fieldsHelper,
    #[Autowire(service: 'entity.memory_cache')]
    protected MemoryCacheInterface $memoryCache,
  ) {}

  /**
   * Samples indexed items and looks for them in the backend.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param \Drupal\search_api_integrity\Inspector\InspectorInterface $inspector
   *   The backend's inspector.
   * @param int $population
   *   How many items the tracker marks as indexed.
   * @param int $size
   *   The sample size.
   *
   * @return \Drupal\search_api_integrity\Report\ItemSample|null
   *   Outcomes "missing", "rejected" and "gone" (tracked, but the item no
   *   longer loads); NULL when the tracker cannot be sampled.
   */
  public function sampleMissing(IndexInterface $index, InspectorInterface $inspector, int $population, int $size): ?ItemSample {
    $ids = $this->trackerStatistics->sampleIndexed($index, $size);
    if ($ids === NULL) {
      return NULL;
    }
    $present = $inspector->filterPresent($index, $ids);
    $absent = array_values(array_diff($ids, $present));
    [$loaded, $gone] = $this->load($index, $absent);
    $rejected = $this->rejected($index, $loaded);
    $missing = array_values(array_diff(array_keys($loaded), $rejected));
    $outdated = $this->outdated($index, $inspector, $present);
    $counts = [
      'missing' => count($missing),
      'rejected' => count($rejected),
      'gone' => count($gone),
    ];
    $examples = [
      'missing' => array_slice($missing, 0, static::EXAMPLES),
      'rejected' => array_slice($rejected, 0, static::EXAMPLES),
      'gone' => array_slice($gone, 0, static::EXAMPLES),
    ];
    if ($outdated !== NULL) {
      $counts['outdated'] = count($outdated);
      $examples['outdated'] = array_slice($outdated, 0, static::EXAMPLES);
    }
    return new ItemSample(
      population: $population,
      sampled: count($ids),
      counts: $counts,
      examples: $examples,
    );
  }

  /**
   * Samples backend documents and checks their items still exist.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param \Drupal\search_api_integrity\Inspector\InspectorInterface $inspector
   *   The backend's inspector.
   * @param int $population
   *   How many documents the backend holds for this site.
   * @param int $size
   *   The sample size.
   *
   * @return \Drupal\search_api_integrity\Report\ItemSample
   *   Outcomes "orphaned" (item gone), "untracked" (item exists, tracker
   *   does not know it) and "unavailable" (the datasource cannot be loaded
   *   right now, so nothing can be said about the item).
   */
  public function sampleOrphans(IndexInterface $index, InspectorInterface $inspector, int $population, int $size): ItemSample {
    $ids = $inspector->sampleItemIds($index, $size);
    [$loaded, $orphaned, $unavailable] = $this->load($index, $ids);
    $untracked = [];
    $tracked = $this->trackerStatistics->filterTracked($index, array_keys($loaded));
    if ($tracked !== NULL) {
      $untracked = array_values(array_diff(array_keys($loaded), $tracked));
    }
    return new ItemSample(
      population: $population,
      sampled: count($ids),
      counts: [
        'orphaned' => count($orphaned),
        'untracked' => count($untracked),
        'unavailable' => count($unavailable),
      ],
      examples: [
        'orphaned' => array_slice($orphaned, 0, static::EXAMPLES),
        'untracked' => array_slice($untracked, 0, static::EXAMPLES),
        'unavailable' => array_slice($unavailable, 0, static::EXAMPLES),
      ],
    );
  }

  /**
   * Returns the item IDs that can no longer be loaded.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param list<string> $item_ids
   *   Item IDs.
   *
   * @return list<string>
   *   The IDs whose item is gone.
   */
  public function findUnloadable(IndexInterface $index, array $item_ids): array {
    return $this->load($index, $item_ids)[1];
  }

  /**
   * Returns the item IDs whose datasource cannot be loaded at the moment.
   *
   * These are not orphans: the index is still configured with the
   * datasource, so the module providing it may only be switched off.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param list<string> $item_ids
   *   Item IDs.
   *
   * @return list<string>
   *   The IDs that cannot be judged.
   */
  public function findUnavailable(IndexInterface $index, array $item_ids): array {
    return $this->load($index, $item_ids)[2];
  }

  /**
   * Returns present items whose content changed after they were indexed.
   *
   * The tracker marks an item as changed whenever its entity is saved
   * through the API, so an item the tracker calls indexed but whose entity
   * changed after its document was written slipped past tracking (a direct
   * database update, an import with hooks off). Only entities that record a
   * change time, on backends that record a write time, can be judged.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param \Drupal\search_api_integrity\Inspector\InspectorInterface $inspector
   *   The backend's inspector.
   * @param list<string> $present
   *   Sampled item IDs the backend holds.
   *
   * @return list<string>|null
   *   The outdated item IDs, or NULL when the backend keeps no write times.
   */
  protected function outdated(IndexInterface $index, InspectorInterface $inspector, array $present): ?array {
    $times = $inspector->indexedTimes($index, $present);
    if ($times === NULL) {
      return NULL;
    }
    // A backend may stamp a document with the time its indexing run started
    // (Search API Solr uses the request time), so content edited while a
    // long Drush or cron run was going looks newer than its document. The
    // tracker heard of that edit, though: only a change newer than both was
    // made behind Drupal's back.
    $tracked = $this->trackerStatistics->changedTimes($index, array_keys($times)) ?? [];
    $outdated = [];
    [$loaded] = $this->load($index, array_keys($times));
    foreach ($loaded as $item_id => $object) {
      $entity = $object->getValue();
      $reference = max($times[$item_id], $tracked[$item_id] ?? 0);
      if ($entity instanceof EntityChangedInterface && $entity->getChangedTime() > $reference + static::OUTDATED_GRACE) {
        $outdated[] = (string) $item_id;
      }
    }
    return $outdated;
  }

  /**
   * Loads items through their datasources, without side effects.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param list<string> $item_ids
   *   Combined item IDs.
   *
   * @return array{0: array<string, \Drupal\Core\TypedData\ComplexDataInterface>, 1: list<string>, 2: list<string>}
   *   The loaded objects keyed by item ID, the IDs whose item is gone, and
   *   the IDs of a datasource the index is configured with but cannot load.
   */
  protected function load(IndexInterface $index, array $item_ids): array {
    $by_datasource = [];
    foreach ($item_ids as $item_id) {
      [$datasource_id, $raw_id] = Utility::splitCombinedId($item_id);
      $by_datasource[(string) $datasource_id][(string) $raw_id] = $item_id;
    }
    $loaded = [];
    $gone = [];
    $unavailable = [];
    $configured = array_map('strval', array_keys((array) $index->get('datasource_settings')));
    foreach ($by_datasource as $datasource_id => $raw_ids) {
      $datasource = $index->getDatasourceIfAvailable((string) $datasource_id);
      if (!$datasource) {
        if (in_array((string) $datasource_id, $configured, TRUE)) {
          // Still configured, only not loadable (its module is off): an
          // outage, not a deletion. Treating it as gone would delete every
          // document of the datasource.
          array_push($unavailable, ...array_values($raw_ids));
        }
        else {
          // A document of a datasource the index no longer has can never be
          // updated or deleted through normal indexing again.
          array_push($gone, ...array_values($raw_ids));
        }
        continue;
      }
      foreach (array_chunk(array_keys($raw_ids), 100) as $chunk) {
        $chunk = array_map('strval', $chunk);
        $objects = $datasource->loadMultiple($chunk);
        foreach ($chunk as $raw_id) {
          if (isset($objects[$raw_id])) {
            $loaded[$raw_ids[$raw_id]] = $objects[$raw_id];
          }
          else {
            $gone[] = $raw_ids[$raw_id];
          }
        }
        // Keep memory flat on large scans.
        $this->memoryCache->deleteAll();
      }
    }
    return [$loaded, $gone, $unavailable];
  }

  /**
   * Returns the items the index's processors would reject at indexing time.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param array<string, \Drupal\Core\TypedData\ComplexDataInterface> $objects
   *   Loaded objects keyed by item ID.
   *
   * @return list<string>
   *   The rejected item IDs.
   */
  protected function rejected(IndexInterface $index, array $objects): array {
    if (!$objects) {
      return [];
    }
    $items = [];
    foreach ($objects as $item_id => $object) {
      $items[$item_id] = $this->fieldsHelper->createItemFromObject($index, $object, $item_id);
    }
    $kept = $items;
    $index->alterIndexedItems($kept);
    return array_values(array_map('strval', array_diff(array_keys($items), array_keys($kept))));
  }

}
