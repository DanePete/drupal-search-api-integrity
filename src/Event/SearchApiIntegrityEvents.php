<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Event;

/**
 * Event names dispatched by Search API Integrity.
 */
final class SearchApiIntegrityEvents {

  /**
   * After an index has been checked, before its report is stored.
   *
   * @see \Drupal\search_api_integrity\Event\IndexCheckedEvent
   */
  public const INDEX_CHECKED = 'search_api_integrity.index_checked';

  /**
   * After a repair changed an index's backend or tracker.
   *
   * @see \Drupal\search_api_integrity\Event\RepairPerformedEvent
   */
  public const REPAIR_PERFORMED = 'search_api_integrity.repair_performed';

}
