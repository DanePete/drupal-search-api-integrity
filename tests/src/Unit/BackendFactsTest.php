<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Unit;

use Drupal\search_api_integrity\Inspector\BackendFacts;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the liveness guard for documents under another site hash.
 */
#[CoversClass(BackendFacts::class)]
#[Group('search_api_integrity')]
class BackendFactsTest extends UnitTestCase {

  /**
   * Builds facts with one other hash, last written at a given time.
   */
  protected function facts(?int $last_written): BackendFacts {
    return new BackendFacts(
      available: TRUE,
      siteHashes: ['acme0a' => ['count' => 3, 'last_written' => $last_written]],
    );
  }

  /**
   * A hash counts as alive when written to recently or at an unknown time.
   */
  #[DataProvider('cases')]
  public function testHashMayBeLive(?int $last_written, int $grace, bool $expected): void {
    $this->assertSame($expected, $this->facts($last_written)->hashMayBeLive('acme0a', 100000, $grace));
  }

  /**
   * Cases: last write, grace, expected verdict.
   *
   * @return array<string, array{int|null, int, bool}>
   *   The cases.
   */
  public static function cases(): array {
    return [
      'a minute ago, a day of grace' => [99940, 86400, TRUE],
      'one second inside the grace' => [100000 - 86399, 86400, TRUE],
      'exactly at the grace' => [100000 - 86400, 86400, FALSE],
      'long ago' => [1000, 86400, FALSE],
      'unknown time is treated as alive' => [NULL, 86400, TRUE],
      'a clock ahead of ours is alive' => [100500, 86400, TRUE],
      'guard off, written just now' => [99999, 0, FALSE],
      'guard off, unknown time' => [NULL, 0, FALSE],
    ];
  }

  /**
   * A hash the backend does not list is unknown, hence treated as alive.
   */
  public function testUnlistedHash(): void {
    $this->assertTrue($this->facts(1000)->hashMayBeLive('other', 100000, 86400));
  }

}
