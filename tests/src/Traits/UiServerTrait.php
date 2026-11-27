<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Traits;

use Drupal\search_api\Entity\Server;

/**
 * Creates the search server the browser tests index into.
 *
 * The browser tests use Search API's database backend. Search API 1.43 and
 * earlier releases declare that submodule incompatible with Drupal 12 (its
 * 8.x-1.x branch declares "^12"), and an installed site, unlike a kernel test,
 * refuses to enable it. On such a site the in-memory test backend stands in,
 * so every page, form and batch is still exercised end to end, through the
 * generic inspector. The database backend itself is covered on every core by
 * the kernel tests, which do not apply the core compatibility check.
 */
trait UiServerTrait {

  /**
   * The backend plugin the test server uses.
   */
  protected string $uiBackendId;

  /**
   * Creates the "acme_server" server on the best backend this site allows.
   */
  protected function createUiServer(): void {
    $info = \Drupal::service('extension.list.module')->get('search_api_db')->info;
    if (empty($info['core_incompatible'])) {
      $this->uiBackendId = 'search_api_db';
      $config = ['database' => 'default:default', 'min_chars' => 3, 'matching' => 'words'];
      $module = 'search_api_db';
    }
    else {
      $this->uiBackendId = 'search_api_integrity_test_memory';
      $config = [];
      $module = 'search_api_integrity_test';
    }
    \Drupal::service('module_installer')->install([$module]);
    $this->rebuildContainer();
    Server::create([
      'id' => 'acme_server',
      'name' => 'Acme search',
      'backend' => $this->uiBackendId,
      'backend_config' => $config,
    ])->save();
  }

}
