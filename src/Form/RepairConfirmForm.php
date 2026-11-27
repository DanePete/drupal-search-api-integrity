<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Utility\IndexingBatchHelperInterface;
use Drupal\search_api_integrity\Check\IntegrityChecker;
use Drupal\search_api_integrity\Repair\RepairBatch;
use Drupal\search_api_integrity\Repair\RepairException;
use Drupal\search_api_integrity\Repair\RepairManager;
use Drupal\search_api_integrity\Repair\RepairType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirms a reindex, a re-queue of missing items, or an orphan cleanup.
 */
class RepairConfirmForm extends ConfirmFormBase {

  /**
   * The index, from the route.
   */
  protected ?IndexInterface $index = NULL;

  /**
   * The repair, from the route.
   */
  protected RepairType $repair = RepairType::Reindex;

  /**
   * Constructs a RepairConfirmForm.
   *
   * Services are protected, not readonly: forms are serialized when cached.
   */
  public function __construct(
    protected RepairManager $repairManager,
    #[Autowire(service: 'search_api.indexing_batch_helper')]
    protected IndexingBatchHelperInterface $indexingBatchHelper,
    protected IntegrityChecker $checker,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'search_api_integrity_repair';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\search_api\IndexInterface|null $search_api_index
   *   The index.
   * @param string $repair
   *   The repair's route value.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?IndexInterface $search_api_index = NULL, string $repair = ''): array {
    $type = RepairType::tryFrom($repair);
    if (!$type || !in_array($type, [RepairType::Reindex, RepairType::RequeueMissing, RepairType::DeleteOrphans], TRUE)) {
      throw new NotFoundHttpException();
    }
    $this->index = $search_api_index;
    $this->repair = $type;
    $form = parent::buildForm($form, $form_state);
    $form['#cache']['max-age'] = 0;

    try {
      if ($this->index) {
        $this->repairManager->writableInspector($this->index);
      }
    }
    catch (RepairException $e) {
      $form['refusal'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('This index cannot be repaired: @reason', ['@reason' => $e->getMessage()]),
        '#weight' => -10,
      ];
      $form['actions']['submit']['#access'] = FALSE;
      return $form;
    }

    if ($type === RepairType::DeleteOrphans && $this->index) {
      $form['what'] = $this->orphanPreview($this->index);
    }
    if ($type === RepairType::Reindex) {
      $form['index_now'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Start indexing right away'),
        '#description' => $this->t('Index in batches now instead of waiting for cron.'),
        '#default_value' => TRUE,
      ];
    }
    return $form;
  }

  /**
   * Shows what an orphan cleanup would touch, from a fresh check.
   *
   * Orphans are judged against this site's own content, so a database
   * cloned onto an environment that shares the live core and holds fewer
   * items would see live documents as orphans. The numbers shown here are
   * what lets the person pressing the button notice that.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function orphanPreview(IndexInterface $index): array {
    $report = $this->checker->check($index);
    $backend = $report->backend;
    $items = [
      $this->t('Backend: @endpoint', ['@endpoint' => (string) ($backend->endpoint ?? $this->t('unknown'))]),
      $this->t('Documents this site wrote to this index: @current. Items the tracker knows: @tracked.', [
        '@current' => $backend->current ?? $this->t('unknown'),
        '@tracked' => $report->tracker->total ?? $this->t('unknown'),
      ]),
    ];
    $orphans = $report->getFinding('orphans');
    $items[] = $orphans
      ? $this->t('Found by sampling: @message', ['@message' => strip_tags((string) $orphans->message)])
      : $this->t('Sampling found no orphaned document. The scan may still find some.');
    if ($ahead = $report->getFinding('backend_ahead')) {
      $items[] = $this->t('Caution: @message', ['@message' => strip_tags((string) $ahead->message)]);
    }
    return [
      '#theme' => 'item_list',
      '#weight' => -10,
      '#items' => $items,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    $args = ['%index' => (string) $this->index?->label()];
    return match ($this->repair) {
      RepairType::RequeueMissing => $this->t('Queue the items of %index that are missing from the backend?', $args),
      RepairType::DeleteOrphans => $this->t('Delete the orphaned documents of %index?', $args),
      default => $this->t('Queue every item of %index for reindexing?', $args),
    };
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return match ($this->repair) {
      RepairType::RequeueMissing => $this->t('Every item the tracker marks as indexed is looked up in the backend, in pages of @size; only those not found are queued. Nothing is deleted, and searches keep working throughout.', ['@size' => RepairManager::PAGE_SIZE]),
      RepairType::DeleteOrphans => $this->t('Every document this site wrote to the backend for this index is checked, in pages of @size; documents whose item can no longer be loaded are deleted. Documents of other indexes and other site hashes are never touched. This cannot be undone.', ['@size' => RepairManager::PAGE_SIZE]),
      default => $this->t('Every tracked item is marked as changed, so the whole index is rebuilt by indexing. Nothing is deleted first: existing documents keep being found until they are replaced.'),
    };
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->repair->label();
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('search_api_integrity.index', ['search_api_index' => $this->index?->id()]);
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
    $form_state->setRedirectUrl($this->getCancelUrl());
    if (!$this->index) {
      return;
    }
    try {
      if ($this->repair === RepairType::Reindex) {
        $queued = $this->repairManager->reindex($this->index);
        $this->messenger()->addStatus($this->formatPlural($queued, '1 item is queued for indexing.', '@count items are queued for indexing.'));
        if ($form_state->getValue('index_now')) {
          $this->indexingBatchHelper->createBatch($this->index);
        }
        return;
      }
      // Fail early (read-only or disabled index) before the batch starts.
      $this->repairManager->writableInspector($this->index);
      batch_set(RepairBatch::create($this->index, $this->repair)->toArray());
    }
    catch (RepairException $e) {
      $this->messenger()->addError($e->getMessage());
    }
  }

}
