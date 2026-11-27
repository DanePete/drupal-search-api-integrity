<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Kernel;

use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Drush\Commands\SearchApiIntegrityCommands;
use Drupal\search_api_integrity\Report\ReportStore;
use Drush\Log\DrushLoggerManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Tests the Drush commands' output and exit codes.
 *
 * Confirmation prompts need a running Drush, so prompted repairs are covered
 * by the functional Drush test; everything else runs here.
 */
#[CoversClass(SearchApiIntegrityCommands::class)]
#[Group('search_api_integrity')]
#[RunTestsInSeparateProcesses]
class DrushCommandsTest extends IntegrityKernelTestBase {

  /**
   * The index under test.
   */
  protected IndexInterface $index;

  /**
   * The command's output.
   */
  protected BufferedOutput $output;

  /**
   * Messages the command logged.
   *
   * @var list<string>
   */
  protected array $logged = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!class_exists(DrushLoggerManager::class)) {
      $this->markTestSkipped('Drush is not installed.');
    }
    // dt() is defined by Drush's runtime, which a kernel test does not boot.
    $output_inc = dirname((string) (new \ReflectionClass(DrushLoggerManager::class))->getFileName(), 3) . '/includes/output.inc';
    if (!function_exists('dt')) {
      require_once $output_inc;
    }
    $this->createDatabaseServer();
    $this->index = $this->createIndex('acme_db');
    $this->createEntities(4);
    $this->indexAll($this->index);
  }

  /**
   * Creates the command object with captured output and log.
   */
  protected function commands(bool $yes = FALSE): SearchApiIntegrityCommands {
    $commands = SearchApiIntegrityCommands::create($this->container());
    $this->output = new BufferedOutput();
    // Drush's global --yes option, defined the way the application does.
    $input = new ArrayInput($yes ? ['--yes' => TRUE] : [], new InputDefinition([new InputOption('yes', 'y', InputOption::VALUE_NONE)]));
    // A script, a cron job or "ssh host drush ... </dev/null": no terminal.
    $input->setInteractive(FALSE);
    $commands->setInput($input);
    $commands->setOutput($this->output);
    $logged = &$this->logged;
    $manager = new DrushLoggerManager();
    $manager->add('test', new class($logged) extends AbstractLogger {

      /**
       * Constructs the logger.
       *
       * @param list<string> $logged
       *   Where to record messages.
       */
      public function __construct(protected array &$logged) {}

      /**
       * {@inheritdoc}
       */
      public function log($level, \Stringable|string $message, array $context = []): void {
        $this->logged[] = (string) $message;
      }

    });
    $commands->setLogger($manager);
    return $commands;
  }

  /**
   * Default options of the check command.
   *
   * @param array<string, mixed> $overrides
   *   Options to change.
   *
   * @return array<string, mixed>
   *   The options.
   */
  protected function options(array $overrides = []): array {
    return $overrides + ['format' => 'json', 'fail-on' => 'error', 'sample-size' => NULL, 'store' => TRUE];
  }

  /**
   * Decodes the JSON the last command printed.
   *
   * @return array<string, mixed>
   *   The data.
   */
  protected function json(): array {
    $data = json_decode($this->output->fetch(), TRUE);
    $this->assertIsArray($data);
    return $data;
  }

  /**
   * A healthy index exits 0 with machine-readable facts.
   */
  public function testCheckHealthyJson(): void {
    $this->assertSame(0, $this->commands()->check('', $this->options()));
    $data = $this->json();
    $this->assertSame('ok', $data['status']);
    $this->assertSame('error', $data['fail_on']);
    $this->assertSame('acme_content', $data['indexes'][0]['index']);
    $this->assertSame(4, $data['indexes'][0]['tracker']['indexed']);
    $this->assertSame(4, $data['indexes'][0]['backend']['current']);
    $this->assertSame([], $data['indexes'][0]['findings']);
    $this->assertNotNull($this->container()->get(ReportStore::class)->get($this->reloadIndex()));
  }

  /**
   * Problems exit 1 at or above --fail-on, and carry the repair command.
   */
  public function testCheckFailingExitCodes(): void {
    $this->backendOf($this->index)->deleteAllIndexItems($this->index);

    $this->assertSame(1, $this->commands()->check('acme_content', $this->options()));
    $data = $this->json();
    $this->assertSame('error', $data['status']);
    $finding = $data['indexes'][0]['findings'][0];
    $this->assertSame('backend_empty', $finding['code']);
    $this->assertSame("drush search-api-integrity:repair 'acme_content' reindex", $finding['repair']['command']);
    $this->assertFalse($finding['repair']['destructive']);

    $this->assertSame(0, $this->commands()->check('acme_content', $this->options(['fail-on' => 'never'])));
    $this->assertSame('never', $this->json()['fail_on']);
  }

  /**
   * A warning fails only when asked to.
   */
  public function testWarningsFailOnlyOnRequest(): void {
    $this->container()->get('database')->update('search_api_item')
      ->fields(['changed' => 1, 'status' => 1])
      ->condition('index_id', 'acme_content')
      ->execute();
    $this->assertSame(0, $this->commands()->check('acme_content', $this->options()));
    $this->assertSame('warning', $this->json()['status']);
    $this->assertSame(1, $this->commands()->check('acme_content', $this->options(['fail-on' => 'warning'])));
  }

  /**
   * Invalid input exits 2 and says why.
   */
  public function testInvalidInput(): void {
    $this->assertSame(2, $this->commands()->check('acme_nope', $this->options()));
    $this->assertStringContainsString('Unknown search index: acme_nope', implode("\n", $this->logged));
    $this->assertSame(2, $this->commands()->check('', $this->options(['format' => 'xml'])));
    $this->assertSame(2, $this->commands()->check('', $this->options(['fail-on' => 'fatal'])));
    $this->assertSame(2, $this->commands()->repair('acme_content', 'explode', ['hash' => NULL]));
    $this->assertSame(2, $this->commands()->repair('acme_content', 'rebuild-tracker', ['hash' => NULL]));
    $this->assertSame(2, $this->commands()->repair('acme_content', 'delete-hash', ['hash' => NULL]));
    $this->assertStringContainsString('delete-hash needs --hash', implode("\n", $this->logged));
  }

  /**
   * The table lists every finding with its repair command.
   */
  public function testTableOutput(): void {
    $this->assertSame(0, $this->commands()->check('', $this->options(['format' => 'table'])));
    $table = $this->output->fetch();
    $this->assertStringContainsString('acme_content', $table);
    $this->assertStringContainsString('No problems found.', $table);
    $this->assertStringContainsString('tracker 4/4, backend 4', $table);

    $this->backendOf($this->index)->deleteAllIndexItems($this->index);
    $this->assertSame(1, $this->commands()->check('', $this->options(['format' => 'table'])));
    $table = $this->output->fetch();
    $this->assertStringContainsString('error', $table);
    $this->assertStringContainsString('backend holds none for this site', $table);
    $this->assertStringContainsString("search-api-integrity:repair 'acme_content' reindex", $table);
  }

  /**
   * Leaving storage alone, and comparing counts only.
   */
  public function testNoStoreAndCountsOnly(): void {
    $this->assertSame(0, $this->commands()->check('', $this->options(['store' => FALSE, 'sample-size' => '0'])));
    $data = $this->json();
    $this->assertSame([], $data['indexes'][0]['samples']);
    $this->assertNull($this->container()->get(ReportStore::class)->get($this->reloadIndex()));
  }

  /**
   * The "auto" repair re-queues an empty backend and never deletes.
   */
  public function testAutoRepair(): void {
    $this->assertSame(0, $this->commands()->repair('acme_content', 'auto', ['hash' => NULL]));
    $this->assertStringContainsString('needs no automatic repair', $this->output->fetch());

    $this->backendOf($this->index)->deleteAllIndexItems($this->index);
    $this->assertSame(0, $this->commands()->repair('acme_content', 'auto', ['hash' => NULL]));
    $this->assertStringContainsString('Queued 4 items of index acme_content', $this->output->fetch());
    $this->assertSame(4, $this->reloadIndex()->getTrackerInstance()->getRemainingItemsCount());
  }

  /**
   * Joins wrapped lines, so a message can be matched whatever the width.
   */
  protected function collapsed(string $output): string {
    return (string) preg_replace('/\s+/', ' ', $output);
  }

  /**
   * Leaves one document behind whose entity is gone, and returns its ID.
   */
  protected function makeOrphan(): string {
    $this->reloadIndex()->set('read_only', TRUE)->save();
    $ids = $this->container()->get('entity_type.manager')->getStorage(static::ENTITY_TYPE)->getQuery()->accessCheck(FALSE)->execute();
    $id = (int) reset($ids);
    $this->loadEntity($id)->delete();
    $this->reloadIndex()->set('read_only', FALSE)->save();
    return $this->itemId($id);
  }

  /**
   * Without a terminal and without --yes, a destructive repair refuses.
   *
   * Prompt libraries answer a question with its default when nobody can
   * reply; with the default "yes" that deleted documents from a script that
   * never asked for it.
   */
  public function testDestructiveRepairRefusesWithoutYesOrTerminal(): void {
    $this->makeOrphan();
    $before = $this->backendFacts($this->check($this->index))->current;
    $this->assertSame(4, $before);

    $this->assertSame(2, $this->commands()->repair('acme_content', 'delete-orphans', ['hash' => NULL]));
    $this->assertStringContainsString('no interactive terminal', implode("\n", $this->logged));
    $this->assertStringContainsString('--yes', implode("\n", $this->logged));
    $this->assertSame($before, $this->backendFacts($this->check($this->index))->current, 'Nothing was deleted.');
  }

  /**
   * With --yes the same repair runs, and only then.
   */
  public function testDestructiveRepairRunsWithYes(): void {
    $orphan = $this->makeOrphan();
    $this->assertSame(0, $this->commands(TRUE)->repair('acme_content', 'delete-orphans', ['hash' => NULL]));
    $this->assertStringContainsString('Deleted 1 orphaned document of index', $this->collapsed($this->output->fetch()));
    $report = $this->check($this->index);
    $this->assertSame(3, $this->backendFacts($report)->current);
    $this->assertNotContains($orphan, $report->samples['orphans']->examples['orphaned'] ?? []);
  }

  /**
   * A dry run says what would be deleted and deletes nothing.
   */
  public function testDryRunChangesNothing(): void {
    $this->makeOrphan();
    $this->assertSame(0, $this->commands()->repair('acme_content', 'delete-orphans', ['hash' => NULL, 'dry-run' => TRUE]));
    $this->assertStringContainsString('would delete 1 orphaned', $this->collapsed($this->output->fetch()));
    $this->assertSame(4, $this->backendFacts($this->check($this->index))->current);

    $this->backendOf($this->index)->deleteItems($this->index, [$this->itemId(2)]);
    $options = ['hash' => NULL, 'dry-run' => TRUE];
    $this->assertSame(0, $this->commands()->repair('acme_content', 'requeue-missing', $options));
    $this->assertStringContainsString('would queue 1 missing', $this->collapsed($this->output->fetch()));
    $remaining = $this->reloadIndex()->getTrackerInstance()->getRemainingItemsCount();
    $this->assertSame(0, $remaining, 'Dry run queued nothing.');
  }

  /**
   * Deleting a site hash is refused on a backend without site hashes.
   */
  public function testDeleteHashOnBackendWithoutHashesIsRefused(): void {
    $this->assertSame(1, $this->commands(TRUE)->repair('acme_content', 'delete-hash', ['hash' => 'acme7a']));
  }

}
