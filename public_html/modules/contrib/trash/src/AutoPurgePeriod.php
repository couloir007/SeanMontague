<?php

declare(strict_types=1);

namespace Drupal\trash;

/**
 * The period after which trashed entities are purged.
 *
 * Holds a parsed 'auto_purge.after' setting, a relative time such as
 * '30 days' or '15 days, 12 hours'. The purge cutoff subtracts every unit of
 * the period, and the purge time adds every unit, so both describe the same
 * length.
 */
final class AutoPurgePeriod {

  private function __construct(
    private readonly \DateInterval $interval,
  ) {}

  /**
   * Parses an auto-purge period.
   *
   * @param string $period
   *   The period, as stored in the 'auto_purge.after' setting.
   *
   * @return self|null
   *   The period, or NULL when it can't be parsed, isn't longer than zero, or
   *   has a length that depends on the date, such as 'next saturday'.
   */
  public static function fromString(string $period): ?self {
    try {
      $interval = \DateInterval::createFromDateString($period);
    }
    catch (\Exception) {
      return NULL;
    }

    // A weekday such as 'monday' gives a different length on each day it's
    // added to, so the length is measured from two days of the same month.
    $utc = new \DateTimeZone('UTC');
    $monday = new \DateTimeImmutable('2026-01-05', $utc);
    $thursday = new \DateTimeImmutable('2026-01-08', $utc);
    $length = $monday->add($interval)->getTimestamp() - $monday->getTimestamp();
    if ($length <= 0 || $thursday->add($interval)->getTimestamp() - $thursday->getTimestamp() !== $length) {
      return NULL;
    }

    return new self($interval);
  }

  /**
   * Returns the deletion time before which trashed entities are purged.
   *
   * @param int $now
   *   The current time, as a Unix timestamp.
   *
   * @return int
   *   The current time minus the period.
   */
  public function cutoff(int $now): int {
    return (new \DateTimeImmutable())->setTimestamp($now)->sub($this->interval)->getTimestamp();
  }

  /**
   * Returns when an entity that is trashed now gets purged.
   *
   * @param int $now
   *   The current time, as a Unix timestamp.
   *
   * @return int
   *   The current time plus the period.
   */
  public function end(int $now): int {
    return (new \DateTimeImmutable())->setTimestamp($now)->add($this->interval)->getTimestamp();
  }

}
