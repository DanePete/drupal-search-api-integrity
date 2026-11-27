<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Report;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * How serious a finding is.
 *
 * Ordered by integer value so that the worst of several severities is simply
 * the largest, which is what report and exit-code aggregation need.
 */
enum Severity: int {

  // Nothing is wrong.
  case Ok = 0;

  // Worth knowing; nothing to fix.
  case Info = 1;

  // Search results are, or soon will be, wrong in a limited way.
  case Warning = 2;

  // Search results are wrong now, or the check could not run.
  case Error = 3;

  /**
   * Returns the worst severity of a list, or Ok for an empty list.
   *
   * @param iterable<\Drupal\search_api_integrity\Report\Severity> $severities
   *   The severities to compare.
   */
  public static function worst(iterable $severities): self {
    $worst = self::Ok;
    foreach ($severities as $severity) {
      if ($severity->value > $worst->value) {
        $worst = $severity;
      }
    }
    return $worst;
  }

  /**
   * Parses a machine name such as "warning", as typed on the command line.
   *
   * @throws \InvalidArgumentException
   *   When the name is not a severity.
   */
  public static function fromName(string $name): self {
    foreach (self::cases() as $case) {
      if ($case->machineName() === strtolower(trim($name))) {
        return $case;
      }
    }
    throw new \InvalidArgumentException(sprintf('Unknown severity "%s". Use one of: ok, info, warning, error.', $name));
  }

  /**
   * The lower-case machine name used in JSON output and CSS classes.
   */
  public function machineName(): string {
    return strtolower($this->name);
  }

  /**
   * A human-readable label, so severity is never conveyed by color alone.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Ok => new TranslatableMarkup('OK'),
      self::Info => new TranslatableMarkup('Info'),
      self::Warning => new TranslatableMarkup('Warning'),
      self::Error => new TranslatableMarkup('Error'),
    };
  }

  /**
   * Maps to the status report severity.
   */
  public function requirementSeverity(): RequirementSeverity {
    return match ($this) {
      self::Ok => RequirementSeverity::OK,
      self::Info => RequirementSeverity::Info,
      self::Warning => RequirementSeverity::Warning,
      self::Error => RequirementSeverity::Error,
    };
  }

  /**
   * Whether this severity is at least as serious as another.
   */
  public function atLeast(self $other): bool {
    return $this->value >= $other->value;
  }

}
