<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Unit;

use Drupal\search_api_integrity\Solr\LukeFieldComparator;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the comparison of Luke schema and segment flags.
 *
 * The flag strings are copied from a Solr 9.11 Luke response before and
 * after a schema change that made writes fail.
 */
#[CoversClass(LukeFieldComparator::class)]
#[Group('search_api_integrity')]
class LukeFieldComparatorTest extends UnitTestCase {

  /**
   * Offsets dropped from the schema while segments still hold them.
   */
  public function testOffsetsRemovedFromSchema(): void {
    $conflicts = LukeFieldComparator::conflicts([
      'tm_X3b_en_title' => [
        'type' => 'text_en',
        'schema' => 'ITS-UMV-----------',
        'dynamicBase' => 'tm_X3b_en_*',
        'index' => 'ITS---V------H----',
        'docs' => 2,
      ],
    ]);
    $this->assertCount(1, $conflicts);
    $this->assertSame('tm_X3b_en_title', $conflicts[0]['field']);
    $this->assertSame('text_en', $conflicts[0]['type']);
    $this->assertSame(['H' => 'index'], $conflicts[0]['flags']);
  }

  /**
   * Term vectors and norms must match too; both sides are named.
   */
  public function testTermVectorsAndNorms(): void {
    $conflicts = LukeFieldComparator::conflicts([
      'tm_X3b_en_body' => ['schema' => 'ITS-UM-------H----', 'index' => 'ITS---V------H----'],
      'ts_X3b_en_label' => ['schema' => 'ITS-U-V---O--H----', 'index' => 'ITS---V------H----'],
    ]);
    $this->assertSame(['V' => 'index'], $conflicts[0]['flags']);
    $this->assertSame(['O' => 'schema'], $conflicts[1]['flags']);
  }

  /**
   * Flags Luke derives differently on each side are ignored.
   */
  public function testHealthyFieldsAreNotConflicts(): void {
    $this->assertSame([], LukeFieldComparator::conflicts([
      // A string field: doc values only show on the schema side, tokenized
      // only on the stored-field side.
      'id' => ['type' => 'string', 'schema' => 'I-SDU-----OF------', 'index' => 'ITS-------OF------'],
      'tm_X3b_en_title' => ['schema' => 'ITS-UMV------H----', 'index' => 'ITS---V------H----'],
    ]));
  }

  /**
   * Unstored fields, fields without terms and junk are skipped.
   */
  public function testFieldsWithoutFlagsAreSkipped(): void {
    $this->assertSame([], LukeFieldComparator::conflicts([
      'hash' => ['type' => 'string', 'schema' => 'I--DU-----OF------', 'index' => '(unstored field)'],
      'timestamp' => ['type' => 'pdate', 'schema' => 'I--DU-----OF------', 'docs' => 0],
      'broken' => 'not an array',
      'no_schema' => ['index' => 'ITS---V------H----'],
      // Not indexed by the schema any more: nothing new reaches the field.
      'retired' => ['schema' => '--S---------------', 'index' => 'ITS---V------H----'],
    ]));
  }

  /**
   * Flag strings are recognized; placeholders are not.
   */
  public function testIsFlagString(): void {
    $this->assertTrue(LukeFieldComparator::isFlagString('ITS-UMV------H----'));
    $this->assertFalse(LukeFieldComparator::isFlagString('(unstored field)'));
    $this->assertFalse(LukeFieldComparator::isFlagString(''));
  }

}
