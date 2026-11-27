<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Check;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\search_api\Datasource\DatasourceInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Plugin\search_api\datasource\ContentEntity;

/**
 * Counts how many items an index's datasources should contribute.
 *
 * The tracker can drift from the content it is meant to describe (a database
 * restored without its tracking rows, content imported with tracking off).
 * This counts the content itself, one item per enabled translation of each
 * entity in an indexed bundle, which is what Search API's entity datasource
 * tracks, using one aggregate query per datasource instead of loading
 * anything. Datasources that are not content entities return NULL.
 *
 * @see \Drupal\search_api\Plugin\search_api\datasource\ContentEntity::getPartialItemIds()
 */
class ContentCounter {

  /**
   * The alias of the aggregated count in result rows.
   */
  protected const COUNT_ALIAS = 'item_count';

  /**
   * Constructs a ContentCounter.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LanguageManagerInterface $languageManager,
  ) {}

  /**
   * Counts expected items per datasource.
   *
   * @return array{total: int|null, datasources: array<string, int|null>}
   *   Per-datasource counts (NULL where unknown) and their sum, which is NULL
   *   if any datasource could not be counted.
   */
  public function count(IndexInterface $index): array {
    $datasources = [];
    foreach ($index->getDatasources() as $datasource_id => $datasource) {
      try {
        $datasources[$datasource_id] = $this->countDatasource($datasource);
      }
      catch (\Throwable) {
        $datasources[$datasource_id] = NULL;
      }
    }
    $total = in_array(NULL, $datasources, TRUE) || !$datasources ? NULL : array_sum($datasources);
    return ['total' => $total, 'datasources' => $datasources];
  }

  /**
   * Counts one datasource's items, or NULL when it is not countable.
   */
  protected function countDatasource(DatasourceInterface $datasource): ?int {
    if (!$datasource instanceof ContentEntity) {
      return NULL;
    }
    $entity_type_id = $datasource->getEntityTypeId();
    if ($entity_type_id === NULL) {
      return NULL;
    }
    $entity_type = $this->entityTypeManager->getDefinition($entity_type_id);
    $storage = $this->entityTypeManager->getStorage($entity_type_id);
    $id_key = $entity_type->getKey('id');
    if (!$id_key) {
      return NULL;
    }

    $query = $storage->getAggregateQuery()->accessCheck(FALSE);
    $bundle_key = $entity_type->getKey('bundle');
    if ($bundle_key) {
      $bundles = array_keys($datasource->getBundles());
      if (!$bundles) {
        return 0;
      }
      $query->condition($bundle_key, $bundles, 'IN');
    }

    $langcode_key = $entity_type->getKey('langcode');
    if (!$langcode_key) {
      $query->aggregate($id_key, 'COUNT');
      $rows = $query->execute();
      $row = is_array($rows) ? reset($rows) : FALSE;
      return is_array($row) ? (int) reset($row) : 0;
    }

    // Grouping by language counts translations, one row per language,
    // exactly like the datasource's one item per translation.
    $enabled = $this->enabledLanguages($datasource, $entity_type);
    $query->groupBy($langcode_key);
    // Passed by reference, so a variable; rows are read by the constant.
    $alias = self::COUNT_ALIAS;
    $query->aggregate($id_key, 'COUNT', NULL, $alias);
    $total = 0;
    foreach ((array) $query->execute() as $row) {
      $langcode = is_array($row) ? ($row[$langcode_key] ?? NULL) : NULL;
      if (is_string($langcode) && isset($enabled[$langcode])) {
        $total += (int) ($row[self::COUNT_ALIAS] ?? 0);
      }
    }
    return $total;
  }

  /**
   * Returns the languages the datasource indexes, keyed by language code.
   *
   * Mirrors ContentEntity::getLanguages(), which is protected: translatable
   * entity types honor the datasource's language selection and always keep
   * "not specified" and "not applicable"; others index every language.
   *
   * @return array<string, true>
   *   Enabled language codes.
   */
  protected function enabledLanguages(ContentEntity $datasource, EntityTypeInterface $entity_type): array {
    $all = array_keys($this->languageManager->getLanguages(LanguageInterface::STATE_ALL));
    if (!$entity_type->isTranslatable()) {
      return array_fill_keys($all, TRUE);
    }
    $settings = $datasource->getConfiguration()['languages'] ?? [];
    $selected = array_values((array) ($settings['selected'] ?? []));
    if (!empty($settings['default'])) {
      $enabled = array_diff($all, $selected);
    }
    else {
      $enabled = array_intersect($all, $selected);
      $enabled[] = LanguageInterface::LANGCODE_NOT_SPECIFIED;
      $enabled[] = LanguageInterface::LANGCODE_NOT_APPLICABLE;
    }
    return array_fill_keys($enabled, TRUE);
  }

}
