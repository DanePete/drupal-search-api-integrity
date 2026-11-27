<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Traits;

use Drupal\search_api\Backend\BackendInterface;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\IndexInterface;

/**
 * Loads test indexes freshly, for tests that change them in requests.
 */
trait IndexHelperTrait {

  /**
   * Loads an index past the static cache.
   */
  protected function loadIndex(string $id = 'acme_content'): IndexInterface {
    \Drupal::entityTypeManager()->getStorage('search_api_index')->resetCache([$id]);
    \Drupal::entityTypeManager()->getStorage('search_api_server')->resetCache();
    $index = Index::load($id);
    $this->assertInstanceOf(IndexInterface::class, $index);
    return $index;
  }

  /**
   * Returns an index's backend plugin.
   */
  protected function backendOf(IndexInterface $index): BackendInterface {
    $server = $index->getServerInstance();
    $this->assertNotNull($server);
    return $server->getBackend();
  }

}
