<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Repair;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\IndexInterface;

/**
 * Batch API callbacks for the page-based repairs.
 *
 * Batch operations are serialized and run in later requests, so they carry
 * only the index ID and repair name and fetch services when they run.
 */
final class RepairBatch {

  /**
   * Creates the batch for a page-based repair.
   */
  public static function create(IndexInterface $index, RepairType $repair): BatchBuilder {
    $title = match ($repair) {
      RepairType::DeleteOrphans => new TranslatableMarkup('Deleting orphaned documents of %index', ['%index' => (string) $index->label()]),
      default => new TranslatableMarkup('Queueing missing items of %index', ['%index' => (string) $index->label()]),
    };
    return (new BatchBuilder())
      ->setTitle($title)
      ->setInitMessage(new TranslatableMarkup('Starting…'))
      ->setProgressMessage('')
      ->setErrorMessage(new TranslatableMarkup('The repair stopped with an error. It is safe to run it again.'))
      ->addOperation([self::class, 'process'], [(string) $index->id(), $repair->value])
      ->setFinishCallback([self::class, 'finished']);
  }

  /**
   * Processes one page.
   *
   * @param string $index_id
   *   The index ID.
   * @param string $repair
   *   The RepairType value.
   * @param array<string, mixed>|\ArrayAccess<string, mixed> $context
   *   The batch context.
   */
  public static function process(string $index_id, string $repair, array|\ArrayAccess &$context): void {
    $type = RepairType::from($repair);
    $index = \Drupal::entityTypeManager()->getStorage('search_api_index')->load($index_id);
    if (!$index instanceof IndexInterface) {
      $context['results']['error'] = (string) new TranslatableMarkup('The index no longer exists.');
      $context['finished'] = 1;
      return;
    }
    /** @var \Drupal\search_api_integrity\Repair\RepairManager $manager */
    $manager = \Drupal::service(RepairManager::class);

    if (!isset($context['sandbox']['started'])) {
      // The token ties every request of this batch to one scan claim, so a
      // second operator's batch (or a Drush run) is refused meanwhile.
      $context['sandbox'] = [
        'started' => TRUE,
        'cursor' => NULL,
        'checked' => 0,
        'affected' => 0,
        'token' => bin2hex(random_bytes(8)),
      ];
      $context['results'] = ['index' => $index_id, 'repair' => $repair, 'checked' => 0, 'affected' => 0];
    }

    try {
      $result = $type === RepairType::DeleteOrphans
        ? $manager->deleteOrphansPage($index, $context['sandbox']['cursor'], FALSE, $context['sandbox']['token'])
        : $manager->requeueMissingPage($index, $context['sandbox']['cursor'], FALSE, $context['sandbox']['token']);
    }
    catch (RepairException $e) {
      $manager->releaseScan($index, $context['sandbox']['token']);
      $context['results']['error'] = $e->getMessage();
      $context['finished'] = 1;
      return;
    }

    $context['sandbox']['checked'] += $result['checked'];
    $context['sandbox']['affected'] += $result['affected'];
    $context['sandbox']['cursor'] = $result['cursor'];
    $context['results']['checked'] = $context['sandbox']['checked'];
    $context['results']['affected'] = $context['sandbox']['affected'];
    $context['message'] = new TranslatableMarkup('Checked @checked so far; @affected affected.', [
      '@checked' => $context['sandbox']['checked'],
      '@affected' => $context['sandbox']['affected'],
    ]);

    if ($result['cursor'] === NULL) {
      $manager->releaseScan($index, $context['sandbox']['token']);
      $manager->finishScan($index, $type, $context['sandbox']['checked'], $context['sandbox']['affected']);
      $context['finished'] = 1;
    }
    else {
      // The total is unknown up front; approach 1 without reaching it.
      $context['finished'] = min(0.95, $context['sandbox']['checked'] / ($context['sandbox']['checked'] + RepairManager::PAGE_SIZE * 5));
    }
  }

  /**
   * Reports the outcome.
   *
   * @param bool $success
   *   Whether the batch completed.
   * @param array<string, mixed> $results
   *   The results collected by process().
   * @param array<mixed> $operations
   *   Unprocessed operations, if any.
   */
  public static function finished(bool $success, array $results, array $operations): void {
    $messenger = \Drupal::messenger();
    if (!$success) {
      $messenger->addError(new TranslatableMarkup('The repair stopped before it finished. It is safe to run it again.'));
      return;
    }
    if (!empty($results['error'])) {
      $messenger->addError((string) $results['error']);
      return;
    }
    $checked = (int) ($results['checked'] ?? 0);
    $affected = (int) ($results['affected'] ?? 0);
    if (($results['repair'] ?? '') === RepairType::DeleteOrphans->value) {
      $messenger->addStatus(new PluralTranslatableMarkup($affected, 'Deleted 1 orphaned document (@checked checked).', 'Deleted @count orphaned documents (@checked checked).', ['@checked' => $checked]));
    }
    else {
      $messenger->addStatus(new PluralTranslatableMarkup($affected, 'Queued 1 missing item for indexing (@checked indexed items checked). It is indexed on the next cron run, or now with "Index now" on the index page.', 'Queued @count missing items for indexing (@checked indexed items checked). They are indexed on the next cron run, or now with "Index now" on the index page.', ['@checked' => $checked]));
    }
  }

}
