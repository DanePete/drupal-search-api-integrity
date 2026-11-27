<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Kernel;

use Drupal\search_api_integrity\Plugin\search_api_integrity\inspector\SolrInspector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Runs every Solr scenario again through a standard (non-cloud) connector.
 *
 * Search API Solr talks to standalone cores and SolrCloud collections
 * through different connectors and endpoints (no collection API, no
 * checkpoints, the core URL as endpoint). Pointing a standard connector at
 * the test collection exercises the standalone code path against the same
 * real Solr.
 */
#[CoversClass(SolrInspector::class)]
#[Group('search_api_integrity')]
#[Group('search_api_integrity_solr')]
#[RunTestsInSeparateProcesses]
class SolrStandardConnectorCheckTest extends SolrBackendCheckTest {

  /**
   * {@inheritdoc}
   */
  protected bool $solrCloudConnector = FALSE;

  /**
   * The server really uses the standard connector.
   */
  public function testUsesStandardConnector(): void {
    $server = $this->serverOf($this->reloadIndex());
    $this->assertContains($server->getBackendConfig()['connector'], ['standard', 'basic_auth']);
    $this->assertSame('solr', $this->check($this->index)->inspectorId);
  }

}
