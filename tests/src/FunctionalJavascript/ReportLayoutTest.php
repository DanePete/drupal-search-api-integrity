<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\FunctionalJavascript;

use Drupal\entity_test\Entity\EntityTestMulRevChanged;
use Drupal\entity_test\EntityTestHelper;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\search_api\Entity\Index;
use Drupal\search_api_integrity\Render\ReportBuilder;
use Drupal\Tests\search_api_integrity\Traits\IndexHelperTrait;
use Drupal\Tests\search_api_integrity\Traits\UiServerTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the report in a real browser: layout at phone width, keyboard use.
 *
 * The module ships no JavaScript of its own; this covers what only a
 * browser can show: that wide tables scroll inside focusable regions rather
 * than widening the page, that those regions show focus, and that the
 * batch-driven repair completes through Drupal's progress page.
 */
#[CoversClass(ReportBuilder::class)]
#[Group('search_api_integrity')]
#[RunTestsInSeparateProcesses]
class ReportLayoutTest extends WebDriverTestBase {

  use IndexHelperTrait;
  use UiServerTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'search_api',
    'search_api_integrity',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $themes = $this->adminThemes();
    $this->useAdminTheme((string) end($themes));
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
    for ($i = 1; $i <= 6; $i++) {
      EntityTestMulRevChanged::create(['name' => "Northwind item $i", 'type' => 'item'])->save();
    }
    $index->indexItems();
    // One document goes missing and two become orphans.
    $this->backendOf($index)->deleteItems($index, ['entity:entity_test_mulrev_changed/6:en']);
    $index->set('read_only', TRUE)->save();
    $storage = \Drupal::entityTypeManager()->getStorage('entity_test_mulrev_changed');
    $storage->delete($storage->loadMultiple([1, 2]));
    $this->loadIndex()->set('read_only', FALSE)->save();
    $this->drupalLogin($this->drupalCreateUser([
      'administer search_api',
      'access administration pages',
      'view the administration theme',
    ]));
  }

  /**
   * At phone width the page does not scroll sideways; tables do.
   *
   * Runs in every admin theme core ships: Claro and Default Admin on Drupal
   * 11, Default Admin alone on Drupal 12, which no longer includes Claro.
   */
  public function testPhoneWidthLayoutAndKeyboard(): void {
    foreach ($this->adminThemes() as $theme) {
      $this->useAdminTheme($theme);
      foreach (['desktop' => 1280, 'phone' => 360] as $name => $width) {
        $this->getSession()->resizeWindow($width, 900);
        $this->drupalGet('/admin/config/search/search-api/index/acme_content/integrity');
        $this->assertSession()->waitForElementVisible('css', '.search-api-integrity-findings');
        $this->assertSession()->pageTextContains('Warning:');
        if ($this->htmlOutputDirectory) {
          // Kept for the design review (MODULE_TEST_KEEP=1 keeps the folder).
          $this->createScreenshot($this->htmlOutputDirectory . "/search_api_integrity_report_{$theme}_$name.png");
        }

        $overflow = $this->getSession()->evaluateScript('document.documentElement.scrollWidth - document.documentElement.clientWidth');
        $this->assertLessThanOrEqual(1, $overflow, "The $name page does not scroll sideways in $theme.");
      }

      // Each table sits in a labeled region the keyboard can reach and scroll.
      $regions = $this->getSession()->getPage()->findAll('css', '.search-api-integrity-scroll[role="region"][tabindex="0"]');
      $this->assertGreaterThanOrEqual(2, count($regions));
      $this->assertSame('Findings', $regions[0]->getAttribute('aria-label'));
      $this->getSession()->executeScript('document.querySelector(".search-api-integrity-scroll").focus();');
      $focus = $this->getSession()->evaluateScript('(function () { var el = document.activeElement; var s = getComputedStyle(el); return [el.className, s.outlineStyle, s.outlineWidth]; })()');
      $this->assertStringContainsString('search-api-integrity-scroll', $focus[0]);
      $this->assertNotSame('none', $focus[1], "Focus is visible on the scroll region in $theme.");

      // Severity is written out, not only colored.
      $labels = $this->getSession()->evaluateScript('Array.from(document.querySelectorAll(".search-api-integrity-severity")).map(function (el) { return el.textContent.trim(); })');
      $this->assertContains('Warning', $labels);
    }
  }

  /**
   * The orphan repair runs through the batch progress page to the end.
   */
  public function testRepairBatchCompletes(): void {
    $this->drupalGet('/admin/config/search/search-api/index/acme_content/integrity/repair/delete-orphans');
    $this->getSession()->getPage()->pressButton('Delete orphaned documents');
    $this->assertSession()->waitForText('Deleted 2 orphaned documents', 20000);
    $this->assertSession()->pageTextContains('Deleted 2 orphaned documents (5 checked).');
    $this->assertSession()->pageTextNotContains('belong to items that no longer exist');
  }

  /**
   * Returns the admin themes this core ships, oldest first.
   *
   * @return list<string>
   *   Theme machine names.
   */
  protected function adminThemes(): array {
    $available = $this->container->get('extension.list.theme')->getList();
    $themes = array_values(array_filter(['claro', 'default_admin'], fn (string $theme): bool => isset($available[$theme])));
    $this->assertNotEmpty($themes, 'Core ships an admin theme.');
    return $themes;
  }

  /**
   * Installs a theme and makes it the admin theme.
   */
  protected function useAdminTheme(string $theme): void {
    $this->container->get('theme_installer')->install([$theme]);
    $this->config('system.theme')->set('admin', $theme)->save();
  }

}
