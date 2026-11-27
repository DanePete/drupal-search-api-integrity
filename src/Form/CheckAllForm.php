<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Form;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\IndexInterface;

/**
 * A button that checks every index now, one batch step per index.
 *
 * One step per index keeps a slow or unreachable backend from pushing the
 * whole request past PHP's time limit.
 */
class CheckAllForm extends FormBase {

  /**
   * Constructs a CheckAllForm.
   *
   * Services are protected, not readonly: forms are serialized when cached.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'search_api_integrity_check_all';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Check all indexes now'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $ids = $this->entityTypeManager->getStorage('search_api_index')->getQuery()->accessCheck(FALSE)->sort('id')->execute();
    if (!$ids) {
      $this->messenger()->addStatus($this->t('There are no search indexes to check.'));
      return;
    }
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Checking search indexes'))
      ->setFinishCallback([static::class, 'finished']);
    foreach ($ids as $id) {
      $batch->addOperation([static::class, 'process'], [(string) $id]);
    }
    batch_set($batch->toArray());
  }

  /**
   * Checks one index.
   *
   * @param string $index_id
   *   The index ID.
   * @param array<string, mixed>|\ArrayAccess<string, mixed> $context
   *   The batch context.
   */
  public static function process(string $index_id, array|\ArrayAccess &$context): void {
    $index = \Drupal::entityTypeManager()->getStorage('search_api_index')->load($index_id);
    if ($index instanceof IndexInterface) {
      $report = \Drupal::service('search_api_integrity.checker')->checkAndStore($index);
      $context['results'][$index_id] = $report->severity()->machineName();
      $context['message'] = new TranslatableMarkup('Checked %index.', ['%index' => (string) $index->label()]);
    }
  }

  /**
   * Summarizes the outcome.
   *
   * @param bool $success
   *   Whether the batch completed.
   * @param array<string, string> $results
   *   Severity machine names keyed by index ID.
   * @param array<mixed> $operations
   *   Unprocessed operations.
   */
  public static function finished(bool $success, array $results, array $operations): void {
    $messenger = \Drupal::messenger();
    if (!$success) {
      $messenger->addError(new TranslatableMarkup('Checking stopped before every index was checked.'));
      return;
    }
    $problems = count(array_filter(
      $results,
      static fn (string $severity): bool => in_array($severity, ['warning', 'error'], TRUE),
    ));
    $messenger->addStatus(new PluralTranslatableMarkup(count($results),
      'Checked 1 index; @problems with problems.',
      'Checked @count indexes; @problems with problems.',
      ['@problems' => $problems],
    ));
  }

}
