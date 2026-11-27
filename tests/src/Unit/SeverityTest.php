<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Unit;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\search_api_integrity\Report\Severity;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests severity ordering, parsing and mapping.
 */
#[CoversClass(Severity::class)]
#[Group('search_api_integrity')]
class SeverityTest extends UnitTestCase {

  /**
   * The worst of a list is the most severe; an empty list is OK.
   */
  public function testWorst(): void {
    $this->assertSame(Severity::Ok, Severity::worst([]));
    $this->assertSame(Severity::Warning, Severity::worst([Severity::Info, Severity::Warning, Severity::Ok]));
    $this->assertSame(Severity::Error, Severity::worst(new \ArrayIterator([Severity::Error, Severity::Info])));
  }

  /**
   * Names parse case-insensitively; unknown names are refused.
   */
  public function testFromName(): void {
    $this->assertSame(Severity::Warning, Severity::fromName(' Warning '));
    $this->assertSame(Severity::Error, Severity::fromName('error'));
    $this->expectException(\InvalidArgumentException::class);
    Severity::fromName('fatal');
  }

  /**
   * Comparison and machine names.
   */
  public function testAtLeastAndMachineName(): void {
    $this->assertTrue(Severity::Error->atLeast(Severity::Warning));
    $this->assertTrue(Severity::Warning->atLeast(Severity::Warning));
    $this->assertFalse(Severity::Info->atLeast(Severity::Warning));
    $this->assertSame('ok', Severity::Ok->machineName());
    $this->assertSame('warning', Severity::Warning->machineName());
  }

  /**
   * Each severity maps to the status report's.
   */
  #[DataProvider('providerRequirementSeverity')]
  public function testRequirementSeverity(Severity $severity, RequirementSeverity $expected): void {
    $this->assertSame($expected, $severity->requirementSeverity());
  }

  /**
   * Data for testRequirementSeverity().
   *
   * @return array<string, array{0: \Drupal\search_api_integrity\Report\Severity, 1: \Drupal\Core\Extension\Requirement\RequirementSeverity}>
   *   Cases.
   */
  public static function providerRequirementSeverity(): array {
    return [
      'ok' => [Severity::Ok, RequirementSeverity::OK],
      'info' => [Severity::Info, RequirementSeverity::Info],
      'warning' => [Severity::Warning, RequirementSeverity::Warning],
      'error' => [Severity::Error, RequirementSeverity::Error],
    ];
  }

}
