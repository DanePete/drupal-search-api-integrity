<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Unit;

use Drupal\search_api_integrity\Repair\RepairType;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests repair metadata and the Drush commands printed for findings.
 */
#[CoversClass(RepairType::class)]
#[Group('search_api_integrity')]
class RepairTypeTest extends UnitTestCase {

  /**
   * Only the deleting repairs are destructive; Search API owns one repair.
   */
  public function testClassification(): void {
    $this->assertTrue(RepairType::DeleteHash->isDestructive());
    $this->assertTrue(RepairType::DeleteOrphans->isDestructive());
    $this->assertFalse(RepairType::Reindex->isDestructive());
    $this->assertFalse(RepairType::RequeueMissing->isDestructive());
    $this->assertFalse(RepairType::RebuildTracker->isOwn());
    $this->assertTrue(RepairType::Reindex->isOwn());
  }

  /**
   * Commands quote their arguments, so hostile IDs cannot inject.
   */
  public function testDrushCommand(): void {
    $this->assertSame("drush search-api-integrity:repair 'acme_content' delete-hash --hash='x7k2p9'", RepairType::DeleteHash->drushCommand('acme_content', ['hash' => 'x7k2p9']));
    $this->assertSame("drush search-api-integrity:repair 'acme_content' reindex", RepairType::Reindex->drushCommand('acme_content'));
    $this->assertSame("drush search-api:rebuild-tracker 'acme_content'", RepairType::RebuildTracker->drushCommand('acme_content'));
    $this->assertSame("drush search-api-integrity:repair 'a'\''b' requeue-missing", RepairType::RequeueMissing->drushCommand("a'b"));
  }

  /**
   * The route and Drush values are stable.
   */
  public function testValues(): void {
    $this->assertSame(
      ['delete-hash', 'reindex', 'requeue-missing', 'delete-orphans', 'rebuild-tracker'],
      array_map(static fn (RepairType $type): string => $type->value, RepairType::cases()),
    );
  }

}
