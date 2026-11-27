<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Repair;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The repairs a finding can point to.
 *
 * The string values double as route parameters and Drush arguments, so they
 * must never change once released.
 */
enum RepairType: string {

  // Delete the documents of one stale site hash, for one index only.
  case DeleteHash = 'delete-hash';

  // Mark every tracked item for reindexing.
  case Reindex = 'reindex';

  // Re-queue only the tracked items the backend does not hold.
  case RequeueMissing = 'requeue-missing';

  // Delete backend documents whose items no longer exist.
  case DeleteOrphans = 'delete-orphans';

  // Search API's own tracker rebuild; this module only links to it.
  case RebuildTracker = 'rebuild-tracker';

  /**
   * A short label for buttons and confirm forms.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::DeleteHash => new TranslatableMarkup('Delete stale documents'),
      self::Reindex => new TranslatableMarkup('Queue everything for reindexing'),
      self::RequeueMissing => new TranslatableMarkup('Queue missing items'),
      self::DeleteOrphans => new TranslatableMarkup('Delete orphaned documents'),
      self::RebuildTracker => new TranslatableMarkup('Rebuild tracking information'),
    };
  }

  /**
   * Whether the repair deletes documents from the backend.
   *
   * Destructive repairs are never run by the "auto" Drush mode.
   */
  public function isDestructive(): bool {
    return match ($this) {
      self::DeleteHash, self::DeleteOrphans => TRUE,
      default => FALSE,
    };
  }

  /**
   * Whether this module performs the repair, rather than Search API.
   */
  public function isOwn(): bool {
    return $this !== self::RebuildTracker;
  }

  /**
   * The Drush command line that performs this repair.
   *
   * @param string $index_id
   *   The search index ID.
   * @param array<string, string> $arguments
   *   Repair arguments, such as the site hash.
   */
  public function drushCommand(string $index_id, array $arguments = []): string {
    if ($this === self::RebuildTracker) {
      return 'drush search-api:rebuild-tracker ' . escapeshellarg($index_id);
    }
    $command = 'drush search-api-integrity:repair ' . escapeshellarg($index_id) . ' ' . $this->value;
    if ($this === self::DeleteHash && isset($arguments['hash'])) {
      $command .= ' --hash=' . escapeshellarg($arguments['hash']);
    }
    return $command;
  }

}
