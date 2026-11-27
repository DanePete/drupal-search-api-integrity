<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Report;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api_integrity\Repair\RepairType;

/**
 * One problem (or reassurance) found while checking an index.
 *
 * The message is a TranslatableMarkup created from a string literal where the
 * finding is raised, so the string is extractable for localize.drupal.org and
 * survives serialization into the report store untranslated.
 */
final class Finding {

  /**
   * Constructs a Finding.
   *
   * @param string $code
   *   A stable machine name, e.g. "stale_hash". Scripts match on it.
   * @param \Drupal\search_api_integrity\Report\Severity $severity
   *   How serious it is.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $message
   *   One sentence an administrator can act on.
   * @param array<string, mixed> $details
   *   Structured, JSON-safe data behind the message (counts, hashes, samples).
   * @param \Drupal\search_api_integrity\Repair\RepairType|null $repair
   *   The repair that addresses it, if any.
   * @param array<string, string> $repairArguments
   *   Arguments for the repair, such as the site hash.
   */
  public function __construct(
    public readonly string $code,
    public readonly Severity $severity,
    public readonly TranslatableMarkup $message,
    public readonly array $details = [],
    public readonly ?RepairType $repair = NULL,
    public readonly array $repairArguments = [],
  ) {}

  /**
   * Returns a JSON-safe representation for Drush and the event API.
   *
   * @param string $index_id
   *   The index the finding belongs to, used to build the repair command.
   *
   * @return array<string, mixed>
   *   The finding as plain data.
   */
  public function export(string $index_id): array {
    $data = [
      'code' => $this->code,
      'severity' => $this->severity->machineName(),
      'message' => strip_tags((string) $this->message),
      'details' => $this->details,
      'repair' => NULL,
    ];
    if ($this->repair) {
      $data['repair'] = [
        'id' => $this->repair->value,
        'arguments' => $this->repairArguments,
        'destructive' => $this->repair->isDestructive(),
        'command' => $this->repair->drushCommand($index_id, $this->repairArguments),
      ];
    }
    return $data;
  }

}
