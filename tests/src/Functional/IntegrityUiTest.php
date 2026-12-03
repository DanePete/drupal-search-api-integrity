<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Functional;

use Drupal\entity_test\Entity\EntityTestMulRevChanged;
use Drupal\entity_test\EntityTestHelper;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Controller\IntegrityReportController;
use Drupal\search_api_integrity\Form\RepairConfirmForm;
use Drupal\search_api_integrity\Form\SettingsForm;
use Drupal\search_api_integrity\Report\ReportStore;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\search_api_integrity\Traits\IndexHelperTrait;
use Drupal\Tests\search_api_integrity\Traits\UiServerTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests route access, the report pages, the forms and their caching.
 */
#[CoversClass(IntegrityReportController::class)]
#[CoversClass(RepairConfirmForm::class)]
#[CoversClass(SettingsForm::class)]
#[Group('search_api_integrity')]
#[RunTestsInSeparateProcesses]
class IntegrityUiTest extends BrowserTestBase {

  use IndexHelperTrait;
  use UiServerTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block',
    // Drupal 12's testing profile no longer installs the page caches.
    'dynamic_page_cache',
    'entity_test',
    'page_cache',
    'search_api',
    'search_api_integrity',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The index under test.
   */
  protected IndexInterface $index;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalPlaceBlock('local_tasks_block');
    $this->drupalPlaceBlock('local_actions_block');
    EntityTestHelper::createBundle('item', NULL, 'entity_test_mulrev_changed');
    \Drupal::state()->set('search_api_use_tracking_batch', FALSE);
    $this->createUiServer();
    $index = Index::create([
      'id' => 'acme_content',
      'name' => 'Acme content',
      'server' => 'acme_server',
      'datasource_settings' => ['entity:entity_test_mulrev_changed' => []],
      'tracker_settings' => ['default' => []],
      'field_settings' => [
        'name' => [
          'label' => 'Name',
          'type' => 'text',
          'datasource_id' => 'entity:entity_test_mulrev_changed',
          'property_path' => 'name',
        ],
      ],
      'options' => ['index_directly' => FALSE, 'cron_limit' => 50],
    ]);
    $index->save();
    for ($i = 1; $i <= 5; $i++) {
      EntityTestMulRevChanged::create(['name' => "Northwind item $i", 'type' => 'item'])->save();
    }
    $index->indexItems();
    $this->index = $index;
  }

  /**
   * Route access for every role, refusals, and the help page.
   *
   * Combined in one method because each method installs a site.
   */
  public function testAccessRefusalsAndHelp(): void {
    $routes = $this->routes();
    foreach ($routes as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    $this->drupalLogin($this->drupalCreateUser(['access administration pages']));
    foreach ($routes as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    // Viewing reports does not allow repairs or settings.
    $this->drupalLogin($this->drupalCreateUser(['view search api integrity']));
    $this->drupalGet($routes['overview']);
    $this->assertSession()->statusCodeEquals(200);
    $this->drupalGet($routes['tab']);
    $this->assertSession()->statusCodeEquals(200);
    foreach (['settings', 'reindex', 'requeue', 'orphans', 'hash'] as $key) {
      $this->drupalGet($routes[$key]);
      $this->assertSession()->statusCodeEquals(403);
    }

    // Repairing does not allow settings.
    $this->drupalLogin($this->drupalCreateUser(['view search api integrity', 'repair search api integrity']));
    foreach (['reindex', 'requeue', 'orphans', 'hash'] as $key) {
      $this->drupalGet($routes[$key]);
      $this->assertSession()->statusCodeEquals(200);
    }
    $this->drupalGet($routes['settings']);
    $this->assertSession()->statusCodeEquals(403);

    // Search API administrators may do everything.
    $this->drupalLogin($this->drupalCreateUser(['administer search_api']));
    foreach ($routes as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
    }
    // Unknown repairs and hashes with odd characters are not routes.
    $this->drupalGet('/admin/config/search/search-api/index/acme_content/integrity/repair/explode');
    $this->assertSession()->statusCodeEquals(404);
    $this->drupalGet('/admin/config/search/search-api/index/acme_content/integrity/delete-hash/a%20b');
    $this->assertSession()->statusCodeEquals(404);
    $this->drupalGet('/admin/config/search/search-api/index/acme_missing/integrity');
    $this->assertSession()->statusCodeEquals(404);

    // Neither test backend uses site hashes, so deleting one is refused.
    $this->drupalGet('/admin/config/search/search-api/index/acme_content/integrity/delete-hash/abc123');
    $this->assertSession()->pageTextContains("This index's backend does not use site hashes.");
    $this->assertSession()->buttonNotExists('Delete stale documents');

    // The help page explains the module and carries the maintainer note.
    $this->container->get('module_installer')->install(['help']);
    $this->drupalLogin($this->drupalCreateUser(['access help pages', 'access administration pages']));
    $this->drupalGet('/admin/help/search_api_integrity');
    $this->assertSession()->pageTextContains('Search API reports "100% indexed" from its own tracker table');
    $this->assertSession()->pageTextContains('Built and maintained by Dead North.');
  }

  /**
   * Asserts the tab says the index is fine, in the words its backend allows.
   *
   * The in-memory test backend has no inspector of its own, so its report
   * always carries a note that the check was limited, and its summary says
   * that rather than a plain "OK".
   */
  protected function assertHealthySummary(): void {
    if ($this->uiBackendId === 'search_api_integrity_test_memory') {
      $this->assertSession()->pageTextContains('Info: no problems found, but not everything could be checked.');
      $this->assertSession()->pageTextContains('This backend has no inspector of its own');
      return;
    }
    $this->assertSession()->pageTextContains('OK: no problems found.');
  }

  /**
   * The tab checks live, is never cached, and links its repairs.
   */
  public function testReportTabAndReindexRepair(): void {
    $admin = $this->drupalCreateUser(['administer search_api', 'access administration pages']);
    $this->drupalLogin($admin);

    $this->drupalGet('/admin/config/search/search-api/index/acme_content');
    $this->assertSession()->linkExists('Integrity');
    $this->drupalGet('/admin/config/search/search-api/index/acme_content/integrity');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Integrity of Acme content');
    $this->assertHealthySummary();
    if ($this->uiBackendId !== 'search_api_integrity_test_memory') {
      $this->assertSession()->pageTextContains('No problems found: the tracker, the content and the backend agree.');
    }
    $this->assertSession()->elementTextContains('css', 'table.search-api-integrity-counts', 'Items the tracker knows');
    $this->assertSession()->elementsCount('css', 'table caption', 2);
    // Live results must not be served from any cache.
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'UNCACHEABLE (poor cacheability)');
    $this->assertSession()->responseHeaderContains('Cache-Control', 'no-cache');

    // Empty the backend behind the tracker's back.
    $this->backendOf($this->index)->deleteAllIndexItems($this->index);
    $this->drupalGet('/admin/config/search/search-api/index/acme_content/integrity');
    $this->assertSession()->pageTextContains('Error: 1 problem found.');
    $this->assertSession()->pageTextContains('The tracker says 5 items are indexed, but the backend holds none for this site');
    $this->assertSession()->elementTextContains('css', '.search-api-integrity-severity--error', 'Error');
    $this->assertSession()->pageTextContains("drush search-api-integrity:repair 'acme_content' reindex");

    $this->clickLink('Queue everything for reindexing');
    $this->assertSession()->addressEquals('/admin/config/search/search-api/index/acme_content/integrity/repair/reindex');
    $this->assertSession()->pageTextContains('Queue every item of Acme content for reindexing?');
    $this->submitForm(['index_now' => FALSE], 'Queue everything for reindexing');
    $this->assertSession()->pageTextContains('5 items are queued for indexing.');
    $this->assertSession()->addressEquals('/admin/config/search/search-api/index/acme_content/integrity');
    $this->assertSession()->pageTextContains('Waiting to be indexed');

    // And with "start indexing right away", Search API's batch runs.
    $this->drupalGet('/admin/config/search/search-api/index/acme_content/integrity/repair/reindex');
    $this->submitForm(['index_now' => TRUE], 'Queue everything for reindexing');
    $this->assertHealthySummary();
  }

  /**
   * Orphan deletion runs as a batch and reports what it did.
   */
  public function testOrphanRepairBatch(): void {
    $this->drupalLogin($this->drupalCreateUser(['view search api integrity', 'repair search api integrity']));
    $this->index->set('read_only', TRUE)->save();
    $storage = \Drupal::entityTypeManager()->getStorage('entity_test_mulrev_changed');
    $storage->delete($storage->loadMultiple([1, 2]));
    $this->loadIndex()->set('read_only', FALSE)->save();

    $this->drupalGet('/admin/config/search/search-api/index/acme_content/integrity');
    $this->assertSession()->pageTextContains('belong to items that no longer exist');
    $this->clickLink('Delete orphaned documents');
    $this->assertSession()->pageTextContains('Delete the orphaned documents of Acme content?');
    $this->submitForm([], 'Delete orphaned documents');
    $this->assertSession()->pageTextContains('Deleted 2 orphaned documents (5 checked).');
    $this->assertHealthySummary();

    // A read-only index refuses repairs on the confirm form.
    $this->loadIndex()->set('read_only', TRUE)->save();
    $this->drupalGet('/admin/config/search/search-api/index/acme_content/integrity/repair/delete-orphans');
    $this->assertSession()->pageTextContains('This index cannot be repaired: The index is read-only');
    $this->assertSession()->buttonNotExists('Delete orphaned documents');
  }

  /**
   * The overview, "check all", the status report and the settings form.
   */
  public function testOverviewStatusReportAndSettings(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'administer search_api',
      'administer site configuration',
      'access administration pages',
    ]));
    $this->drupalGet('/admin/config/search/search-api/integrity');
    $this->assertSession()->pageTextContains('Not checked in this environment yet');
    $this->submitForm([], 'Check all indexes now');
    $this->assertSession()->pageTextContains('Checked 1 index; 0 with problems.');
    $this->assertSession()->elementTextContains('css', 'table', 'Acme content');
    // The in-memory backend's report carries a "limited check" note, so its
    // status is Info, not OK.
    $this->assertSession()->elementTextContains('css', 'table', $this->uiBackendId === 'search_api_integrity_test_memory' ? 'Info' : 'OK');
    $this->assertNotNull(\Drupal::service(ReportStore::class)->get($this->loadIndex()));

    $this->drupalGet('/admin/reports/status');
    $this->assertSession()->pageTextContains('Search API integrity');
    // An info-only check (the in-memory backend's "limited check") is not
    // called an agreement there either.
    $this->assertSession()->pageTextContains($this->uiBackendId === 'search_api_integrity_test_memory' ? 'No problems found, but not everything could be checked for 1 index' : 'The index agrees with its backend');

    $this->drupalGet('/admin/config/search/search-api');
    $this->assertSession()->linkExists('Check integrity');

    $this->drupalGet('/admin/config/search/search-api/integrity/settings');
    $this->submitForm([
      'sample_size' => '50',
      'tolerance' => '2.5',
      'trusted_site_hashes' => "abc123\n not a hash!",
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('A site hash may only contain letters, digits, hyphens and underscores.');
    $this->submitForm([
      'sample_size' => '50',
      'tolerance' => '2.5',
      'stale_hash_grace' => '3600',
      'trusted_site_hashes' => "abc123\n\ndef-456\nabc123",
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $config = $this->config('search_api_integrity.settings');
    $this->assertSame(50, $config->get('sample_size'));
    $this->assertSame(2.5, $config->get('tolerance'));
    $this->assertSame(['abc123', 'def-456'], $config->get('trusted_site_hashes'));
    $this->assertSame(3600, $config->get('stale_hash_grace'));
    $this->submitForm(['stale_hash_grace' => '-1'], 'Save configuration');
    $this->assertSession()->pageTextContains('must be higher than or equal to 0');
    $this->submitForm(['sample_size' => '99999'], 'Save configuration');
    $this->assertSession()->pageTextContains('must be lower than or equal to 5000');
  }

  /**
   * Returns the module's paths, keyed by a short name.
   *
   * @return array<string, string>
   *   The paths.
   */
  protected function routes(): array {
    $base = '/admin/config/search/search-api/index/acme_content/integrity';
    return [
      'overview' => '/admin/config/search/search-api/integrity',
      'settings' => '/admin/config/search/search-api/integrity/settings',
      'tab' => $base,
      'reindex' => "$base/repair/reindex",
      'requeue' => "$base/repair/requeue-missing",
      'orphans' => "$base/repair/delete-orphans",
      'hash' => "$base/delete-hash/abc123",
    ];
  }

}
