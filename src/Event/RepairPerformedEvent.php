<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Repair\RepairType;

/**
 * Dispatched after a repair changed an index's backend or tracker.
 *
 * Useful for audit trails and for clearing caches a site keeps outside the
 * "search_api_list:INDEX" cache tag this module already invalidates.
 *
 * @see \Drupal\search_api_integrity\Event\SearchApiIntegrityEvents::REPAIR_PERFORMED
 */
class RepairPerformedEvent extends Event {

  /**
   * Constructs a RepairPerformedEvent.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The repaired index.
   * @param \Drupal\search_api_integrity\Repair\RepairType $repair
   *   The repair.
   * @param int $affected
   *   Documents deleted or items queued.
   * @param array<string, string> $arguments
   *   Repair arguments, such as the site hash.
   */
  public function __construct(
    public readonly IndexInterface $index,
    public readonly RepairType $repair,
    public readonly int $affected,
    public readonly array $arguments = [],
  ) {}

}
