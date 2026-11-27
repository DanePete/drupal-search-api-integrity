<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Repair;

/**
 * Thrown when a repair is refused or cannot be carried out.
 *
 * The message is plain text meant for the person who asked for the repair.
 */
class RepairException extends \RuntimeException {

}
