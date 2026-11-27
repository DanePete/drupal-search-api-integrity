<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\ConfigTarget;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configures sampling, tolerances, cron checks and trusted site hashes.
 *
 * Values are validated by the configuration schema's constraints through
 * #config_target, so the form and Drush/config imports enforce one rule set.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'search_api_integrity_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return list<string>
   *   The configuration names.
   */
  protected function getEditableConfigNames(): array {
    return ['search_api_integrity.settings'];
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
    $form['sampling'] = [
      '#type' => 'details',
      '#title' => $this->t('Sampling'),
      '#open' => TRUE,
    ];
    $form['sampling']['sample_size'] = [
      '#type' => 'number',
      '#title' => $this->t('Sample size'),
      '#description' => $this->t('How many items each check looks up in each direction (tracker to backend, backend to content). The cost of a check stays flat as an index grows; 200 finds a problem affecting 1.5% of items with 95% confidence. Set 0 to compare counts only.'),
      '#min' => 0,
      '#max' => 5000,
      '#config_target' => 'search_api_integrity.settings:sample_size',
    ];
    $form['sampling']['tolerance'] = [
      '#type' => 'number',
      '#title' => $this->t('Tolerance (percent)'),
      '#description' => $this->t('Discrepancies up to this share of an index are reported as information instead of warnings. Missing documents and stale site hashes in search results are always reported.'),
      '#min' => 0,
      '#max' => 100,
      '#step' => 0.1,
      '#field_suffix' => '%',
      '#config_target' => new ConfigTarget(
        'search_api_integrity.settings',
        'tolerance',
        toConfig: [static::class, 'toFloat'],
      ),
    ];

    $form['schedule'] = [
      '#type' => 'details',
      '#title' => $this->t('Scheduled checks'),
      '#open' => TRUE,
    ];
    $form['schedule']['cron_interval'] = [
      '#type' => 'number',
      '#title' => $this->t('Check every index on cron at most every'),
      '#description' => $this->t('In seconds. Results feed the status report and the overview, and changes in health are logged. 0 turns scheduled checks off.'),
      '#min' => 0,
      '#field_suffix' => $this->t('seconds'),
      '#config_target' => 'search_api_integrity.settings:cron_interval',
    ];
    $form['schedule']['stalled_after'] = [
      '#type' => 'number',
      '#title' => $this->t('Report indexing as stalled when an item has waited for'),
      '#description' => $this->t('In seconds. 0 turns this check off.'),
      '#min' => 0,
      '#field_suffix' => $this->t('seconds'),
      '#config_target' => 'search_api_integrity.settings:stalled_after',
    ];
    $form['schedule']['status_report_live_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Indexes the status report may check live'),
      '#description' => $this->t('When the status report finds no check made in this environment (for example right after a database clone), it checks up to this many indexes itself. 0 never checks from the status report.'),
      '#min' => 0,
      '#max' => 50,
      '#config_target' => 'search_api_integrity.settings:status_report_live_limit',
    ];

    $form['solr'] = [
      '#type' => 'details',
      '#title' => $this->t('Shared Solr cores'),
      '#open' => TRUE,
    ];
    $form['solr']['stale_hash_grace'] = [
      '#type' => 'number',
      '#title' => $this->t('Treat another site hash as live when it was written to within'),
      '#description' => $this->t('In seconds. Documents under another site hash whose newest document is younger than this, or whose age is unknown, probably belong to a live site that shares this core. They are reported but not offered as a repair; deleting them takes an explicit confirmation. 0 turns the guard off.'),
      '#min' => 0,
      '#field_suffix' => $this->t('seconds'),
      '#config_target' => 'search_api_integrity.settings:stale_hash_grace',
    ];
    $form['solr']['trusted_site_hashes'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Site hashes of other live sites'),
      '#description' => $this->t('One per line. When several live sites deliberately share a Solr core, list their site hashes here: their documents are then reported as information and can never be deleted from this site. Any other hash is treated as stale only once nothing has been written to it for the period above.'),
      '#rows' => 4,
      '#config_target' => new ConfigTarget(
        'search_api_integrity.settings',
        'trusted_site_hashes',
        fromConfig: [static::class, 'linesFromList'],
        toConfig: [static::class, 'listFromLines'],
      ),
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * Converts the stored list to textarea lines.
   *
   * @param array<string>|null $hashes
   *   The stored hashes.
   */
  public static function linesFromList(?array $hashes): string {
    return implode("\n", $hashes ?? []);
  }

  /**
   * Converts textarea lines to a list without blanks or duplicates.
   *
   * @return list<string>
   *   The hashes.
   */
  public static function listFromLines(string $lines): array {
    $hashes = array_map('trim', preg_split('/\R/', $lines) ?: []);
    return array_values(array_unique(array_filter($hashes, static fn (string $hash): bool => $hash !== '')));
  }

  /**
   * Stores the tolerance as a float, as the schema requires.
   */
  public static function toFloat(mixed $value): float {
    return (float) $value;
  }

}
