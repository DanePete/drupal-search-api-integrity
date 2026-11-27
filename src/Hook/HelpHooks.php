<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Help texts.
 *
 * Kept apart from the other hooks, without dependencies: hook_help() runs on
 * every page that shows the help block, and should not build the checker.
 */
class HelpHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name === 'search_api_integrity.index') {
      return '<p>' . $this->t("This page checks the index now. It compares what Search API's tracker believes, what the content holds and what the backend really contains, and samples items in both directions. Nothing changes until you confirm a repair.") . '</p>';
    }
    if ($route_name !== 'help.page.search_api_integrity') {
      return NULL;
    }
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t('Search API reports "100% indexed" from its own tracker table, which lives in the database. A database clone, a rebuilt site, a schema change or an unreachable server can leave the search backend holding something else entirely, while every status page still says all is well. Search API Integrity checks each index against its backend and repairs drift with narrowly scoped actions.') . '</p>';
    $output .= '<h2>' . $this->t('What is checked') . '</h2>';
    $output .= '<ul>';
    $output .= '<li>' . $this->t('Documents left under other site hashes (Solr), each hash with its count and when it was last written.') . '</li>';
    $output .= '<li>' . $this->t('A backend that is empty or behind while the tracker says everything is indexed.') . '</li>';
    $output .= '<li>' . $this->t('Orphaned documents of items that no longer exist, and tracked items that no longer exist.') . '</li>';
    $output .= '<li>' . $this->t('A tracker out of step with the content.') . '</li>';
    $output .= '<li>' . $this->t('Documents older than their content, after changes that bypassed Drupal (Solr).') . '</li>';
    $output .= '<li>' . $this->t('Solr schema problems: an outdated or foreign configset, and fields Solr will reject every write for ("inconsistent index options").') . '</li>';
    $output .= '<li>' . $this->t('Indexes on missing, disabled or unreachable servers, and indexing that has stalled.') . '</li>';
    $output .= '</ul>';
    $output .= '<h2>' . $this->t('Where to find it') . '</h2>';
    $output .= '<p>' . $this->t('Every index has an <em>Integrity</em> tab. The <a href=":overview">overview</a> lists all indexes; the <a href=":status">status report</a> summarizes them; <code>drush search-api-integrity:check</code> prints JSON and exits non-zero for deploy and post-clone scripts. Sampling and scheduling are on the <a href=":settings">settings page</a>.', [
      ':overview' => Url::fromRoute('search_api_integrity.overview')->toString(),
      ':status' => Url::fromRoute('system.status')->toString(),
      ':settings' => Url::fromRoute('search_api_integrity.settings')->toString(),
    ]) . '</p>';
    $output .= '<h2>' . $this->t('Maintainer') . '</h2>';
    $output .= '<p>' . $this->t('Built and maintained by <a href=":url">Dead North</a>. If this module saves you time, you can <a href=":coffee">buy me a coffee</a>.', [
      ':url' => 'https://deadnorth.io',
      ':coffee' => 'https://buymeacoffee.com/danepetersen',
    ]) . '</p>';
    return $output;
  }

}
