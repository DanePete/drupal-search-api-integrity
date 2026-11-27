<?php

/**
 * @file
 * Hooks and events provided by the Search API Integrity module.
 */

declare(strict_types=1);

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the integrity inspector plugin definitions.
 *
 * Inspectors read the truth out of a search backend. The most specific one
 * whose applies() accepts an index's backend is used; raise a definition's
 * "weight" to prefer it, or replace its "class" to change how a backend is
 * inspected.
 *
 * To support a new backend, prefer adding an inspector plugin instead: a
 * class in src/Plugin/search_api_integrity/inspector of your module with the
 * \Drupal\search_api_integrity\Attribute\IntegrityInspector attribute,
 * usually extending
 * \Drupal\search_api_integrity\Plugin\search_api_integrity\inspector\GenericInspector.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   Inspector definitions, keyed by plugin ID.
 */
function hook_search_api_integrity_inspector_info_alter(array &$definitions): void {
  // Check an Elasticsearch-like backend with a custom inspector first.
  if (isset($definitions['acme_elastic'])) {
    $definitions['acme_elastic']['weight'] = 50;
  }
}

/**
 * @} End of "addtogroup hooks".
 */

/**
 * Events.
 *
 * Search API Integrity dispatches two events; subscribe to them with an
 * ordinary event subscriber service.
 *
 * - \Drupal\search_api_integrity\Event\SearchApiIntegrityEvents::INDEX_CHECKED
 *   ('search_api_integrity.index_checked', an IndexCheckedEvent): after an
 *   index was checked, before the report is stored, logged or printed. Add
 *   findings, remove ones a site accepts, or forward problems to alerting:
 *   @code
 *   public function onIndexChecked(IndexCheckedEvent $event): void {
 *     if ($event->getIndex()->id() === 'archive') {
 *       // The archive is rebuilt weekly; missing items are expected.
 *       $event->removeFinding('items_missing');
 *     }
 *   }
 *   @endcode
 * - SearchApiIntegrityEvents::REPAIR_PERFORMED
 *   ('search_api_integrity.repair_performed', a RepairPerformedEvent): after
 *   a repair changed a backend or tracker, with the number of documents
 *   deleted or items queued.
 */
