<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\go_to_webinar\Services\GoToWebinarCsvParser;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Form to upload a CSV for webinar attendance import.
 */
class WebinarBatchImportForm extends FormBase {

  /**
   * CSV parser.
   */
  protected GoToWebinarCsvParser $csvParser;

  /**
   * Batch storage.
   */
  protected WebinarBatchStorage $batchStorage;

  /**
   * Constructs the form object.
   */
  public function __construct(GoToWebinarCsvParser $csvParser, WebinarBatchStorage $batchStorage) {
    $this->csvParser = $csvParser;
    $this->batchStorage = $batchStorage;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('go_to_webinar.csv_parser'),
      $container->get('go_to_webinar.batch_storage')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'go_to_webinar_batch_import_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    if (function_exists('go_to_webinar_ensure_batch_content_type')) {
      go_to_webinar_ensure_batch_content_type();
    }
    if (function_exists('go_to_webinar_ensure_attendee_content_type')) {
      go_to_webinar_ensure_attendee_content_type();
    }

    if ($this->isTargetedSuccessView()) {
      $form['message'] = [
        '#type' => 'item',
        '#markup' => $this->t('Upload successful.'),
      ];
      return $form;
    }

    $targetPresentation = $this->getTargetPresentationFromRoute();
    $targetError = $this->getTargetPresentationError();
    if ($targetError !== NULL) {
      $this->messenger()->addError($targetError);
      $form['message'] = [
        '#type' => 'item',
        '#markup' => $targetError,
      ];
      return $form;
    }

    $userInput = $form_state->getUserInput();
    if ($targetPresentation instanceof NodeInterface) {
      $form['presentation_nid'] = [
        '#type' => 'hidden',
        '#value' => (int) $targetPresentation->id(),
      ];
      $form['target_presentation'] = [
        '#type' => 'item',
        '#title' => $this->t('Selected presentation'),
        '#markup' => $this->t('@title', ['@title' => $targetPresentation->label()]),
      ];
    }
    else {
      $selectedDate = (string) ($form_state->getValue('presentation_date') ?? $userInput['presentation_date'] ?? '');
      $selectedPresentationNid = $form_state->getValue('presentation_nid') ?? $userInput['presentation_nid'] ?? NULL;
      $presentationOptions = $this->getPresentationOptionsByDate($selectedDate);

      $form['presentation_date'] = [
        '#type' => 'date',
        '#title' => $this->t('Presentation by date and title'),
        '#description' => $this->t('Select the presentation date (day/month/year only).'),
        '#required' => TRUE,
        '#default_value' => $selectedDate,
        '#ajax' => [
          'callback' => '::updatePresentationSelect',
          'event' => 'change',
          'wrapper' => 'presentation-title-wrapper',
        ],
      ];

      $form['presentation_title_wrapper'] = [
        '#type' => 'container',
        '#attributes' => ['id' => 'presentation-title-wrapper'],
      ];
      $form['presentation_title_wrapper']['presentation_nid'] = [
        '#type' => 'select',
        '#title' => $this->t('Presentation title'),
        '#description' => $this->t('Choose the presentation from the selected date.'),
        '#required' => TRUE,
        '#options' => $presentationOptions,
        '#empty_option' => $this->t('- Select a presentation -'),
        '#default_value' => $selectedPresentationNid,
        '#disabled' => empty($presentationOptions),
      ];
    }

    $form['csv_file'] = [
      '#type' => 'file',
      '#title' => $this->t('Attendance CSV (Batch Import – no row limit)'),
      '#description' => [
        '#type' => 'container',
        'line1' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('<strong>File:</strong> CSV (comma-separated). Recommended maximum: 1000 rows per upload (larger files are accepted).'),
          '#attributes' => ['class' => ['webinar-upload-desc']],
        ],
      ],
      '#required' => TRUE,
      '#attributes' => [
        'accept' => '.csv,text/csv',
      ],
    ];

    $form['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Import Attendance'),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (function_exists('go_to_webinar_ensure_batch_content_type')) {
      go_to_webinar_ensure_batch_content_type();
    }
    if (function_exists('go_to_webinar_ensure_attendee_content_type')) {
      go_to_webinar_ensure_attendee_content_type();
    }

    // Limit extension and size; additional MIME and content checks follow.
    $validators = [
      'file_validate_extensions' => ['csv'],
      'file_validate_size' => [10 * 1024 * 1024],
    ];
    $file = file_save_upload('csv_file', $validators, FALSE, 0);

    if (!$file) {
      $this->messenger()->addError($this->t('Failed to upload CSV.'));
      $form_state->setRebuild(TRUE);
      return;
    }

    $uri = $file->getFileUri();
    // Basic MIME/content sniff to avoid non-CSV uploads.
    // Detect MIME type using core helper; avoid direct service method calls
    // that can vary across versions.
    $mime = function_exists('file_get_mimetype') ? (file_get_mimetype($uri) ?: '') : '';
    $allowed = [
      'text/csv',
      'text/plain',
      'application/csv',
      'application/vnd.ms-excel',
    ];
    if ($mime && !in_array($mime, $allowed, TRUE)) {
      $this->messenger()->addError($this->t('The uploaded file does not appear to be a CSV (detected type: @type).', ['@type' => $mime]));
      $form_state->setRebuild(TRUE);
      return;
    }
    // Quick content check: reject files containing NUL bytes and ensure commas.
    $snippet = file_get_contents($uri, FALSE, NULL, 0, 4096) ?: '';
    if (strpos($snippet, "\0") !== FALSE || strpos($snippet, ',') === FALSE) {
      $this->messenger()->addError($this->t('The uploaded file is not recognized as a valid CSV.'));
      $form_state->setRebuild(TRUE);
      return;
    }
    try {
      $parsed = $this->csvParser->parse($uri);
      $csvWebinarId = trim((string) ($parsed['metadata']['webinar_id'] ?? $parsed['metadata']['webinar_key'] ?? ''));
      $key = trim((string) ($parsed['metadata']['webinar_key'] ?? ''));
      $targetError = $this->getTargetPresentationError();
      if ($targetError !== NULL) {
        $this->messenger()->addError($targetError);
        $form_state->setRebuild(TRUE);
        return;
      }

      $selectedPresentation = $this->getTargetPresentationFromRoute();
      if (!$selectedPresentation instanceof NodeInterface) {
        $selectedNid = (int) $form_state->getValue('presentation_nid');
        if ($selectedNid > 0) {
          $selectedPresentation = \Drupal::entityTypeManager()->getStorage('node')->load($selectedNid);
        }
      }

      if ($key && $this->batchStorage->batchExistsForWebinarKey($key, 'imported_csv')) {
        $this->messenger()->addError($this->t('A batch for webinar ID @key has already been uploaded.', ['@key' => $key]));
        $form_state->setRebuild(TRUE);
        return;
      }

      // Resolve the presentation: prefer explicit user selection.
      $presentation = $selectedPresentation instanceof NodeInterface ? $selectedPresentation : NULL;
      if (!$presentation && $key) {
        $presentation = $this->batchStorage->loadPresentationByWebinarId($key);
      }

      if ($presentation instanceof NodeInterface && !$this->validateCsvMatchesPresentation($parsed['metadata'], $presentation)) {
        $this->messenger()->addError($this->t('The uploaded CSV does not match the selected webinar presentation. Please verify the report title and actual start date/time.'));
        $form_state->setRebuild(TRUE);
        return;
      }

      $startTs = NULL;
      if ($presentation && function_exists('go_to_webinar_extract_start_timestamp')) {
        [$startTs] = go_to_webinar_extract_start_timestamp($presentation);
      }
      if (!$startTs && $presentation && $presentation->hasField('field_actual_start') && !$presentation->get('field_actual_start')->isEmpty()) {
        $startTs = (int) $presentation->get('field_actual_start')->value;
      }
      if (!$presentation || !$startTs) {
        $this->messenger()->addError($this->t('The selected presentation is missing a start time (Actual Start or Event Date). Please set one on the presentation and try again.'));
        $form_state->setRebuild(TRUE);
        return;
      }

      if ($presentation->hasField('field_webinar_id')) {
        $presentationWebinarId = trim((string) ($presentation->get('field_webinar_id')->value ?? ''));
        if ($presentationWebinarId === '' && $csvWebinarId !== '') {
          $this->setPresentationWebinarIdDirectly($presentation, $csvWebinarId);
          $this->getLogger('go_to_webinar')->notice('Set missing webinar ID on presentation @nid from uploaded CSV. webinar_id=@webinar_id', [
            '@nid' => (int) $presentation->id(),
            '@webinar_id' => $csvWebinarId,
          ]);
        }
        elseif ($presentationWebinarId !== '' && $csvWebinarId !== '' && $presentationWebinarId !== $csvWebinarId) {
          $this->getLogger('go_to_webinar')->error('CSV upload rejected for presentation @nid: webinar ID mismatch. presentation_webinar_id=@presentation_webinar_id csv_webinar_id=@csv_webinar_id', [
            '@nid' => (int) $presentation->id(),
            '@presentation_webinar_id' => $presentationWebinarId,
            '@csv_webinar_id' => $csvWebinarId,
          ]);
          $this->messenger()->addError($this->t('The uploaded CSV does not match the selected webinar presentation. Please verify the Webinar ID.'));
          $form_state->setRebuild(TRUE);
          return;
        }
      }

      if ($presentation->hasField('field_webinar_key') && !$presentation->get('field_webinar_key')->isEmpty()) {
        $key = trim((string) $presentation->get('field_webinar_key')->value);
      }
      if (!$key) {
        $key = 'presentation-nid-' . (string) $presentation->id();
      }

      $parsed['metadata']['batch_source'] = 'imported_csv';
      $parsed['metadata']['webinar_key'] = $key;
      $parsed['metadata']['webinar_id'] = $csvWebinarId ?: $key;
      $batchNode = $this->batchStorage->createBatch($parsed['metadata']);
      if ($batchNode->hasField('field_webinar_presentation')) {
        $batchNode->set('field_webinar_presentation', ['target_id' => (int) $presentation->id()]);
      }
      if ($batchNode->hasField('field_actual_start') && $startTs) {
        $batchNode->set('field_actual_start', (int) $startTs);
      }
      $batchNode->save();

      // Recalculate minutes against the presentation's event start
      // (field_event_date), clamping any time before the event start.
      if ($startTs) {
        $calculator = \Drupal::service('go_to_webinar.attendance_calculator');
        foreach ($parsed['attendees'] as &$att) {
          $raw = $att['raw_join_leave'] ?? '';
          $calc = $calculator->calculate((string) $raw, (int) $startTs);
          $att['time_start'] = $calc['time_start'];
          $att['time_end'] = $calc['time_end'];
          $att['minutes_in_session'] = $calc['minutes'];
        }
        unset($att);
      }
      $this->batchStorage->addAttendees((int) $batchNode->id(), $parsed['attendees']);
      if ($this->batchStorage->allAttendeesAssigned((int) $batchNode->id())) {
        $batchNode->set('field_batch_status', 'queued');
        $batchNode->set('field_batch_error', NULL);
        $batchNode->save();
        \Drupal::queue('go_to_webinar_batch_import')->createItem([
          'batch_id' => (int) $batchNode->id(),
        ]);
        $this->batchStorage->logBatchEvent((int) $batchNode->id(), 'batch_queued', sprintf('User [%d] queued batch for cron import.', (int) \Drupal::currentUser()->id()), [
          'source' => 'imported_csv',
        ]);
        $this->messenger()->addStatus($this->t('Upload successful. Batch ID %label.', [
          '%label' => $batchNode->label(),
        ]));
        $this->setSuccessRedirect($form_state);
        return;
      }
      $this->messenger()->addStatus($this->t('Upload successful. Batch ID %label.', [
        '%label' => $batchNode->label(),
      ]));
      $this->setSuccessRedirect($form_state);
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Failed to process report: @message', ['@message' => $e->getMessage()]));
      $this->getLogger('go_to_webinar')->error('Batch import error: @message', ['@message' => $e->getMessage()]);
      $form_state->setRebuild(TRUE);
    }
  }

  /**
   * Ajax callback to refresh presentation title options for selected date.
   */
  public function updatePresentationSelect(array &$form, FormStateInterface $form_state): array {
    return $form['presentation_title_wrapper'];
  }

  /**
   * Redirects after upload without re-triggering targeted route validation.
   */
  protected function setSuccessRedirect(FormStateInterface $form_state): void {
    $nodeId = (int) \Drupal::routeMatch()->getParameter('node_id');
    if ($nodeId > 0) {
      $form_state->setRedirect('go_to_webinar.import_attendance_targeted', [
        'node_id' => $nodeId,
      ], [
        'query' => ['upload_success' => '1'],
      ]);
      return;
    }
    $form_state->setRedirect('<current>');
  }

  /**
   * Determines whether this targeted route is only displaying success feedback.
   */
  protected function isTargetedSuccessView(): bool {
    $nodeId = (int) \Drupal::routeMatch()->getParameter('node_id');
    return $nodeId > 0 && \Drupal::request()->query->get('upload_success') === '1';
  }

  /**
   * Returns presentation options for a selected date (Y-m-d).
   */
  protected function getPresentationOptionsByDate(string $selectedDate): array {
    if ($selectedDate === '') {
      return [];
    }

    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $nids = $storage->getQuery()
      ->condition('type', ['webinar_presentation', 'manufacturer_webinar'], 'IN')
      ->accessCheck(FALSE)
      ->sort('created', 'DESC')
      ->range(0, 500)
      ->execute();
    if (empty($nids)) {
      return [];
    }

    $options = [];
    /** @var \Drupal\node\NodeInterface[] $nodes */
    $nodes = $storage->loadMultiple($nids);
    foreach ($nodes as $node) {
      if ($this->presentationAlreadyImported($node)) {
        continue;
      }
      $ts = NULL;
      if (function_exists('go_to_webinar_extract_start_timestamp')) {
        [$ts] = go_to_webinar_extract_start_timestamp($node);
      }
      if (!$ts && $node->hasField('field_actual_start') && !$node->get('field_actual_start')->isEmpty()) {
        $ts = (int) $node->get('field_actual_start')->value;
      }
      if (!$ts) {
        continue;
      }
      if (date('Y-m-d', (int) $ts) !== $selectedDate) {
        continue;
      }
      $options[(int) $node->id()] = sprintf('%s (NID: %d)', $node->label(), (int) $node->id());
    }
    return $options;
  }

  /**
   * Returns TRUE when a presentation already has an imported CSV batch.
   */
  protected function presentationAlreadyImported(NodeInterface $presentation): bool {
    $nodeStorage = \Drupal::entityTypeManager()->getStorage('node');

    // Primary check: existing batch linked by presentation reference.
    $query = $nodeStorage->getQuery()
      ->condition('type', WebinarBatchStorage::BUNDLE)
      ->condition('field_batch_source', 'imported_csv')
      ->condition('field_webinar_presentation', (int) $presentation->id())
      ->accessCheck(FALSE)
      ->range(0, 1);
    $existing = $query->execute();
    if (!empty($existing)) {
      return TRUE;
    }

    // Fallback check: existing batch linked by webinar id/key.
    $webinarId = '';
    if ($presentation->hasField('field_webinar_id') && !$presentation->get('field_webinar_id')->isEmpty()) {
      $webinarId = trim((string) $presentation->get('field_webinar_id')->value);
    }
    if ($webinarId === '') {
      return FALSE;
    }
    return $this->batchStorage->batchExistsForWebinarKey($webinarId, 'imported_csv');
  }

  /**
   * Loads the route-targeted presentation, when present and valid.
   */
  protected function getTargetPresentationFromRoute(): ?NodeInterface {
    $nodeId = (int) \Drupal::routeMatch()->getParameter('node_id');
    if ($nodeId <= 0) {
      return NULL;
    }

    $node = \Drupal::entityTypeManager()->getStorage('node')->load($nodeId);
    if (!$node instanceof NodeInterface) {
      return NULL;
    }
    if (!in_array($node->bundle(), ['webinar_presentation', 'manufacturer_webinar'], TRUE)) {
      return NULL;
    }
    if ($this->presentationAlreadyImported($node)) {
      return NULL;
    }
    return $node;
  }

  /**
   * Returns a generic user-facing error for invalid targeted imports.
   */
  protected function getTargetPresentationError(): ?string {
    $nodeId = (int) \Drupal::routeMatch()->getParameter('node_id');
    if ($nodeId <= 0) {
      return NULL;
    }

    $node = \Drupal::entityTypeManager()->getStorage('node')->load($nodeId);
    if (!$node instanceof NodeInterface) {
      $this->getLogger('go_to_webinar')->warning('Targeted CSV upload rejected: node @nid was not found.', [
        '@nid' => $nodeId,
      ]);
      return (string) $this->t('Attendees have already been submitted for this webinar.');
    }
    if (!in_array($node->bundle(), ['webinar_presentation', 'manufacturer_webinar'], TRUE)) {
      $this->getLogger('go_to_webinar')->warning('Targeted CSV upload rejected: node @nid has invalid bundle @bundle.', [
        '@nid' => $nodeId,
        '@bundle' => $node->bundle(),
      ]);
      return (string) $this->t('Attendees have already been submitted for this webinar.');
    }
    if ($this->presentationAlreadyImported($node)) {
      $this->getLogger('go_to_webinar')->notice('Targeted CSV upload rejected: presentation @nid already has an imported CSV batch.', [
        '@nid' => $nodeId,
      ]);
      return (string) $this->t('Attendees have already been submitted for this webinar.');
    }
    return NULL;
  }

  /**
   * Validates that CSV title/date metadata matches the selected presentation.
   */
  protected function validateCsvMatchesPresentation(array $metadata, NodeInterface $presentation): bool {
    $csvTitle = $this->normalizeComparableText((string) ($metadata['webinar_title'] ?? ''));
    if ($csvTitle !== '' && !$this->csvTitleMatchesPresentation($csvTitle, $presentation)) {
      $this->getLogger('go_to_webinar')->error('CSV upload rejected for presentation @nid: title mismatch. presentation_title="@presentation_title" csv_title="@csv_title" normalized_csv_title="@normalized_csv_title" normalized_candidate_titles="@normalized_candidate_titles"', [
        '@nid' => (int) $presentation->id(),
        '@presentation_title' => $presentation->label(),
        '@csv_title' => (string) ($metadata['webinar_title'] ?? ''),
        '@normalized_csv_title' => $csvTitle,
        '@normalized_candidate_titles' => implode(' || ', $this->getNormalizedTitleCandidates($presentation)),
      ]);
      return FALSE;
    }

    $csvStart = !empty($metadata['actual_start']) ? (int) $metadata['actual_start'] : NULL;
    $presentationStart = NULL;
    if (function_exists('go_to_webinar_extract_start_timestamp')) {
      [$presentationStart] = go_to_webinar_extract_start_timestamp($presentation);
    }
    if (!$presentationStart && $presentation->hasField('field_actual_start') && !$presentation->get('field_actual_start')->isEmpty()) {
      $presentationStart = (int) $presentation->get('field_actual_start')->value;
    }
    if ($csvStart && $presentationStart && date('Y-m-d', $csvStart) !== date('Y-m-d', (int) $presentationStart)) {
      $this->getLogger('go_to_webinar')->error('CSV upload rejected for presentation @nid: actual start date mismatch. presentation_date=@presentation_date csv_date=@csv_date presentation_timestamp=@presentation_timestamp csv_timestamp=@csv_timestamp', [
        '@nid' => (int) $presentation->id(),
        '@presentation_date' => date('Y-m-d H:i:s', (int) $presentationStart),
        '@csv_date' => date('Y-m-d H:i:s', $csvStart),
        '@presentation_timestamp' => (int) $presentationStart,
        '@csv_timestamp' => $csvStart,
      ]);
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Returns TRUE when the CSV title matches the start of a presentation title.
   */
  protected function csvTitleMatchesPresentation(string $csvTitle, NodeInterface $presentation): bool {
    foreach ($this->getNormalizedTitleCandidates($presentation) as $candidateTitle) {
      if ($candidateTitle !== '' && str_starts_with($candidateTitle, $csvTitle)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Returns normalized presentation title candidates for CSV title matching.
   */
  protected function getNormalizedTitleCandidates(NodeInterface $presentation): array {
    $candidateTitles = [
      $presentation->label(),
      $this->stripPresentationTitleDecorations($presentation->label()),
    ];

    if ($presentation->hasField('field_webinar_course') && !$presentation->get('field_webinar_course')->isEmpty()) {
      $course = $presentation->get('field_webinar_course')->entity;
      if ($course instanceof NodeInterface) {
        $candidateTitles[] = $course->label();
      }
    }

    return array_values(array_unique(array_filter(array_map(
      fn(string $title): string => $this->normalizeComparableText($title),
      array_filter($candidateTitles),
    ))));
  }

  /**
   * Removes local-only presentation title prefix and date suffix.
   */
  protected function stripPresentationTitleDecorations(string $title): string {
    $title = preg_replace('/^Presentation\s*-\s*/i', '', $title) ?: $title;
    $title = preg_replace('/\s*-\s*(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday),?\s+[A-Z][a-z]{2,8}\s+\d{1,2},\s+\d{4}\s*$/i', '', $title) ?: $title;
    return trim($title);
  }

  /**
   * Writes the presentation webinar ID directly to field storage.
   */
  protected function setPresentationWebinarIdDirectly(NodeInterface $presentation, string $webinarId): void {
    $webinarId = trim($webinarId);
    if ($webinarId === '' || !$presentation->hasField('field_webinar_id')) {
      return;
    }

    $database = \Drupal::database();
    $entityId = (int) $presentation->id();
    $revisionId = (int) $presentation->getRevisionId();
    $bundle = $presentation->bundle();
    $langcode = $presentation->language()->getId();
    $valueColumn = 'field_webinar_id_value';

    foreach (['node__field_webinar_id', 'node_revision__field_webinar_id'] as $table) {
      if (!$database->schema()->tableExists($table)) {
        continue;
      }

      $keys = [
        'entity_id' => $entityId,
        'deleted' => 0,
        'langcode' => $langcode,
        'delta' => 0,
      ];
      if ($table === 'node_revision__field_webinar_id') {
        $keys['revision_id'] = $revisionId;
      }

      $fields = [
        'bundle' => $bundle,
        $valueColumn => $webinarId,
      ];
      if ($table === 'node__field_webinar_id') {
        $fields['revision_id'] = $revisionId;
      }

      $database->merge($table)
        ->keys($keys)
        ->fields($fields)
        ->execute();
    }

    \Drupal::entityTypeManager()->getStorage('node')->resetCache([$entityId]);
    \Drupal\Core\Cache\Cache::invalidateTags($presentation->getCacheTagsToInvalidate());
  }

  /**
   * Normalizes text for strict-but-case-insensitive CSV/title comparison.
   */
  protected function normalizeComparableText(string $value): string {
    $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = preg_replace('/\s+/', ' ', trim($value)) ?: '';
    return mb_strtolower($value);
  }

}
