<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_integrity\Kernel;

use Drupal\Component\Datetime\Time;

/**
 * A clock that moves on by a fixed step each time the current time is read.
 *
 * Lets a kernel test cross a time boundary between two reads that would
 * otherwise happen within the same second, deterministically. Reads the
 * system clock until start() is called.
 */
class SteppingTime extends Time {

  /**
   * The time the next read returns, or NULL to read the system clock.
   */
  protected static ?int $next = NULL;

  /**
   * Seconds added after each read.
   */
  protected static int $step = 0;

  /**
   * Makes the next read return $start, and each later one $step more.
   */
  public static function start(int $start, int $step): void {
    static::$next = $start;
    static::$step = $step;
  }

  /**
   * Goes back to the system clock.
   */
  public static function stop(): void {
    static::$next = NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime() {
    if (static::$next === NULL) {
      return parent::getCurrentTime();
    }
    $now = static::$next;
    static::$next += static::$step;
    return $now;
  }

}
