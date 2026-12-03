<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Drush\Commands\SearchApiIntegrityCommands;
use Drupal\search_api_integrity\Repair\RepairException;
use Drupal\search_api_integrity\Repair\RepairType;
use Drupal\search_api_solr\SolrBackendInterface;
use Drupal\Tests\search_api_integrity\Traits\SolrCollectionTrait;
use Drush\Log\DrushLoggerManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the Drush delete-hash prompt never deletes while asking.
 */
#[CoversClass(SearchApiIntegrityCommands::class)]
#[Group('search_api_integrity')]
#[Group('search_api_integrity_solr')]
#[RunTestsInSeparateProcesses]
class SolrDrushConfirmationTest extends IntegrityKernelTestBase {

  use SolrCollectionTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'field',
    'search_api',
    'search_api_solr',
    'search_api_integrity',
    'search_api_integrity_test',
    'system',
    'text',
    'user',
  ];

  /**
   * The collection the server points at.
   */
  protected string $collection;

  /**
   * The index under test.
   */
  protected IndexInterface $index;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->getDefinition('datetime.time')->setClass(SteppingTime::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!class_exists(DrushLoggerManager::class)) {
      $this->markTestSkipped('Drush is not installed.');
    }
    // dt() is defined by Drush's runtime, which a kernel test does not boot.
    if (!function_exists('dt')) {
      require_once dirname((string) (new \ReflectionClass(DrushLoggerManager::class))->getFileName(), 3) . '/includes/output.inc';
    }
    $this->requireSolrCloud();
    $this->installConfig(['search_api_solr']);
    $this->collection = $this->createSolrCollection();
    $this->createSolrServer('acme_solr', $this->collection);
    $this->index = $this->createIndex('acme_solr');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    SteppingTime::stop();
    $this->deleteSolrCollections();
    parent::tearDown();
  }

  /**
   * Building the confirmation question deletes nothing.
   *
   * The question for a hash that may belong to a live site is refused before
   * it is asked. That refusal must not go through the delete itself: the
   * delete reads the backend again, and a hash that crosses the end of the
   * live-site guard between the two reads would be deleted before the
   * operator was ever asked.
   */
  public function testQuestionNeverDeletes(): void {
    $this->createEntities(2);
    $this->indexAll($this->reloadIndex());
    $this->solrCommit($this->collection);
    $backend = $this->backendOf($this->reloadIndex());
    $this->assertInstanceOf(SolrBackendInterface::class, $backend);
    $index_id = (string) $backend->getTargetedIndexId($this->reloadIndex());
    $documents = [];
    foreach ([1, 2, 3] as $n) {
      $documents[] = [
        'id' => "acme9a-$index_id-entity:entity_test_mulrev_changed/9$n:en",
        'index_id' => $index_id,
        'hash' => 'acme9a',
        'ss_search_api_id' => "entity:entity_test_mulrev_changed/9$n:en",
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z', time() - 600),
      ];
    }
    $this->solrAdd($this->collection, $documents);
    $grace = 3600;
    $this->config('search_api_integrity.settings')->set('stale_hash_grace', $grace)->save();
    $last = $this->backendFacts($this->check($this->index))->siteHashes['acme9a']['last_written'];
    $this->assertNotNull($last);

    // The first read of the clock is a second inside the guard, the next one
    // a second past it: the hash stops counting as live in between.
    SteppingTime::start($last + $grace - 1, 2);
    $commands = SearchApiIntegrityCommands::create($this->container());
    $question = new \ReflectionMethod($commands, 'question');
    $refused = FALSE;
    try {
      $question->invoke($commands, $this->reloadIndex(), RepairType::DeleteHash, 'acme9a', FALSE);
    }
    catch (RepairException $e) {
      $refused = TRUE;
      $this->assertStringContainsString('another live site may still be using it', $e->getMessage());
    }
    SteppingTime::stop();
    $this->assertSame(3, $this->solrCount($this->collection, ['+hash:acme9a']), 'Asking the question deleted nothing.');
    $this->assertTrue($refused, 'A hash that may be live is refused before the question is asked.');
  }

}
