<?php

namespace Drupal\txc_webinar_reports\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use Drupal\webform\WebformInterface;
use Drupal\webform\WebformSubmissionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Builds webinar client CSV reports.
 */
class WebinarClientReportController extends ControllerBase {

  /**
   * The date formatter.
   */
  protected DateFormatterInterface $dateFormatter;

  /**
   * The current route match.
   */
  protected RouteMatchInterface $routeMatch;

  /**
   * Constructs the webinar client report controller.
   */
  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    DateFormatterInterface $dateFormatter,
    RouteMatchInterface $routeMatch,
  ) {
    $this->entityTypeManager = $entityTypeManager;
    $this->dateFormatter = $dateFormatter;
    $this->routeMatch = $routeMatch;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('date.formatter'),
      $container->get('current_route_match'),
    );
  }

  /**
   * Checks access to download a webinar report.
   */
  public function access(NodeInterface $webinar_presentation, AccountInterface $account): AccessResult {
    if ($account->hasPermission('access webinar reports')) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    if (!in_array('manufacturer', $account->getRoles(), TRUE)) {
      return AccessResult::forbidden()->cachePerUser();
    }

    $access = AccessResult::forbidden()->cachePerUser();
    $access->addCacheableDependency($webinar_presentation);

    foreach ($this->reportSponsorProviders($webinar_presentation) as $sponsor) {
      $access->addCacheableDependency($sponsor);
      if (!$sponsor instanceof ContentEntityInterface || !$sponsor->hasField('field_control_accounts') || $sponsor->get('field_control_accounts')->isEmpty()) {
        continue;
      }

      foreach ($sponsor->get('field_control_accounts')->referencedEntities() as $controlAccount) {
        if ($controlAccount instanceof EntityInterface && (int) $controlAccount->id() === (int) $account->id()) {
          return AccessResult::allowed()->cachePerUser()->addCacheableDependency($webinar_presentation)->addCacheableDependency($sponsor);
        }
      }
    }

    return $access;
  }

  /**
   * Checks staff/admin access to download a staff webinar report.
   */
  public function staffAccess(NodeInterface $webinar_presentation, AccountInterface $account): AccessResult {
    $roles = $account->getRoles();
    $allowed = in_array('staff', $roles, TRUE) || in_array('administrator', $roles, TRUE);
    return AccessResult::allowedIf($allowed)->cachePerUser();
  }

  /**
   * Checks presenter access to download a webinar report.
   */
  public function presenterAccess(NodeInterface $webinar_presentation, AccountInterface $account): AccessResult {
    if ($account->hasPermission('access webinar reports')) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    if (!in_array('presenter', $account->getRoles(), TRUE)) {
      return AccessResult::forbidden()->cachePerUser();
    }

    $access = AccessResult::forbidden()->cachePerUser()->addCacheableDependency($webinar_presentation);
    if (!$webinar_presentation->hasField('field_presenter') || $webinar_presentation->get('field_presenter')->isEmpty()) {
      return $access;
    }

    foreach ($webinar_presentation->get('field_presenter')->referencedEntities() as $presenter) {
      if ($presenter instanceof EntityInterface && (int) $presenter->id() === (int) $account->id()) {
        return AccessResult::allowed()->cachePerUser()->addCacheableDependency($webinar_presentation);
      }
    }

    return $access;
  }

  /**
   * Downloads the webinar report for one webinar presentation node.
   */
  public function download(NodeInterface $webinar_presentation): StreamedResponse {
    $rows = $this->buildRows($webinar_presentation, $this->shouldFilterCreditEligibleRows());
    $webinarQuestionHeaders = [];
    $pollQuestionHeaders = [];
    $surveyHeaders = [];

    foreach ($rows as $row) {
      foreach (array_keys($row['webinar_questions']) as $question) {
        $webinarQuestionHeaders[$question] = $question;
      }
      foreach (array_keys($row['poll_questions']) as $question) {
        $pollQuestionHeaders[$question] = $question;
      }
      foreach ($row['survey_headers'] as $key => $label) {
        $surveyHeaders[$key] = $label;
      }
    }

    $this->sortQuestionHeaders($webinarQuestionHeaders);
    $this->sortQuestionHeaders($pollQuestionHeaders);

    $headers = $this->baseHeaders();
    $headers = array_merge($headers, array_values($webinarQuestionHeaders));
    $headers = array_merge($headers, array_values($pollQuestionHeaders));
    $headers = array_merge($headers, array_values($surveyHeaders));

    $filename = $this->buildFilename($webinar_presentation);
    $response = new StreamedResponse(function () use ($headers, $rows, $webinarQuestionHeaders, $pollQuestionHeaders, $surveyHeaders): void {
      $handle = fopen('php://output', 'w');
      fputcsv($handle, $headers);

      foreach ($rows as $row) {
        $line = $row['base'];
        foreach (array_keys($webinarQuestionHeaders) as $question) {
          $line[] = $row['webinar_questions'][$question] ?? '';
        }
        foreach (array_keys($pollQuestionHeaders) as $question) {
          $line[] = $row['poll_questions'][$question] ?? '';
        }
        foreach (array_keys($surveyHeaders) as $label) {
          $line[] = $row['survey_answers'][$label] ?? '';
        }
        fputcsv($handle, $line);
      }

      fclose($handle);
    });

    $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
    $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
    return $response;
  }

  /**
   * Builds report row data.
   */
  protected function buildRows(NodeInterface $webinarPresentation, bool $creditEligibleOnly = FALSE): array {
    $quizIds = $this->entityTypeManager
      ->getStorage('quiz')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_course.target_id', $webinarPresentation->id())
      ->execute();

    if (empty($quizIds)) {
      return [];
    }

    $resultIds = $this->entityTypeManager
      ->getStorage('quiz_result')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'webinar_result')
      ->condition('qid', array_values($quizIds), 'IN')
      ->execute();

    if (empty($resultIds)) {
      return [];
    }

    $results = $this->entityTypeManager->getStorage('quiz_result')->loadMultiple($resultIds);
    $webinarCourse = $this->referencedEntity($webinarPresentation, 'field_webinar_course');
    $sponsors = $webinarCourse instanceof EntityInterface ? $this->referencedLabels($webinarCourse, 'field_sponsor_provider') : [];
    $courseTitle = $webinarCourse instanceof EntityInterface ? $webinarCourse->label() : $webinarPresentation->label();
    $courseId = $webinarCourse instanceof EntityInterface ? $this->firstFieldValue($webinarCourse, 'field_master_course_id') : '';
    if ($courseId === '' && $webinarCourse instanceof EntityInterface) {
      $courseId = $this->firstFieldValue($webinarCourse, 'field_aia_course_number');
    }
    $requiredMinutes = $creditEligibleOnly ? $this->requiredTimeInSession($webinarPresentation) : 0;

    $rows = [];
    foreach ($results as $result) {
      if (!$result instanceof ContentEntityInterface) {
        continue;
      }
      if ($requiredMinutes > 0 && $this->resultMinutesInSession($result) < $requiredMinutes) {
        continue;
      }
      $user = $this->referencedEntity($result, 'uid');
      $profile = $user instanceof EntityInterface ? $this->loadContactProfile((int) $user->id()) : NULL;
      $address = $profile instanceof ContentEntityInterface ? $this->addressValues($profile) : [];

      $base = [
        $profile instanceof ContentEntityInterface ? implode(', ', $this->referencedLabels($profile, 'field_prefix')) : '',
        $profile instanceof ContentEntityInterface ? $this->firstFieldValue($profile, 'field_first_name') : '',
        $profile instanceof ContentEntityInterface ? $this->firstFieldValue($profile, 'field_last_name') : '',
        $profile instanceof ContentEntityInterface ? $this->suffixLabels($profile) : '',
        $profile instanceof ContentEntityInterface ? implode(', ', $this->referencedLabels($profile, 'field_job_title')) : '',
        $profile instanceof ContentEntityInterface ? implode(', ', $this->referencedLabels($profile, 'field_profession')) : '',
        $profile instanceof ContentEntityInterface ? $this->firstFieldValue($profile, 'field_company_name') : '',
        $user instanceof EntityInterface ? $this->firstFieldValue($user, 'mail') : '',
        $profile instanceof ContentEntityInterface ? $this->telephoneNumbers($profile) : '',
        $profile instanceof ContentEntityInterface ? $this->firmProjectScopeLabels($profile) : '',
        $address['address_line1'] ?? '',
        $address['locality'] ?? '',
        $address['administrative_area'] ?? '',
        $address['postal_code'] ?? '',
        $address['country_code'] ?? '',
        $this->formatTimestamp($this->firstFieldValue($result, 'time_end')),
        'Webinar',
        $courseTitle,
        $courseId,
        implode(', ', $sponsors),
        implode(', ', $sponsors),
      ];

      $surveyAnswerData = $this->surveyAnswerData($result);

      $rows[] = [
        'base' => $base,
        'webinar_questions' => $this->paragraphAnswers($result, 'field_user_questions', 'Webinar Question'),
        'poll_questions' => $this->paragraphAnswers($result, 'field_webinar_poll'),
        'survey_headers' => $surveyAnswerData['headers'],
        'survey_answers' => $surveyAnswerData['answers'],
        'sort_last' => $base[2],
        'sort_first' => $base[1],
      ];
    }

    usort($rows, static function (array $left, array $right): int {
      return strnatcasecmp($left['sort_last'] . ', ' . $left['sort_first'], $right['sort_last'] . ', ' . $right['sort_first']);
    });

    return $rows;
  }

  /**
   * Returns TRUE when the current route should only show credit-eligible rows.
   */
  protected function shouldFilterCreditEligibleRows(): bool {
    return in_array($this->routeMatch->getRouteName(), [
      'txc_webinar_reports.webinar_client_report',
      'txc_webinar_reports.presenter_webinar_report',
    ], TRUE);
  }

  /**
   * Gets the presentation's required session minutes.
   */
  protected function requiredTimeInSession(NodeInterface $webinarPresentation): int {
    if (!$webinarPresentation->hasField('field_required_time_in_session') || $webinarPresentation->get('field_required_time_in_session')->isEmpty()) {
      return 0;
    }
    return max(0, (int) $webinarPresentation->get('field_required_time_in_session')->value);
  }

  /**
   * Gets the result's minutes in session.
   */
  protected function resultMinutesInSession(ContentEntityInterface $result): int {
    return max(0, (int) $this->firstFieldValue($result, 'score'));
  }

  /**
   * Returns sponsor/provider nodes associated with a webinar presentation.
   */
  protected function reportSponsorProviders(NodeInterface $webinarPresentation): array {
    $sponsors = [];
    $webinarCourse = $this->referencedEntity($webinarPresentation, 'field_webinar_course');
    if ($webinarCourse instanceof ContentEntityInterface) {
      $sponsors = array_merge($sponsors, $this->referencedEntities($webinarCourse, 'field_sponsor_provider'));
    }
    $sponsors = array_merge($sponsors, $this->referencedEntities($webinarPresentation, 'field_sponsor_provider'));

    $unique = [];
    foreach ($sponsors as $sponsor) {
      if ($sponsor instanceof EntityInterface) {
        $unique[$sponsor->getEntityTypeId() . ':' . $sponsor->id()] = $sponsor;
      }
    }
    return array_values($unique);
  }

  /**
   * Report base columns matching the sample CSV.
   */
  protected function baseHeaders(): array {
    return [
      'Prefix',
      'First Name',
      'Last Name',
      'Suffix',
      'Job Title',
      'Profession',
      'Company Name',
      'Email Address',
      'Phone',
      'Project Scope',
      'Business Address',
      'City',
      'State',
      'Postal Code',
      'Country',
      'Date Completed',
      'Type',
      'Course Title',
      'Course ID',
      'Sponsor',
      'Provider Name',
    ];
  }

  /**
   * Loads a user's contact_information profile.
   */
  protected function loadContactProfile(int $uid): ?ContentEntityInterface {
    $profiles = $this->entityTypeManager
      ->getStorage('profile')
      ->loadByProperties([
        'uid' => $uid,
        'type' => 'contact_information',
      ]);
    $profile = reset($profiles);
    return $profile instanceof ContentEntityInterface ? $profile : NULL;
  }

  /**
   * Returns a referenced entity from an entity reference field.
   */
  protected function referencedEntity(ContentEntityInterface $entity, string $fieldName): ?EntityInterface {
    if (!$entity->hasField($fieldName) || $entity->get($fieldName)->isEmpty()) {
      return NULL;
    }
    $referenced = $entity->get($fieldName)->referencedEntities();
    $first = reset($referenced);
    return $first instanceof EntityInterface ? $first : NULL;
  }

  /**
   * Returns referenced entities from an entity reference field.
   */
  protected function referencedEntities(ContentEntityInterface $entity, string $fieldName): array {
    if (!$entity->hasField($fieldName) || $entity->get($fieldName)->isEmpty()) {
      return [];
    }
    return array_filter($entity->get($fieldName)->referencedEntities(), static fn($referenced): bool => $referenced instanceof EntityInterface);
  }

  /**
   * Returns referenced entity labels from an entity reference field.
   */
  protected function referencedLabels(ContentEntityInterface $entity, string $fieldName): array {
    if (!$entity->hasField($fieldName) || $entity->get($fieldName)->isEmpty()) {
      return [];
    }

    $labels = [];
    foreach ($entity->get($fieldName)->referencedEntities() as $referenced) {
      $labels[] = $referenced->label();
    }
    return array_values(array_unique(array_filter($labels)));
  }

  /**
   * Gets a field's first scalar value.
   */
  protected function firstFieldValue(EntityInterface $entity, string $fieldName): string {
    if (!$entity instanceof ContentEntityInterface || !$entity->hasField($fieldName) || $entity->get($fieldName)->isEmpty()) {
      return '';
    }
    $item = $entity->get($fieldName)->first();
    if (!$item) {
      return '';
    }
    foreach (['value', 'target_id', 'email'] as $property) {
      if (isset($item->{$property})) {
        return trim((string) $item->{$property});
      }
    }
    return trim((string) $item->getString());
  }

  /**
   * Extracts address field values.
   */
  protected function addressValues(ContentEntityInterface $profile): array {
    if (!$profile->hasField('address') || $profile->get('address')->isEmpty()) {
      return [];
    }
    $item = $profile->get('address')->first();
    return [
      'address_line1' => (string) ($item->address_line1 ?? ''),
      'locality' => (string) ($item->locality ?? ''),
      'administrative_area' => (string) ($item->administrative_area ?? ''),
      'postal_code' => (string) ($item->postal_code ?? ''),
      'country_code' => (string) ($item->country_code ?? ''),
    ];
  }

  /**
   * Returns suffix labels from suffix paragraphs.
   */
  protected function suffixLabels(ContentEntityInterface $profile): string {
    if (!$profile->hasField('field_suffix_paragraph') || $profile->get('field_suffix_paragraph')->isEmpty()) {
      return '';
    }

    $labels = [];
    foreach ($profile->get('field_suffix_paragraph')->referencedEntities() as $paragraph) {
      if (!$paragraph instanceof ContentEntityInterface) {
        continue;
      }
      $labels = array_merge($labels, $this->referencedLabels($paragraph, 'field_suffix'));
      $labels = array_merge($labels, $this->referencedLabels($paragraph, 'field_suffix_other'));
    }
    return implode(', ', array_values(array_unique(array_filter($labels))));
  }

  /**
   * Returns firm project scope labels from project scope paragraphs.
   */
  protected function firmProjectScopeLabels(ContentEntityInterface $profile): string {
    if (!$profile->hasField('field_firm_project_scope_paragra') || $profile->get('field_firm_project_scope_paragra')->isEmpty()) {
      return '';
    }

    $labels = [];
    foreach ($profile->get('field_firm_project_scope_paragra')->referencedEntities() as $paragraph) {
      if (!$paragraph instanceof ContentEntityInterface) {
        continue;
      }
      $labels = array_merge($labels, $this->referencedLabels($paragraph, 'field_firm_project_scope'));
      $labels = array_merge($labels, $this->referencedLabels($paragraph, 'field_firm_project_scope_other'));
    }
    return implode(',', array_values(array_unique(array_filter($labels))));
  }

  /**
   * Returns phone numbers from telephone paragraphs.
   */
  protected function telephoneNumbers(ContentEntityInterface $profile): string {
    if (!$profile->hasField('field_telephone') || $profile->get('field_telephone')->isEmpty()) {
      return '';
    }

    $numbers = [];
    foreach ($profile->get('field_telephone')->referencedEntities() as $paragraph) {
      if (!$paragraph instanceof ContentEntityInterface) {
        continue;
      }
      $number = $this->firstFieldValue($paragraph, 'field_telephone');
      if ($number !== '') {
        $numbers[] = $number;
      }
    }
    return implode(', ', array_values(array_unique($numbers)));
  }

  /**
   * Returns paragraph answer values for dynamic question columns.
   */
  protected function paragraphAnswers(ContentEntityInterface $result, string $fieldName, ?string $questionPrefix = NULL): array {
    if (!$result->hasField($fieldName) || $result->get($fieldName)->isEmpty()) {
      return [];
    }

    $answers = [];
    foreach ($result->get($fieldName)->referencedEntities() as $paragraph) {
      if (!$paragraph instanceof ContentEntityInterface) {
        continue;
      }
      $question = $this->firstFieldValue($paragraph, 'field_question');
      if ($question === '') {
        $question = ucwords(str_replace('_', ' ', $fieldName)) . ' ' . (count($answers) + 1);
      }
      if ($questionPrefix !== NULL && stripos($question, $questionPrefix) !== 0) {
        continue;
      }
      $answer = $this->firstFieldValue($paragraph, 'field_answer');
      $answers[$question] = $answer;
    }
    return $answers;
  }

  /**
   * Builds survey answers keyed by webform question label.
   */
  protected function surveyAnswers(ContentEntityInterface $result): array {
    return $this->surveyAnswerData($result)['answers'];
  }

  /**
   * Builds survey headers and answers keyed by webform element key.
   */
  protected function surveyAnswerData(ContentEntityInterface $result): array {
    $submission = $this->referencedEntity($result, 'field_webinar_survey_result');
    if (!$submission instanceof WebformSubmissionInterface) {
      return [
        'headers' => [],
        'answers' => [],
      ];
    }

    $webform = $submission->getWebform();
    if (!$webform instanceof WebformInterface) {
      return [
        'headers' => [],
        'answers' => [],
      ];
    }

    $data = $submission->getData();
    $headers = [];
    $answers = [];
    foreach ($this->surveyQuestionElements($webform) as $key => $label) {
      $headers[$key] = $label;
      $answers[$key] = $this->formatValue($data[$key] ?? '');
    }
    return [
      'headers' => $headers,
      'answers' => $answers,
    ];
  }

  /**
   * Gets reportable survey question elements from a webform.
   */
  protected function surveyQuestionElements(WebformInterface $webform): array {
    $elements = $webform->getElementsInitializedAndFlattened();
    $questions = [];
    foreach ($elements as $key => $element) {
      if (($element['#type'] ?? '') === 'webform_computed_token') {
        continue;
      }
      if (empty($element['#title'])) {
        continue;
      }
      if (!str_starts_with((string) ($element['#webform_parent_key'] ?? ''), 'questions')) {
        continue;
      }
      $questions[$key] = (string) $element['#title'];
    }
    return $questions;
  }

  /**
   * Formats scalar/array values for CSV.
   */
  protected function formatValue(mixed $value): string {
    if (is_array($value)) {
      $value = array_filter($value, static fn($item): bool => $item !== '' && $item !== NULL);
      return implode(',', array_map(static fn($item): string => is_scalar($item) ? (string) $item : json_encode($item), $value));
    }
    return is_scalar($value) ? trim((string) $value) : '';
  }

  /**
   * Sorts dynamic question headers in natural question-number order.
   */
  protected function sortQuestionHeaders(array &$headers): void {
    uksort($headers, static fn(string $left, string $right): int => strnatcasecmp($left, $right));
  }

  /**
   * Formats timestamps.
   */
  protected function formatTimestamp(string $value): string {
    if ($value === '' || !is_numeric($value)) {
      return '';
    }
    return $this->dateFormatter->format((int) $value, 'custom', 'm/d/Y');
  }

  /**
   * Builds a safe CSV filename.
   */
  protected function buildFilename(NodeInterface $webinarPresentation): string {
    $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $webinarPresentation->label()));
    $slug = trim((string) $slug, '-');
    return 'webinar-client-report-' . $webinarPresentation->id() . ($slug ? '-' . $slug : '') . '.csv';
  }

}
