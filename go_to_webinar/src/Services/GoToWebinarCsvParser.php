<?php

namespace Drupal\go_to_webinar\Services;

use Drupal\Core\Logger\LoggerChannelInterface;

/**
 * Parses GoToWebinar attendee CSV exports.
 */
class GoToWebinarCsvParser {

  /**
   * Logger.
   */
  protected LoggerChannelInterface $logger;

  /**
   * Attendance calculator.
   */
  protected AttendanceTimeCalculator $attendanceCalculator;

  /**
   * Constructor.
   */
  public function __construct(LoggerChannelInterface $logger, AttendanceTimeCalculator $attendanceCalculator) {
    $this->logger = $logger;
    $this->attendanceCalculator = $attendanceCalculator;
  }

  /**
   * Parse the CSV file into metadata and attendee rows.
   *
   * @param string $uri
   *   File URI.
   *
   * @return array
   *   Parsed data.
   */
  public function parse(string $uri): array {
    if (!file_exists($uri)) {
      throw new \InvalidArgumentException(sprintf('Unable to read CSV file at %s', $uri));
    }

    $rows = [];
    if (($handle = fopen($uri, 'r')) === FALSE) {
      throw new \RuntimeException('Unable to open CSV file.');
    }
    while (($row = fgetcsv($handle)) !== FALSE) {
      $rows[] = $row;
    }
    fclose($handle);

    if (empty($rows)) {
      throw new \RuntimeException('CSV file appears to be empty.');
    }

    $metadata = $this->extractMetadata($rows);
    $attendees = $this->extractAttendees($rows, $metadata);

    return [
      'metadata' => $metadata,
      'attendees' => $attendees,
    ];
  }

  /**
   * Extract webinar metadata from the CSV rows.
   */
  protected function extractMetadata(array $rows): array {
    $metadata = [
      'webinar_key' => '',
      'actual_start' => NULL,
      'duration_minutes' => NULL,
      'registered_total' => NULL,
      'attended_total' => NULL,
      'webinar_title' => '',
      'sponsor' => '',
      'presenter' => '',
      'display_date' => '',
    ];

    foreach ($rows as $index => $row) {
      if (!isset($row[0])) {
        continue;
      }
      $firstCell = trim($row[0]);
      if ($firstCell === 'Attendee Report:' && isset($row[1])) {
        $metadata['webinar_title'] = trim($row[1]);
      }
      if ($firstCell === 'Webinar ID' && isset($rows[$index + 1])) {
        $values = $rows[$index + 1];
        $metadata['webinar_key'] = $values[0] ?? '';
        if (empty($metadata['actual_start'])) {
          $metadata['actual_start'] = !empty($values[1]) ? strtotime($values[1]) : NULL;
          if (!empty($values[1])) {
            $metadata['display_date'] = trim($values[1]);
          }
        }
        $metadata['duration_minutes'] = $this->convertDurationToMinutes($values[2] ?? '');
        $metadata['registered_total'] = isset($values[3]) ? (int) $values[3] : NULL;
        $metadata['attended_total'] = isset($values[4]) ? (int) $values[4] : NULL;
      }
      if ($firstCell === 'Actual Start Date/Time' && isset($row[1])) {
        $metadata['actual_start'] = !empty($row[1]) ? strtotime($row[1]) : $metadata['actual_start'];
        if (!empty($row[1])) {
          $metadata['display_date'] = trim($row[1]);
        }
      }
    }

    if (empty($metadata['webinar_key'])) {
      throw new \RuntimeException('Unable to determine webinar key from CSV.');
    }

    return $metadata;
  }

  /**
   * Extract attendee rows.
   */
  protected function extractAttendees(array $rows, array $metadata): array {
    $attendeeHeaderIndex = NULL;
    $sourceIndex = NULL;
    $headers = [];
    $startPoll = NULL;
    $lastPoll = NULL;
    $startSurvey = NULL;
    $lastSurvey = NULL;
    $startWebinar = NULL;
    $lastWebinar = NULL;
    $inAttendeeSection = FALSE;

    foreach ($rows as $index => $row) {
      if (!isset($row[0])) {
        continue;
      }
      $firstCell = trim($row[0]);
      if ($firstCell === 'Attendee Details') {
        $inAttendeeSection = TRUE;
        $lastColumn = count($row) - 1;
        for ($i = 9; $i <= $lastColumn; $i++) {
          $header = trim((string) ($row[$i] ?? ''));
          if ($header === '') {
            continue;
          }
          $normalized = strtolower($header);
          if ($startPoll === NULL && str_starts_with($normalized, 'webinar poll')) {
            $startPoll = $i;
            continue;
          }
          if ($startSurvey === NULL && str_starts_with($normalized, 'webinar survey')) {
            $startSurvey = $i;
            continue;
          }
        }
      }
      if (!$inAttendeeSection) {
        continue;
      }
      if ($firstCell === 'Attended') {
        $attendeeHeaderIndex = $index;
        $headers = $row;
        foreach ($headers as $index => $header) {
          if (is_string($header) && strtolower(trim($header)) === 'source') {
            $sourceIndex = $index;
            break;
          }
        }
        $lastColumn = count($row) - 1;
        for ($i = 9; $i <= $lastColumn; $i++) {
          $header = trim((string) ($row[$i] ?? ''));
          if ($header === '') {
            continue;
          }
          $normalized = strtolower($header);
          if ($startPoll === NULL && str_starts_with($normalized, 'webinar poll')) {
            $startPoll = $i;
            continue;
          }
          if ($startSurvey === NULL && str_starts_with($normalized, 'webinar survey')) {
            $startSurvey = $i;
            continue;
          }
          if ($startWebinar === NULL && stripos($header, 'Webinar Question 1') !== FALSE) {
            $startWebinar = $i;
            continue;
          }
        }

        if ($startPoll !== NULL && $startPoll > 8) {
          $pollEnd = $lastColumn;
          if ($startWebinar !== NULL && $startWebinar > $startPoll && $startWebinar - 1 < $pollEnd) {
            $pollEnd = $startWebinar - 1;
          }
          if ($startSurvey !== NULL && $startSurvey > $startPoll && $startSurvey - 1 < $pollEnd) {
            $pollEnd = $startSurvey - 1;
          }
          if ($pollEnd >= $startPoll) {
            $lastPoll = $pollEnd;
          }
        }

        if ($startWebinar !== NULL) {
          $webinarEnd = $lastColumn;
          if ($startSurvey !== NULL && $startSurvey > $startWebinar && $startSurvey - 1 < $webinarEnd) {
            $webinarEnd = $startSurvey - 1;
          }
          if ($webinarEnd >= $startWebinar) {
            $lastWebinar = $webinarEnd;
          }
        }

        if ($startSurvey !== NULL && $startSurvey > 8) {
          $surveyEnd = $lastColumn;
          if ($startWebinar !== NULL && $startWebinar > $startSurvey && $startWebinar - 1 < $surveyEnd) {
            $surveyEnd = $startWebinar - 1;
          }
          if ($surveyEnd >= $startSurvey) {
            $lastSurvey = $surveyEnd;
          }
        }
        break;
      }
    }

    if ($attendeeHeaderIndex === NULL) {
      throw new \RuntimeException('Unable to find attendee header row in CSV.');
    }

    $attendees = [];
    $rowCount = count($rows);
    for ($i = $attendeeHeaderIndex + 1; $i < $rowCount; $i++) {
      $row = $rows[$i];
      if (empty($row[0])) {
        continue;
      }
      $attendedValue = strtolower(trim($row[0]));
      $attended = $attendedValue === 'yes';
      $email = strtolower(trim($row[4] ?? ''));
      if ($email === '') {
        continue;
      }
      $source = $sourceIndex !== NULL ? trim($row[$sourceIndex] ?? '') : '';

      $registration = isset($row[5]) ? strtotime($row[5]) : NULL;
      $rawJoinLeave = $row[6] ?? '';
      $calc = $this->attendanceCalculator->calculate($rawJoinLeave, $metadata['actual_start']);
      $minutes = $calc['minutes'];

      $pollResponses = $this->filterResponsesWithAnswers($this->collectRangeValues($row, $headers, $startPoll, $lastPoll));
      $webinarResponses = $this->filterResponsesWithAnswers($this->collectRangeValues($row, $headers, $startWebinar, $lastWebinar));
      $surveyResponses = [];
      if ($startSurvey !== NULL && $lastSurvey !== NULL) {
        $surveyResponses = $this->filterResponsesWithAnswers($this->collectRangeValues($row, $headers, $startSurvey, $lastSurvey));
      }
      $pollPairs = $this->buildQuestionAnswerPairs($pollResponses);
      $webinarPairs = $this->buildQuestionAnswerPairs($webinarResponses);
      $surveyPairs = $this->buildQuestionAnswerPairs($surveyResponses);

      $attendees[] = [
        'email' => $email,
        'first_name' => trim($row[3] ?? ''),
        'last_name' => trim($row[2] ?? ''),
        'interest_rating' => trim($row[1] ?? ''),
        'source' => $source,
        'registration_time' => $registration ?: NULL,
        'raw_join_leave' => $rawJoinLeave,
        'time_start' => $calc['time_start'],
        'time_end' => $calc['time_end'],
        'minutes_in_session' => $minutes,
        'unsubscribed' => strtolower(trim($row[8] ?? '')) === 'yes',
        'attended' => $attended ? 1 : 0,
        'poll_data' => $pollPairs,
        'webinar_questions' => array_keys($webinarResponses),
        'webinar_answers' => array_values($webinarResponses),
        'survey_questions' => array_keys($surveyResponses),
        'survey_answers' => array_values($surveyResponses),
        'webinar_data' => $webinarPairs,
        'survey_data' => $surveyPairs,
        'role' => 'attendee',
        'status' => 'pending',
      ];
    }

    return $attendees;
  }

  /**
   * Convert duration strings ("1 hour 10 minutes") to minutes.
   */
  protected function convertDurationToMinutes(string $duration): ?int {
    if ($duration === '') {
      return NULL;
    }
    $duration = strtolower($duration);
    $hours = 0;
    $minutes = 0;
    if (preg_match('/(\d+)\s+hour/', $duration, $matches)) {
      $hours = (int) $matches[1];
    }
    if (preg_match('/(\d+)\s+minute/', $duration, $matches)) {
      $minutes = (int) $matches[1];
    }
    return ($hours * 60) + $minutes;
  }

  /**
   * Slice a range of columns and return header => value pairs.
   */
  protected function collectRangeValues(array $row, array $headers, ?int $start, ?int $end): array {
    $values = [];
    if ($start === NULL || $end === NULL) {
      return $values;
    }
    for ($i = $start; $i <= $end; $i++) {
      $header = trim($headers[$i] ?? '');
      if ($header === '') {
        continue;
      }
      $values[$header] = trim($row[$i] ?? '');
    }
    return $values;
  }

  /**
   * Normalize question/answer pairs for JSON storage.
   */
  protected function buildQuestionAnswerPairs(array $responses): array {
    $pairs = [];
    foreach ($responses as $question => $answer) {
      $question = trim((string) $question);
      $answer = trim((string) $answer);
      if ($question === '' && $answer === '') {
        continue;
      }
      $pairs[] = [
        'question' => $question,
        'answer' => $answer,
      ];
    }
    return $pairs;
  }

  /**
   * Keep only responses that have a non-empty answer.
   */
  protected function filterResponsesWithAnswers(array $responses): array {
    $filtered = [];
    foreach ($responses as $question => $answer) {
      $answer = trim((string) $answer);
      if ($answer === '') {
        continue;
      }
      $filtered[$question] = $answer;
    }
    return $filtered;
  }

}
