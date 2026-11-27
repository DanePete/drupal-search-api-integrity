<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Kernel;

use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\search_api\Entity\Server;
use Drupal\search_api_integrity\Check\ContentCounter;
use Drupal\search_api_integrity\Check\IntegrityChecker;
use Drupal\search_api_integrity\Report\Severity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the configuration checks and the content counts.
 */
#[CoversClass(IntegrityChecker::class)]
#[CoversClass(ContentCounter::class)]
#[Group('search_api_integrity')]
#[RunTestsInSeparateProcesses]
class ConfigurationCheckTest extends IntegrityKernelTestBase {

  /**
   * An index without a server is a warning; nothing else is checked.
   */
  public function testIndexWithoutServer(): void {
    $index = $this->createIndex(NULL);
    $report = $this->check($index);
    $this->assertSame(['server_missing'], $this->codes($report, Severity::Ok));
    $this->assertSame(Severity::Warning, $report->severity());
    $this->assertNull($report->backend);
  }

  /**
   * A disabled server disables the index; the cause is reported.
   */
  public function testDisabledServer(): void {
    $server = $this->createDatabaseServer();
    $index = $this->createIndex('acme_db');
    $server->setStatus(FALSE)->save();
    $report = $this->check($index);
    $this->assertSame(['server_disabled'], $this->codes($report, Severity::Ok));
    // Search API disabled the index along with its server.
    $this->assertSame(Severity::Warning, $report->severity());
  }

  /**
   * A server that was deleted from configuration is an error.
   */
  public function testMissingServer(): void {
    $this->createDatabaseServer();
    $index = $this->createIndex('acme_db');
    // Simulate a config import that removed the server but not the index.
    $this->config('search_api.index.acme_content')->set('server', 'acme_gone')->save();
    $report = $this->check($index);
    $this->assertSame(['server_missing'], $this->codes($report, Severity::Ok));
    $this->assertSame(Severity::Error, $report->severity());
    $this->assertStringContainsString('acme_gone', (string) $report->findings[0]->message);
  }

  /**
   * A disabled index is information only.
   */
  public function testDisabledIndex(): void {
    $this->createDatabaseServer();
    $index = $this->createIndex('acme_db');
    $index->disable()->save();
    $report = $this->check($index);
    $this->assertSame(['index_disabled'], $this->codes($report, Severity::Ok));
    $this->assertSame(Severity::Info, $report->severity());
  }

  /**
   * A backend plugin whose module is gone is an error.
   */
  public function testMissingBackendPlugin(): void {
    $this->createDatabaseServer();
    $index = $this->createIndex('acme_db');
    $this->config('search_api.server.acme_db')->set('backend', 'acme_uninstalled_backend')->set('backend_config', [])->save();
    $this->container()->get('entity_type.manager')->getStorage('search_api_server')->resetCache();
    $this->assertNull(Server::load('acme_db')?->getBackendIfAvailable());
    $report = $this->check($index);
    $this->assertSame(['backend_missing'], $this->codes($report, Severity::Ok));
  }

  /**
   * Bundles the datasource excludes are not counted.
   */
  public function testContentCountHonorsBundles(): void {
    $this->createDatabaseServer();
    $index = $this->createIndex('acme_db', [
      'datasource_settings' => [
        static::DATASOURCE => [
          'bundles' => ['default' => FALSE, 'selected' => ['article']],
        ],
      ],
    ]);
    $this->createEntities(3, 'Northwind item', 'item');
    $this->createEntities(2, 'Northwind article', 'article');
    $this->indexAll($index);
    $report = $this->check($index);
    $this->assertSame(2, $report->content['total']);
    $this->assertSame(2, $this->trackerFacts($report)->total);
    $this->assertNull($report->getFinding('tracker_out_of_step'));
  }

  /**
   * Translations count once per language, matching the tracker.
   */
  public function testContentCountCountsTranslations(): void {
    $this->enableModules(['language']);
    $this->installConfig(['language']);
    $this->installEntitySchema('configurable_language');
    ConfigurableLanguage::createFromLangcode('de')->save();
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->createDatabaseServer();
    $index = $this->createIndex('acme_db');
    $ids = $this->createEntities(3);
    $storage = $this->container()->get('entity_type.manager')->getStorage(static::ENTITY_TYPE);
    /** @var \Drupal\Core\Entity\ContentEntityInterface $first */
    $first = $storage->load($ids[0]);
    $first->addTranslation('de', ['name' => 'Northwind Artikel'])->save();
    $first->addTranslation('fr', ['name' => 'Northwind article'])->save();
    /** @var \Drupal\Core\Entity\ContentEntityInterface $second */
    $second = $storage->load($ids[1]);
    $second->addTranslation('de', ['name' => 'Northwind Ding'])->save();
    $this->indexAll($this->reloadIndex());

    $report = $this->check($index);
    $this->assertSame(6, $report->content['total']);
    $this->assertSame(6, $this->trackerFacts($report)->total);
    $this->assertSame(6, $this->backendFacts($report)->current);
    $this->assertSame([], $this->codes($report, Severity::Ok));

    // Exclude German. Search API untracks the German items later, through
    // its task queue; until then the tracker is out of step with the content.
    $index = $this->reloadIndex();
    $index->getDatasource(static::DATASOURCE)->setConfiguration([
      'bundles' => ['default' => TRUE, 'selected' => []],
      'languages' => ['default' => TRUE, 'selected' => ['de']],
    ]);
    $index->save();
    $this->assertSame(4, $this->container()->get(ContentCounter::class)->count($this->reloadIndex())['total']);
    $report = $this->check($index);
    $this->assertSame(6, $this->trackerFacts($report)->total);
    $finding = $this->finding($report, 'tracker_out_of_step');
    $this->assertStringContainsString('2 tracked items no longer exist', (string) $finding->message);
    $this->finding($report, 'pending_tasks');

    $this->container()->get('search_api.task_manager')->executeAllTasks();
    $report = $this->check($index);
    $this->assertSame(4, $this->trackerFacts($report)->total);
    $this->assertNull($report->getFinding('tracker_out_of_step'));
  }

  /**
   * Subscribers can add and remove findings.
   */
  public function testEventSubscribersChangeFindings(): void {
    $this->createDatabaseServer();
    $index = $this->createIndex('acme_db');
    $this->createEntities(2);
    $this->indexAll($index);
    $this->backendOf($index)->deleteAllIndexItems($index);
    $state = $this->container()->get('state');
    $state->set('search_api_integrity_test.add', TRUE);
    $state->set('search_api_integrity_test.remove', ['backend_empty']);

    $report = $this->check($index);
    $this->assertNull($report->getFinding('backend_empty'));
    $this->assertSame(Severity::Warning, $this->finding($report, 'acme_custom')->severity);
  }

  /**
   * An exception inside a check becomes a finding, not a crash.
   */
  public function testCheckFailureIsReported(): void {
    $this->createDatabaseServer();
    $index = $this->createIndex('acme_db');
    $this->createEntities(1);
    $this->indexAll($index);
    $this->container()->get('state')->set('search_api_integrity_test.faulty_inspector', TRUE);
    $report = $this->check($index);
    $this->assertSame('search_api_integrity_test_faulty', $report->inspectorId);
    $this->assertSame(Severity::Error, $report->severity());
    $message = (string) $this->finding($report, 'check_failed')->message;
    $this->assertStringContainsString('Sampling exploded', $message);
    $this->assertStringNotContainsString('hunter2', $message);
    // What was gathered before the failure is kept.
    $this->assertSame(1, $this->trackerFacts($report)->total);
  }

}
