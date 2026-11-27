<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api_integrity\Inspector\BackendFacts;
use Drupal\search_api_integrity\Plugin\search_api_integrity\inspector\GenericInspector;
use Drupal\search_api_integrity\Plugin\search_api_integrity\inspector\SolrInspector;
use Drupal\search_api_integrity\Repair\RepairType;
use Drupal\search_api_integrity\Report\Finding;
use Drupal\search_api_integrity\Report\IndexReport;
use Drupal\search_api_integrity\Report\ItemSample;
use Drupal\search_api_integrity\Report\Severity;
use Drupal\search_api_integrity\Report\TrackerFacts;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests report aggregation and the JSON shape scripts rely on.
 */
#[CoversClass(IndexReport::class)]
#[CoversClass(Finding::class)]
#[CoversClass(BackendFacts::class)]
#[Group('search_api_integrity')]
class IndexReportTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * Builds a report with the given findings.
   *
   * @param list<\Drupal\search_api_integrity\Report\Finding> $findings
   *   The findings.
   */
  protected function report(array $findings): IndexReport {
    return new IndexReport(
      indexId: 'acme_content',
      indexLabel: 'Acme content',
      serverId: 'acme_solr',
      inspectorId: 'solr',
      checkedAt: 1790000000,
      durationMs: 42,
      fingerprint: 'abc',
      tracker: new TrackerFacts(10, 10, 0, NULL, ['entity:node' => ['total' => 10, 'indexed' => 10]]),
      content: ['total' => 10, 'datasources' => ['entity:node' => 10]],
      backend: new BackendFacts(
        available: TRUE,
        visible: 20,
        current: 10,
        siteHash: 'cur123',
        filtersBySiteHash: FALSE,
        siteHashes: [
          'cur123' => ['count' => 10, 'last_written' => NULL],
          'old456' => ['count' => 10, 'last_written' => 1700000000],
        ],
        collectionTotal: 20,
        endpoint: 'http://solr.example.test:8983/solr/acme/',
      ),
      samples: ['missing' => new ItemSample(10, 10, ['missing' => 0])],
      findings: $findings,
    );
  }

  /**
   * Severity is the worst finding's; findings sort worst first.
   */
  public function testSeverityAndOrdering(): void {
    $this->assertSame(Severity::Ok, $this->report([])->severity());
    $report = $this->report([
      new Finding('rejected_items', Severity::Info, new TranslatableMarkup('Info')),
      new Finding('stale_hash', Severity::Error, new TranslatableMarkup('Stale'), [], RepairType::DeleteHash, ['hash' => 'old456']),
      new Finding('orphans', Severity::Warning, new TranslatableMarkup('Orphans')),
    ]);
    $this->assertSame(Severity::Error, $report->severity());
    $codes = array_map(static fn (Finding $f): string => $f->code, $report->findingsAtLeast(Severity::Warning));
    $this->assertSame(['stale_hash', 'orphans'], $codes);
    $this->assertSame('orphans', $report->getFinding('orphans')?->code);
    $this->assertNull($report->getFinding('nope'));
  }

  /**
   * The JSON shape: plain strings, repair commands, nested facts.
   */
  public function testToArray(): void {
    $data = $this->report([
      new Finding('stale_hash', Severity::Error, new TranslatableMarkup('<em>@count</em> stale', ['@count' => 10]), ['hash' => 'old456'], RepairType::DeleteHash, ['hash' => 'old456']),
    ])->export();
    $this->assertSame('acme_content', $data['index']);
    $this->assertSame('error', $data['status']);
    $this->assertSame(gmdate('c', 1790000000), $data['checked']);
    $this->assertSame(10, $data['tracker']['indexed']);
    $this->assertSame(20, $data['backend']['visible']);
    $this->assertSame(10, $data['backend']['site_hashes']['old456']['count']);
    $this->assertSame(10, $data['samples']['missing']['sampled']);
    $finding = $data['findings'][0];
    $this->assertSame('stale_hash', $finding['code']);
    $this->assertSame('error', $finding['severity']);
    // Markup is stripped from the machine-readable message.
    $this->assertSame('10 stale', $finding['message']);
    $this->assertSame('delete-hash', $finding['repair']['id']);
    $this->assertTrue($finding['repair']['destructive']);
    $this->assertSame("drush search-api-integrity:repair 'acme_content' delete-hash --hash='old456'", $finding['repair']['command']);
    $this->assertNotFalse(json_encode($data));
  }

  /**
   * Error messages never carry credentials from connection URLs.
   */
  public function testSafeMessageStripsCredentials(): void {
    $message = GenericInspector::safeMessage(new \RuntimeException('Solr HTTP error: http://admin:swordfish@solr.example.test:8983/solr/acme/select failed'));
    $this->assertStringNotContainsString('swordfish', $message);
    $this->assertStringContainsString('http://solr.example.test:8983/solr/acme/select', $message);
    $this->assertSame(\RuntimeException::class, GenericInspector::safeMessage(new \RuntimeException('')));
    $this->assertLessThanOrEqual(500, mb_strlen(GenericInspector::safeMessage(new \RuntimeException(str_repeat('x', 2000)))));
  }

  /**
   * Solr dates arrive as ISO strings or epoch milliseconds.
   */
  public function testParseSolrDate(): void {
    $this->assertSame(1735787045, SolrInspector::parseSolrDate('2025-01-02T03:04:05Z'));
    $this->assertSame(1735787045, SolrInspector::parseSolrDate(1735787045000));
    $this->assertSame(1735787045, SolrInspector::parseSolrDate(1735787045));
    $this->assertNull(SolrInspector::parseSolrDate(NULL));
    $this->assertNull(SolrInspector::parseSolrDate(''));
    $this->assertNull(SolrInspector::parseSolrDate('not a date'));
  }

}
