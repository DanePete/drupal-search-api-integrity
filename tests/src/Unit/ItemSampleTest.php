<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Unit;

use Drupal\search_api_integrity\Report\ItemSample;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the sample estimates and their confidence bound.
 */
#[CoversClass(ItemSample::class)]
#[Group('search_api_integrity')]
class ItemSampleTest extends UnitTestCase {

  /**
   * Hits in a partial sample are extrapolated to the population.
   */
  public function testEstimate(): void {
    $sample = new ItemSample(100000, 200, ['missing' => 3]);
    $this->assertSame(1500, $sample->estimate('missing'));
    $this->assertEqualsWithDelta(1.5, $sample->percent('missing'), 0.0001);
    $this->assertSame(0, $sample->estimate('orphaned'));
    $this->assertFalse($sample->isExhaustive());
  }

  /**
   * An exhaustive sample reports exact counts, with no bound.
   */
  public function testExhaustiveSample(): void {
    $sample = new ItemSample(12, 12, ['missing' => 2]);
    $this->assertTrue($sample->isExhaustive());
    $this->assertSame(2, $sample->estimate('missing'));
    $this->assertNull($sample->upperBoundPercent('missing'));
    $this->assertNull((new ItemSample(12, 12, ['missing' => 0]))->upperBoundPercent('missing'));
  }

  /**
   * Zero hits in n draws bound the true rate below 3/n (rule of three).
   */
  public function testRuleOfThreeBound(): void {
    $this->assertEqualsWithDelta(1.5, (new ItemSample(100000, 200, ['missing' => 0]))->upperBoundPercent('missing'), 0.0001);
    $this->assertEqualsWithDelta(100.0, (new ItemSample(100, 2))->upperBoundPercent('missing'), 0.0001);
    // Once something was seen, the estimate speaks instead of a bound.
    $this->assertNull((new ItemSample(100000, 200, ['missing' => 1]))->upperBoundPercent('missing'));
  }

  /**
   * An empty sample never divides by zero.
   */
  public function testEmptySample(): void {
    $sample = new ItemSample(0, 0);
    $this->assertSame(0, $sample->estimate('missing'));
    $this->assertSame(0.0, $sample->percent('missing'));
    $this->assertNull($sample->upperBoundPercent('missing'));
    $this->assertSame([
      'population' => 0,
      'sampled' => 0,
      'exhaustive' => TRUE,
      'counts' => [],
      'estimates' => [],
      'examples' => [],
    ], $sample->export());
  }

  /**
   * The array form carries estimates for every counted outcome.
   */
  public function testToArray(): void {
    $data = (new ItemSample(1000, 100, ['orphaned' => 5, 'untracked' => 0], ['orphaned' => ['entity:node/1:en']]))->export();
    $this->assertSame(['orphaned' => 50, 'untracked' => 0], $data['estimates']);
    $this->assertSame(['orphaned' => ['entity:node/1:en']], $data['examples']);
    $this->assertFalse($data['exhaustive']);
  }

}
