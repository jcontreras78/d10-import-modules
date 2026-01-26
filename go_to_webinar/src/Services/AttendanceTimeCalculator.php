<?php

namespace Drupal\go_to_webinar\Services;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Component\Datetime\Time;

/**
 * Helper service to normalize GoToWebinar attendance timestamps.
 */
class AttendanceTimeCalculator {

  /**
   * Logger service.
   */
  protected LoggerChannelInterface $logger;

  /**
   * Time service.
   */
  protected Time $time;

  /**
   * Date formatter.
   */
  protected DateFormatterInterface $dateFormatter;

  /**
   * AttendanceTimeCalculator constructor.
   */
  public function __construct(LoggerChannelInterface $logger, Time $time, DateFormatterInterface $dateFormatter) {
    $this->logger = $logger;
    $this->time = $time;
    $this->dateFormatter = $dateFormatter;
  }

  /**
   * Parse a GoToWebinar "Join Time - Leave Time" string.
   *
   * @param string $raw
   *   The raw CSV string.
   * @param int $webinarStartTimestamp
   *   The webinar start timestamp (GMT).
   *
   * @return array
   *   Array with time_start, time_end, duration_minutes and raw segments.
   */
  public function calculate(string $raw, ?int $webinarStartTimestamp = NULL): array {
    $raw = trim($raw);
    if ($raw === '' || strtolower($raw) === 'n/a') {
      return [
        'time_start' => NULL,
        'time_end' => NULL,
        'minutes' => 0,
        'segments' => [],
      ];
    }

    $segments = explode(',', $raw);
    $normalizedSegments = [];
    $earliestStart = NULL;
    $latestEnd = NULL;

    foreach ($segments as $segment) {
      $segment = trim($segment);
      if ($segment === '') {
        continue;
      }
      [$times] = array_pad(explode('(', $segment, 2), 1, '');
      [$startString, $endString] = array_pad(explode('-', $times), 2, '');
      $start = strtotime(trim($startString));
      $end = strtotime(trim($endString));
      if (!$start || !$end) {
        $this->logger->warning('Unable to parse attendance segment "@segment".', ['@segment' => $segment]);
        continue;
      }
      $normalizedSegments[] = [
        'start' => $start,
        'end' => $end,
      ];
      if ($earliestStart === NULL || $start < $earliestStart) {
        $earliestStart = $start;
      }
      if ($latestEnd === NULL || $end > $latestEnd) {
        $latestEnd = $end;
      }
    }

    if ($earliestStart !== NULL && $webinarStartTimestamp && $earliestStart < $webinarStartTimestamp) {
      $earliestStart = $webinarStartTimestamp;
    }

    $minutes = 0;
    if ($earliestStart !== NULL && $latestEnd !== NULL && $latestEnd > $earliestStart) {
      $minutes = (int) round(($latestEnd - $earliestStart) / 60);
    }

    return [
      'time_start' => $earliestStart,
      'time_end' => $latestEnd,
      'minutes' => $minutes,
      'segments' => $normalizedSegments,
    ];
  }

}
