<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity_test\Plugin\search_api_integrity\inspector;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Backend\BackendInterface;
use Drupal\search_api_integrity\Attribute\IntegrityInspector;
use Drupal\search_api_integrity\Plugin\search_api_integrity\inspector\SolrInspector;
use Drupal\search_api_solr\SolrBackendInterface;
use Solarium\Core\Client\Endpoint;

/**
 * A Solr inspector whose schema-version and Luke requests are refused.
 *
 * Hosted Solr services often block these handlers for a limited credential.
 * State "search_api_integrity_test.blocked_solr" lists which requests fail:
 * "schema", "luke", or both.
 */
#[IntegrityInspector(
  id: 'search_api_integrity_test_blocked_solr',
  label: new TranslatableMarkup('Blocked Solr (test)'),
  weight: 2000,
)]
class BlockedSolrInspector extends SolrInspector {

  /**
   * {@inheritdoc}
   */
  public function applies(BackendInterface $backend): bool {
    return (bool) $this->state->get('search_api_integrity_test.blocked_solr', []) && parent::applies($backend);
  }

  /**
   * {@inheritdoc}
   */
  protected function schemaVersion(SolrBackendInterface $backend): string {
    if (in_array('schema', (array) $this->state->get('search_api_integrity_test.blocked_solr', []), TRUE)) {
      throw new \RuntimeException('HTTP 403 Forbidden from http://acme:n0t-a-real-secret@solr.example.test:8983/solr/acme/schema');
    }
    return parent::schemaVersion($backend);
  }

  /**
   * {@inheritdoc}
   */
  protected function lukeData(SolrBackendInterface $backend, Endpoint $endpoint): array {
    if (in_array('luke', (array) $this->state->get('search_api_integrity_test.blocked_solr', []), TRUE)) {
      throw new \RuntimeException('HTTP 403 Forbidden from http://acme:n0t-a-real-secret@solr.example.test:8983/solr/acme/admin/luke');
    }
    return parent::lukeData($backend, $endpoint);
  }

}
