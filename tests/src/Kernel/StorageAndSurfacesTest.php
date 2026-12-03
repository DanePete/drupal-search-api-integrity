<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Check\IntegrityChecker;
use Drupal\search_api_integrity\Hook\SearchApiIntegrityHooks;
use Drupal\search_api_integrity\Hook\SearchApiIntegrityRequirements;
use Drupal\search_api_integrity\Render\ReportBuilder;
use Drupal\search_api_integrity\Report\IndexReport;
use Drupal\search_api_integrity\Report\ReportStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;

/**
 * Tests stored reports, the status report, cron, logging and uninstall.
 */
#[CoversClass(ReportStore::class)]
#[CoversClass(SearchApiIntegrityHooks::class)]
#[CoversClass(SearchApiIntegrityRequirements::class)]
#[Group('search_api_integrity')]
#[RunTestsInSeparateProcesses]
class StorageAndSurfacesTest extends IntegrityKernelTestBase {

  /**
   * The index under test.
   */
  protected IndexInterface $index;

  /**
   * Messages logged to the module's channel.
   *
   * @var list<array{level: mixed, message: string}>
   */
  protected array $logged = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createDatabaseServer();
    $this->index = $this->createIndex('acme_db');
    $this->createEntities(3);
    $this->indexAll($this->index);
    $logged = &$this->logged;
    $this->container()->get('logger.channel.search_api_integrity')->addLogger(new class($logged) extends AbstractLogger {

      /**
       * Constructs the logger.
       *
       * @param list<array{level: mixed, message: string}> $logged
       *   Where to record messages.
       */
      public function __construct(protected array &$logged) {}

      /**
       * {@inheritdoc}
       */
      public function log($level, \Stringable|string $message, array $context = []): void {
        $replacements = array_map('strval', array_filter($context, 'is_scalar'));
        $this->logged[] = ['level' => $level, 'message' => strtr((string) $message, $replacements)];
      }

    });
  }

  /**
   * Stored reports are only trusted in the environment that made them.
   */
  public function testReportsAreTiedToTheEnvironment(): void {
    $store = $this->container()->get(ReportStore::class);
    $checker = $this->container()->get(IntegrityChecker::class);
    $report = $checker->checkAndStore($this->reloadIndex());
    $this->assertSame($report->checkedAt, $store->get($this->reloadIndex())?->checkedAt);
    $this->assertFalse($store->isFromElsewhere($this->reloadIndex()));

    // Pointing the server elsewhere (as settings.php does per environment)
    // makes the stored report another environment's.
    $server = $this->serverOf($this->reloadIndex());
    $config = $server->getBackendConfig();
    $config['min_chars'] = 4;
    $server->setBackendConfig($config)->save();
    $this->assertNull($store->get($this->reloadIndex()));
    $this->assertTrue($store->isFromElsewhere($this->reloadIndex()));
    $this->assertNotNull($store->getAny('acme_content'));

    // Garbage in storage (an older module version) is ignored.
    $this->container()->get('keyvalue')->get(ReportStore::COLLECTION)->set('acme_content', ['not' => 'a report']);
    $this->assertNull($store->getAny('acme_content'));

    // Deleting the index deletes its report.
    $checker->checkAndStore($this->reloadIndex());
    $this->reloadIndex()->delete();
    $this->assertNull($store->getAny('acme_content'));
  }

  /**
   * The status report checks live when nothing was checked here, and sums up.
   */
  public function testStatusReport(): void {
    $requirements = $this->container()->get('class_resolver')->getInstanceFromDefinition(SearchApiIntegrityRequirements::class);

    $this->config('search_api_integrity.settings')->set('status_report_live_limit', 0)->save();
    $entry = $requirements->runtime()['search_api_integrity'];
    $this->assertSame(RequirementSeverity::Warning, $entry['severity']);
    $this->assertSame('Not checked in this environment yet', (string) $entry['value']);

    $this->config('search_api_integrity.settings')->set('status_report_live_limit', 5)->save();
    $entry = $requirements->runtime()['search_api_integrity'];
    $this->assertSame(RequirementSeverity::OK, $entry['severity']);
    $this->assertMatchesRegularExpression('/^The index agrees with its backend \(checked .+ ago\)$/', (string) $entry['value']);
    $this->assertArrayNotHasKey('description', $entry);

    // Break the index; the stored report is current, so the status report
    // keeps showing it until the next check.
    $this->backendOf($this->index)->deleteAllIndexItems($this->index);
    $this->container()->get(IntegrityChecker::class)->checkAndStore($this->reloadIndex());
    $entry = $requirements->runtime()['search_api_integrity'];
    $this->assertSame(RequirementSeverity::Error, $entry['severity']);
    $this->assertSame('1 of 1 indexes has problems', (string) $entry['value']);
    $description = (string) $this->container()->get('renderer')->renderInIsolation($entry['description']);
    $this->assertStringContainsString('Acme content', $description);
    $this->assertStringContainsString('backend_empty', $description);
  }

  /**
   * No indexes, no entry.
   */
  public function testStatusReportWithoutIndexes(): void {
    $this->reloadIndex()->delete();
    $requirements = $this->container()->get('class_resolver')->getInstanceFromDefinition(SearchApiIntegrityRequirements::class);
    $this->assertSame([], $requirements->runtime());
  }

  /**
   * Cron checks on its interval, and at once when an index is unchecked.
   */
  public function testCron(): void {
    $store = $this->container()->get(ReportStore::class);
    $hooks = $this->container()->get('class_resolver')->getInstanceFromDefinition(SearchApiIntegrityHooks::class);
    $state = $this->container()->get('state');

    // Unchecked here: checked on the next run, whatever the last run says.
    $state->set(SearchApiIntegrityHooks::LAST_CRON, $this->container()->get('datetime.time')->getRequestTime());
    $hooks->cron();
    $first = $store->get($this->reloadIndex());
    $this->assertNotNull($first);

    // Checked and within the interval: nothing happens.
    $store->save(new IndexReport(
      indexId: $first->indexId,
      indexLabel: $first->indexLabel,
      serverId: $first->serverId,
      inspectorId: $first->inspectorId,
      checkedAt: 1,
      durationMs: 0,
      fingerprint: $first->fingerprint,
      tracker: $first->tracker,
      content: $first->content,
      backend: $first->backend,
      samples: $first->samples,
      findings: $first->findings,
    ));
    $hooks->cron();
    $unchanged = $store->get($this->reloadIndex());
    $this->assertNotNull($unchanged);
    $this->assertSame(1, $unchanged->checkedAt);

    // Interval passed: checked again.
    $state->set(SearchApiIntegrityHooks::LAST_CRON, 0);
    $hooks->cron();
    $rechecked = $store->get($this->reloadIndex());
    $this->assertNotNull($rechecked);
    $this->assertNotSame(1, $rechecked->checkedAt);

    // Disabled: never.
    $this->config('search_api_integrity.settings')->set('cron_interval', 0)->save();
    $store->deleteAll();
    $hooks->cron();
    $this->assertNull($store->get($this->reloadIndex()));
  }

  /**
   * Changes in health are logged once, not on every check.
   */
  public function testHealthChangesAreLoggedOnce(): void {
    $checker = $this->container()->get(IntegrityChecker::class);
    $checker->checkAndStore($this->reloadIndex());
    $this->assertSame([], $this->logged, 'A healthy first check logs nothing.');

    $this->backendOf($this->index)->deleteAllIndexItems($this->index);
    $checker->checkAndStore($this->reloadIndex());
    $checker->checkAndStore($this->reloadIndex());
    $this->assertCount(1, $this->logged);
    $this->assertSame(RfcLogLevel::ERROR, $this->logged[0]['level']);
    $this->assertStringContainsString('backend_empty', $this->logged[0]['message']);

    $this->reloadIndex()->reindex();
    $this->indexAll($this->reloadIndex());
    $checker->checkAndStore($this->reloadIndex());
    $this->assertCount(2, $this->logged);
    $this->assertStringContainsString('passed its integrity check again', $this->logged[1]['message']);
  }

  /**
   * Uninstalling removes stored reports and state; config goes with core.
   */
  public function testUninstallCleansUp(): void {
    // The user module cleans its data table on every uninstall.
    $this->installSchema('user', ['users_data']);
    $this->container()->get(IntegrityChecker::class)->checkAndStore($this->reloadIndex());
    $this->container()->get('state')->set(SearchApiIntegrityHooks::LAST_CRON, 123);
    $this->container()->get('module_installer')->uninstall(['search_api_integrity_test', 'search_api_integrity']);

    $this->assertSame([], $this->container()->get('keyvalue')->get(ReportStore::COLLECTION)->getAll());
    $this->assertNull($this->container()->get('state')->get(SearchApiIntegrityHooks::LAST_CRON));
    $this->assertTrue($this->container()->get('config.factory')->get('search_api_integrity.settings')->isNew());
  }

  /**
   * Stores a copy of a report that claims to have been made at another time.
   */
  protected function storeAged(IndexReport $report, int $checked_at): void {
    $this->container()->get(ReportStore::class)->save(new IndexReport(
      indexId: $report->indexId,
      indexLabel: $report->indexLabel,
      serverId: $report->serverId,
      inspectorId: $report->inspectorId,
      checkedAt: $checked_at,
      durationMs: $report->durationMs,
      fingerprint: $report->fingerprint,
      tracker: $report->tracker,
      content: $report->content,
      backend: $report->backend,
      samples: $report->samples,
      findings: $report->findings,
    ));
  }

  /**
   * A stored all-clear ages: an old one is not shown as the current state.
   */
  public function testOldReportIsNotTrusted(): void {
    $store = $this->container()->get(ReportStore::class);
    $settings = $this->config('search_api_integrity.settings');
    $now = $this->container()->get('datetime.time')->getCurrentTime();

    // The limit follows the schedule: three missed intervals, or a day.
    $settings->set('cron_interval', 3600)->save();
    $this->assertSame(10800, $store->maxAge());
    $settings->set('cron_interval', 600)->save();
    $this->assertSame(3600, $store->maxAge(), 'Never under an hour.');
    $settings->set('cron_interval', 0)->save();
    $this->assertSame(86400, $store->maxAge());

    $report = $this->container()->get(IntegrityChecker::class)->checkAndStore($this->reloadIndex());
    $this->assertFalse($store->isStale($report));
    $this->storeAged($report, $now - 86400 - 60);
    $old = $store->get($this->reloadIndex());
    $this->assertNotNull($old);
    $this->assertTrue($store->isStale($old));

    // With live checks off, the status report calls it what it is.
    $settings->set('status_report_live_limit', 0)->save();
    $requirements = $this->container()->get('class_resolver')->getInstanceFromDefinition(SearchApiIntegrityRequirements::class);
    $entry = $requirements->runtime()['search_api_integrity'];
    $this->assertSame(RequirementSeverity::Warning, $entry['severity']);
    $this->assertSame('Not checked recently', (string) $entry['value']);
    $description = (string) $this->container()->get('renderer')->renderInIsolation($entry['description']);
    $this->assertStringContainsString('Not checked recently enough to trust', $description);
    $this->assertStringContainsString('Acme content (last checked', $description);

    // With live checks on, it is checked afresh instead.
    $settings->set('status_report_live_limit', 5)->save();
    $entry = $requirements->runtime()['search_api_integrity'];
    $this->assertSame(RequirementSeverity::OK, $entry['severity']);
    $fresh = $store->get($this->reloadIndex());
    $this->assertNotNull($fresh);
    $this->assertFalse($store->isStale($fresh));
  }

  /**
   * The status report stops starting live checks when its time is spent.
   */
  public function testStatusReportStopsCheckingWhenTimeIsSpent(): void {
    $container = $this->container();
    $out_of_time = new class(
      $container->get(IntegrityChecker::class),
      $container->get(ReportStore::class),
      $container->get('config.factory'),
      $container->get('entity_type.manager'),
      $container->get('date.formatter'),
    ) extends SearchApiIntegrityRequirements {

      /**
       * {@inheritdoc}
       */
      protected function liveCheckTimeBudget(): float {
        return -1.0;
      }

    };
    $entry = $out_of_time->runtime()['search_api_integrity'];
    $this->assertSame('Not checked in this environment yet', (string) $entry['value']);
    $this->assertSame(RequirementSeverity::Warning, $entry['severity']);
    $this->assertNull($container->get(ReportStore::class)->get($this->reloadIndex()), 'No live check was started.');
  }

  /**
   * A checking run with a budget leaves late indexes for the next run.
   */
  public function testCheckAllWithBudgetTakesOldestFirst(): void {
    $this->createIndex('acme_db', ['id' => 'acme_second', 'name' => 'Acme second']);
    $checker = $this->container()->get(IntegrityChecker::class);

    // Nothing is ever checked before the budget runs out: one index a run,
    // and the run after that is the other one, not the same one again.
    $first = $checker->checkAll(NULL, TRUE, 0.0);
    $this->assertSame(['acme_content'], array_keys($first));
    $second = $checker->checkAll(NULL, TRUE, 0.0);
    $this->assertSame(['acme_second'], array_keys($second));

    // Without a budget, everything is checked.
    $this->assertSame(['acme_content', 'acme_second'], array_keys($checker->checkAll()));
  }

  /**
   * Cron whose budget runs out keeps its schedule, so the next run goes on.
   */
  public function testCronKeepsScheduleWhenBudgetRunsOut(): void {
    $this->createIndex('acme_db', ['id' => 'acme_second', 'name' => 'Acme second']);
    $container = $this->container();
    $hooks = new class(
      $container->get(IntegrityChecker::class),
      $container->get(ReportStore::class),
      $container->get('config.factory'),
      $container->get('entity_type.manager'),
      $container->get('state'),
      $container->get('datetime.time'),
      $container->get('keyvalue'),
    ) extends SearchApiIntegrityHooks {

      /**
       * {@inheritdoc}
       */
      protected function cronTimeBudget(): float {
        return 0.0;
      }

    };
    $store = $container->get(ReportStore::class);
    $state = $container->get('state');

    $hooks->cron();
    $this->assertNotNull($store->get($this->reloadIndex('acme_content')));
    $this->assertNull($store->get($this->reloadIndex('acme_second')), 'Out of budget after one index.');
    $this->assertSame(0, (int) $state->get(SearchApiIntegrityHooks::LAST_CRON, 0), 'The schedule did not advance.');

    $hooks->cron();
    $this->assertNotNull($store->get($this->reloadIndex('acme_second')));
  }

  /**
   * An index with only notes is not announced as an all-clear.
   */
  public function testInfoSummaryDoesNotReadAsAllClear(): void {
    $this->installConfig(['system']);
    $this->reloadIndex()->set('status', FALSE)->save();
    $index = $this->reloadIndex();
    $report = $this->container()->get(IntegrityChecker::class)->check($index);
    $this->assertSame(['index_disabled'], array_map(static fn ($finding): string => $finding->code, $report->findings));

    $build = $this->container()->get(ReportBuilder::class)->buildIndexReport($index, $report);
    $status = (string) $build['summary']['status']['#value'];
    $this->assertStringContainsString('not everything could be checked', $status);
    $this->assertStringContainsString('search-api-integrity-summary--info', implode(' ', $build['summary']['#attributes']['class']));
  }

  /**
   * The status report does not call an info-only check an agreement.
   *
   * A read-only index is never compared with its backend, so "agrees with
   * its backend" would claim a check that did not happen.
   */
  public function testStatusReportInfoIsNotAnAgreement(): void {
    $this->reloadIndex()->set('read_only', TRUE)->save();
    $this->assertSame(['read_only'], $this->codes($this->container()->get(IntegrityChecker::class)->checkAndStore($this->reloadIndex())));
    $requirements = $this->container()->get('class_resolver')->getInstanceFromDefinition(SearchApiIntegrityRequirements::class);
    $entry = $requirements->runtime()['search_api_integrity'];
    $this->assertSame(RequirementSeverity::OK, $entry['severity']);
    $this->assertStringNotContainsString('agrees', (string) $entry['value']);
    $this->assertStringContainsString('not everything could be checked', (string) $entry['value']);
    $description = (string) $this->container()->get('renderer')->renderInIsolation($entry['description']);
    $this->assertStringContainsString('Acme content', $description);
    $this->assertStringContainsString('read_only', $description);
  }

  /**
   * Index labels in the "not checked recently" list are escaped once.
   */
  public function testStaleReportLabelIsEscapedOnce(): void {
    $this->reloadIndex()->set('name', 'Acme & Northwind <docs>')->save();
    $report = $this->container()->get(IntegrityChecker::class)->checkAndStore($this->reloadIndex());
    $this->storeAged($report, $this->container()->get('datetime.time')->getCurrentTime() - 86400 * 2);
    $this->config('search_api_integrity.settings')->set('status_report_live_limit', 0)->save();
    $requirements = $this->container()->get('class_resolver')->getInstanceFromDefinition(SearchApiIntegrityRequirements::class);
    $entry = $requirements->runtime()['search_api_integrity'];
    $description = (string) $this->container()->get('renderer')->renderInIsolation($entry['description']);
    $this->assertStringContainsString('Acme &amp; Northwind &lt;docs&gt; (last checked', $description);
    $this->assertStringNotContainsString('&amp;amp;', $description);
    $this->assertStringNotContainsString('<docs>', $description);
  }

  /**
   * Uninstalling also removes a scan claim a killed scan left behind.
   */
  public function testUninstallRemovesScanClaims(): void {
    $this->installSchema('user', ['users_data']);
    $state = $this->container()->get('state');
    $state->set('search_api_integrity.scan.acme_content', ['token' => 'x', 'time' => 1]);
    $state->set('some_other_module.setting', 'kept');
    $this->container()->get('module_installer')->uninstall(['search_api_integrity_test', 'search_api_integrity']);
    $this->assertNull($this->container()->get('state')->get('search_api_integrity.scan.acme_content'));
    $this->assertSame('kept', $this->container()->get('state')->get('some_other_module.setting'));
  }

}
