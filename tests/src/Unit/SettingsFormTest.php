<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Unit;

use Drupal\search_api_integrity\Form\SettingsForm;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the conversions between the textarea and the stored hash list.
 */
#[CoversClass(SettingsForm::class)]
#[Group('search_api_integrity')]
class SettingsFormTest extends UnitTestCase {

  /**
   * Lines become a clean list: trimmed, no blanks, no duplicates.
   */
  public function testListFromLines(): void {
    $this->assertSame(['abc123', 'def456'], SettingsForm::listFromLines("  abc123 \r\n\r\ndef456\nabc123\n"));
    $this->assertSame([], SettingsForm::listFromLines(''));
  }

  /**
   * The list becomes lines again.
   */
  public function testLinesFromList(): void {
    $this->assertSame("abc123\ndef456", SettingsForm::linesFromList(['abc123', 'def456']));
    $this->assertSame('', SettingsForm::linesFromList(NULL));
    $this->assertSame(2.5, SettingsForm::toFloat('2.5'));
  }

}
