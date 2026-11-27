<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Functional;

use Drupal\entity_test\Entity\EntityTestMulRevChanged;
use Drupal\entity_test\EntityTestHelper;
use Drupal\search_api\Entity\Index;
use Drupal\search_api_integrity\Form\DeleteHashConfirmForm;
use Drupal\search_api_integrity\Plugin\search_api_integrity\inspector\SolrInspector;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\Traits\Core\CronRunTrait;
use Drupal\Tests\search_api_integrity\Traits\IndexHelperTrait;
use Drupal\Tests\search_api_integrity\Traits\SolrCollectionTrait;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Reproduces stale site-hash documents for real, then finds and removes them.
 *
 * Indexing happens in the site under test (cron requests), so each run reads
 * the site hash afresh: index, change the hash as a database clone or site
 * rebuild does, index again. The check and the repair run through Drush and
 * through the browser, as an operator would use them.
 */
#[CoversClass(SolrInspector::class)]
#[CoversClass(DeleteHashConfirmForm::class)]
#[Group('search_api_integrity')]
#[Group('search_api_integrity_solr')]
#[RunTestsInSeparateProcesses]
class SolrStaleHashTest extends BrowserTestBase {

  use CronRunTrait;
  use DrushTestTrait;
  use IndexHelperTrait;
  use SolrCollectionTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'search_api',
    'search_api_solr',
    'search_api_integrity',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The collection under test.
   */
  protected string $collection;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Skip before installing a site there is no Solr for.
    $endpoint = static::solrEndpoint();
    if (is_string($endpoint)) {
      $this->markTestSkipped($endpoint);
    }
    parent::setUp();
    static::reapLeakedCollections();
    $this->collection = $this->createSolrCollection();
    EntityTestHelper::createBundle('item', NULL, 'entity_test_mulrev_changed');
    \Drupal::state()->set('search_api_use_tracking_batch', FALSE);
    $this->createSolrServer('acme_solr', $this->collection);
    Index::create([
      'id' => 'acme_content',
      'name' => 'Acme content',
      'server' => 'acme_solr',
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
    ])->save();
    for ($i = 1; $i <= 3; $i++) {
      EntityTestMulRevChanged::create(['name' => "Northwind item $i", 'type' => 'item'])->save();
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->deleteSolrCollections();
    parent::tearDown();
  }

  /**
   * Sets the site hash the site under test writes with.
   */
  protected function setSiteHash(string $hash): void {
    $this->writeSettings([
      'settings' => [
        'search_api_solr.site_hash' => (object) ['value' => $hash, 'required' => TRUE],
      ],
    ]);
  }

  /**
   * Treats every other hash as old, as the module did before it had a guard.
   *
   * These tests change the site hash seconds after writing, so without this
   * every leftover would count as another live site's.
   */
  protected function turnOffLivenessGuard(): void {
    \Drupal::configFactory()->getEditable('search_api_integrity.settings')->set('stale_hash_grace', 0)->save();
  }

  /**
   * Index, rebuild under a new hash, find the leftovers, delete them.
   */
  public function testStaleHashFromHashChange(): void {
    $this->turnOffLivenessGuard();
    // The "old" site indexes everything.
    $this->setSiteHash('acme0a');
    $this->cronRun();
    $this->solrCommit($this->collection);
    $this->assertSame(3, $this->solrCount($this->collection, ['+hash:acme0a']));

    // The site gets a new hash (a clone or rebuild) and indexes again.
    $this->setSiteHash('acme0b');
    $this->loadIndex()->reindex();
    $this->cronRun();
    $this->solrCommit($this->collection);
    $this->assertSame(3, $this->solrCount($this->collection, ['+hash:acme0b']));
    // Search API now thinks it is done, and the core holds both copies.
    $this->assertSame(0, $this->loadIndex()->getTrackerInstance()->getRemainingItemsCount());
    $this->assertSame(6, $this->solrCount($this->collection));

    // Search API's own status command sees nothing wrong.
    $this->drush('search-api:status', ['acme_content'], ['format' => 'json']);
    $status = json_decode($this->getOutput(), TRUE);
    $this->assertSame('100%', $status['acme_content']['complete']);

    // A deploy script using this module sees it: exit code 1, the stale hash
    // in the JSON.
    $this->drush('search-api-integrity:check', ['acme_content'], ['format' => 'json'], NULL, NULL, 1);
    $data = json_decode($this->getOutput(), TRUE);
    $this->assertSame('error', $data['status']);
    $report = $data['indexes'][0];
    $this->assertSame('acme0b', $report['backend']['site_hash']);
    $this->assertSame(3, $report['backend']['site_hashes']['acme0a']['count']);
    $this->assertSame(6, $report['backend']['visible']);
    $stale = array_values(array_filter($report['findings'], static fn (array $f): bool => $f['code'] === 'stale_hash'));
    $this->assertCount(1, $stale);
    $this->assertSame(['hash' => 'acme0a'], $stale[0]['repair']['arguments']);

    // The administrator removes them from the Integrity tab.
    $this->drupalLogin($this->drupalCreateUser(['administer search_api']));
    $this->drupalGet('/admin/config/search/search-api/index/acme_content/integrity');
    $this->assertSession()->pageTextContains('3 documents of this index were written under another site hash, acme0a');
    $this->assertSession()->elementTextContains('css', 'table.search-api-integrity-hashes', 'acme0b');
    $this->clickLink('Delete 3 documents');
    $this->assertSession()->pageTextContains('Documents to delete: 3, all of index Acme content under site hash acme0a');
    $this->assertSession()->pageTextContains('this site\'s current documents (site hash acme0b)');
    $this->submitForm([], 'Delete stale documents');
    $this->assertSession()->pageTextContains('Deleted 3 documents under site hash acme0a.');
    $this->assertSession()->pageTextNotContains('another site hash');
    $this->assertSame(0, $this->solrCount($this->collection, ['+hash:acme0a']));
    $this->assertSame(3, $this->solrCount($this->collection, ['+hash:acme0b']));

    // The current hash cannot be deleted from the browser either.
    $this->drupalGet('/admin/config/search/search-api/index/acme_content/integrity/delete-hash/acme0b');
    $this->assertSession()->pageTextContains('acme0b is the current site hash of this site');
    $this->assertSession()->buttonNotExists('Delete stale documents');

    // Healthy again: exit code 0.
    $this->drush('search-api-integrity:check', ['acme_content'], ['format' => 'json']);
    $this->assertSame('ok', json_decode($this->getOutput(), TRUE)['status']);
  }

  /**
   * The same leftovers removed with Drush, as a post-clone script would.
   */
  public function testStaleHashRepairedWithDrush(): void {
    $this->turnOffLivenessGuard();
    $this->setSiteHash('acme1a');
    $this->cronRun();
    $this->setSiteHash('acme1b');
    $this->loadIndex()->reindex();
    $this->cronRun();
    $this->solrCommit($this->collection);
    $this->assertSame(6, $this->solrCount($this->collection));

    // A typo is refused without touching anything.
    $this->drush('search-api-integrity:repair', ['acme_content', 'delete-hash'], ['hash' => 'acme1c', 'yes' => NULL], NULL, NULL, 1);
    $this->assertStringContainsString('no documents under site hash "acme1c"', $this->getErrorOutput());
    $this->drush('search-api-integrity:repair', ['acme_content', 'delete-hash'], ['hash' => 'acme1a', 'yes' => NULL]);
    $this->assertStringContainsString('Deleted 3 documents of index acme_content under site hash acme1a', $this->getOutput() . $this->getErrorOutput());
    $this->assertSame(3, $this->solrCount($this->collection));
    $this->drush('search-api-integrity:check', [], ['format' => 'json', 'fail-on' => 'warning']);
  }

  /**
   * Leaves documents under a hash that was just written to, then another.
   */
  protected function leaveRecentHash(): void {
    $this->setSiteHash('acme2a');
    $this->cronRun();
    $this->setSiteHash('acme2b');
    $this->loadIndex()->reindex();
    $this->cronRun();
    $this->solrCommit($this->collection);
    $this->assertSame(6, $this->solrCount($this->collection));
  }

  /**
   * Without a terminal and without --yes, Drush refuses and deletes nothing.
   *
   * The real Drush runs here without a TTY, which is how a deploy script or
   * "ssh host drush ... </dev/null" meets the confirmation: the prompt used to
   * answer itself "yes".
   */
  public function testDrushRefusesDeleteWithoutYes(): void {
    $this->turnOffLivenessGuard();
    $this->leaveRecentHash();

    $this->drush('search-api-integrity:repair', ['acme_content', 'delete-hash'], ['hash' => 'acme2a'], NULL, NULL, 2);
    $this->assertStringContainsString('no interactive terminal', $this->getErrorOutput());
    $this->assertStringContainsString('--yes', $this->getErrorOutput());
    $this->assertSame(3, $this->solrCount($this->collection, ['+hash:acme2a']), 'Nothing was deleted.');

    $this->drush('search-api-integrity:repair', ['acme_content', 'delete-orphans'], [], NULL, NULL, 2);
    $this->assertSame(6, $this->solrCount($this->collection));

    // Queueing items for reindexing deletes nothing, so it still runs with
    // no terminal and no --yes, as scripted re-queues always did.
    $this->drush('search-api-integrity:repair', ['acme_content', 'reindex']);
    $this->assertStringContainsString('Queued 3 items', $this->getOutput() . $this->getErrorOutput());

    // Looking costs nothing and needs no consent.
    $this->drush('search-api-integrity:repair', ['acme_content', 'delete-hash'], ['hash' => 'acme2a', 'dry-run' => NULL]);
    $this->assertStringContainsString('would delete 3 documents', $this->getOutput() . $this->getErrorOutput());
    $this->assertSame(6, $this->solrCount($this->collection));
  }

  /**
   * A hash just written to is another live site's until shown otherwise.
   */
  public function testRecentHashIsNotOfferedAndNeedsConsent(): void {
    $this->leaveRecentHash();

    // The check reports it, with no repair.
    $this->drush('search-api-integrity:check', ['acme_content'], ['format' => 'json'], NULL, NULL, 1);
    $report = json_decode($this->getOutput(), TRUE)['indexes'][0];
    $codes = array_column($report['findings'], 'code');
    $this->assertContains('active_other_hash', $codes);
    $this->assertNotContains('stale_hash', $codes);
    $active = $report['findings'][array_search('active_other_hash', $codes, TRUE)];
    $this->assertNull($active['repair']);

    $this->drupalLogin($this->drupalCreateUser(['administer search_api']));
    $this->drupalGet('/admin/config/search/search-api/index/acme_content/integrity');
    $this->assertSession()->pageTextContains('a live site probably still writes them');
    $this->assertSession()->pageTextContains('Another site (written recently)');
    $this->assertSession()->linkNotExists('Delete 3 documents');

    // The site hash table leads to the form, which asks for explicit consent.
    $this->clickLink('Review deletion');
    $this->assertSession()->addressEquals('/admin/config/search/search-api/index/acme_content/integrity/delete-hash/acme2a');
    $this->assertSession()->pageTextContains('another live site that shares this core probably still writes them');
    $this->assertSession()->pageTextContains('if another live site shares this Solr core under this hash, its documents will be deleted too');
    $this->submitForm([], 'Delete stale documents');
    $this->assertSession()->pageTextContains('I have checked that no live site uses site hash acme2a field is required.');
    $this->assertSame(3, $this->solrCount($this->collection, ['+hash:acme2a']));
    $this->submitForm(['include_recent' => TRUE], 'Delete stale documents');
    $this->assertSession()->pageTextContains('Deleted 3 documents under site hash acme2a.');
    $this->assertSame(0, $this->solrCount($this->collection, ['+hash:acme2a']));
    $this->assertSame(3, $this->solrCount($this->collection, ['+hash:acme2b']));
  }

  /**
   * Drush needs --include-recent as well, on top of --yes.
   */
  public function testDrushNeedsIncludeRecentForRecentHash(): void {
    $this->leaveRecentHash();
    $this->drush('search-api-integrity:repair', ['acme_content', 'delete-hash'], ['hash' => 'acme2a', 'yes' => NULL], NULL, NULL, 1);
    $this->assertStringContainsString('another live site may still be using it', $this->getErrorOutput());
    $this->assertSame(3, $this->solrCount($this->collection, ['+hash:acme2a']));

    $options = ['hash' => 'acme2a', 'yes' => NULL, 'include-recent' => NULL];
    $this->drush('search-api-integrity:repair', ['acme_content', 'delete-hash'], $options);
    $this->assertSame(0, $this->solrCount($this->collection, ['+hash:acme2a']));
    $this->assertSame(3, $this->solrCount($this->collection, ['+hash:acme2b']));
  }

}
