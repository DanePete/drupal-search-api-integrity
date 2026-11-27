<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Inspector\BackendFacts;
use Drupal\search_api_integrity\Repair\RepairException;
use Drupal\search_api_integrity\Repair\RepairManager;

/**
 * Confirms deleting one index's documents under one stale site hash.
 *
 * Search API's own "Clear all indexed data" only deletes the current hash,
 * and the usual advice, a raw "*:*" delete, also wipes every other index and
 * site on the core. This deletes exactly "+index_id:X +hash:Y".
 */
class DeleteHashConfirmForm extends ConfirmFormBase {

  /**
   * The index, from the route.
   */
  protected ?IndexInterface $index = NULL;

  /**
   * The hash to delete, from the route.
   */
  protected string $hash = '';

  /**
   * Constructs a DeleteHashConfirmForm.
   *
   * Services are protected, not readonly: forms are serialized when cached.
   */
  public function __construct(
    protected RepairManager $repairManager,
    protected DateFormatterInterface $dateFormatter,
    protected TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'search_api_integrity_delete_hash';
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
   * @param string $hash
   *   The stale site hash.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?IndexInterface $search_api_index = NULL, string $hash = ''): array {
    $this->index = $search_api_index;
    $this->hash = $hash;
    $form = parent::buildForm($form, $form_state);
    $form['#cache']['max-age'] = 0;

    $facts = $this->facts();
    $refusal = $this->refusal($facts);
    if ($refusal) {
      $form['refusal'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $refusal,
        '#weight' => -10,
      ];
      $form['actions']['submit']['#access'] = FALSE;
      return $form;
    }
    assert($facts !== NULL);
    $info = $facts->siteHashes[$hash];
    $may_be_live = $facts->hashMayBeLive($hash, $this->time->getCurrentTime(), (int) ($this->config('search_api_integrity.settings')->get('stale_hash_grace') ?? 86400));
    $form['what'] = [
      '#theme' => 'item_list',
      '#weight' => -10,
      '#items' => [
        $this->t('Documents to delete: @count, all of index %index under site hash @hash (last written @date).', [
          '@count' => $info['count'],
          '%index' => (string) $this->index?->label(),
          '@hash' => $hash,
          '@date' => $info['last_written'] !== NULL ? $this->dateFormatter->format($info['last_written'], 'short') : (string) $this->t('unknown'),
        ]),
        $this->t("Untouched: this site's current documents (site hash @current), and every document of other indexes and other hashes in the same core.", ['@current' => (string) $facts->siteHash]),
        $this->t('Backend: @endpoint', ['@endpoint' => (string) $facts->endpoint]),
      ],
    ];
    if ($may_be_live) {
      $form['live_warning'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#weight' => -9,
        '#value' => $this->t("These documents were written recently, or at a time nobody can tell, so another live site that shares this core probably still writes them. Deleting them removes them from that site's search until it indexes them again."),
      ];
      $form['include_recent'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('I have checked that no live site uses site hash @hash', ['@hash' => $hash]),
        '#required' => TRUE,
        '#weight' => -8,
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Delete the documents of index %index written under site hash @hash?', [
      '%index' => (string) $this->index?->label(),
      '@hash' => $this->hash,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t("This site's own documents are safe: they are indexed under the current site hash. But if another live site shares this Solr core under this hash, its documents will be deleted too. This cannot be undone.");
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Delete stale documents');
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
      $deleted = $this->repairManager->deleteSiteHash($this->index, $this->hash, (bool) $form_state->getValue('include_recent'));
      $this->messenger()->addStatus($this->formatPlural($deleted, 'Deleted 1 document under site hash @hash.', 'Deleted @count documents under site hash @hash.', ['@hash' => $this->hash]));
    }
    catch (RepairException $e) {
      $this->messenger()->addError($e->getMessage());
    }
  }

  /**
   * Reads the backend afresh, so the numbers shown are current.
   */
  protected function facts(): ?BackendFacts {
    if (!$this->index) {
      return NULL;
    }
    try {
      $inspector = $this->repairManager->writableInspector($this->index);
    }
    catch (RepairException) {
      return NULL;
    }
    return $inspector->supportsSiteHashes() ? $inspector->inspect($this->index) : NULL;
  }

  /**
   * Explains why the hash cannot be deleted, if it cannot.
   */
  protected function refusal(?BackendFacts $facts): ?TranslatableMarkup {
    if (!$this->index) {
      return $this->t('The index does not exist.');
    }
    try {
      $this->repairManager->writableInspector($this->index);
    }
    catch (RepairException $e) {
      return $this->t('This index cannot be repaired: @reason', ['@reason' => $e->getMessage()]);
    }
    if ($facts === NULL) {
      return $this->t("This index's backend does not use site hashes.");
    }
    if (!$facts->available) {
      return $this->t('The search backend did not answer: @error', ['@error' => (string) $facts->error]);
    }
    if ($this->hash === $facts->siteHash) {
      return $this->t('@hash is the current site hash of this site. Use "Clear all indexed data" on the index page to delete current documents.', ['@hash' => $this->hash]);
    }
    $trusted = (array) $this->config('search_api_integrity.settings')->get('trusted_site_hashes');
    if (in_array($this->hash, $trusted, TRUE)) {
      return $this->t('@hash is listed as another live site sharing this core. Remove it from the trusted site hashes in the settings first.', ['@hash' => $this->hash]);
    }
    if (empty($facts->siteHashes[$this->hash]['count'])) {
      return $this->t('This index holds no documents under site hash @hash.', ['@hash' => $this->hash]);
    }
    return NULL;
  }

}
