<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\go_to_webinar\Services\GoToWebinarCsvParser;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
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

    $form['csv_file'] = [
      '#type' => 'file',
      '#title' => $this->t('Attendance CSV (Batch Import – no row limit)'),
      '#description' => [
        '#type' => 'container',
        'line1' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('<strong>File:</strong> CSV (comma-separated). Recommended maximum: 500 rows per upload (larger files are accepted).'),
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
      return;
    }
    // Quick content check: reject files containing NUL bytes and ensure commas.
    $snippet = file_get_contents($uri, FALSE, NULL, 0, 4096) ?: '';
    if (strpos($snippet, "\0") !== FALSE || strpos($snippet, ',') === FALSE) {
      $this->messenger()->addError($this->t('The uploaded file is not recognized as a valid CSV.'));
      return;
    }
    try {
      $parsed = $this->csvParser->parse($uri);
      $key = $parsed['metadata']['webinar_key'] ?? '';
      if ($key && $this->batchStorage->batchExistsForWebinarKey($key)) {
        $this->messenger()->addError($this->t('A batch for webinar ID @key has already been uploaded.', ['@key' => $key]));
        return;
      }
      // Require a presentation node for the provided webinar key before
      // allowing upload, so calculations can reference a single canonical
      // start time.
      if (!$key || !$this->batchStorage->presentationExistsForWebinarKey($key)) {
        $this->messenger()->addError($this->t('No webinar presentation found for webinar ID @key. Create the presentation (with Actual Start) before uploading attendance.', ['@key' => $key ?: $this->t('n/a')]));
        return;
      }
      // Ensure the presentation has an Actual Start timestamp.
      $presentation = $this->batchStorage->loadPresentationByWebinarId($key);
      if (!$presentation || !$presentation->hasField('field_actual_start') || $presentation->get('field_actual_start')->isEmpty() || !(int) $presentation->get('field_actual_start')->value) {
        $this->messenger()->addError($this->t('The presentation for webinar ID @key is missing an Actual Start. Please set the Actual Start on the presentation and try again.', ['@key' => $key]));
        return;
      }
      $batchNode = $this->batchStorage->createBatch($parsed['metadata']);
      // Recalculate minutes against the presentation's event start
      // (field_event_date), clamping any time before the event start.
      $startTs = NULL;
      if (function_exists('go_to_webinar_extract_start_timestamp')) {
        $presentation = $this->batchStorage->loadPresentationByWebinarId($key);
        if ($presentation) {
          [$startTs] = go_to_webinar_extract_start_timestamp($presentation);
        }
      }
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
      $this->messenger()->addStatus($this->t('Upload successful. Batch ID %label.', [
        '%label' => $batchNode->label(),
      ]));
      $form_state->setRedirect('<current>');
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Failed to process report: @message', ['@message' => $e->getMessage()]));
      $this->getLogger('go_to_webinar')->error('Batch import error: @message', ['@message' => $e->getMessage()]);
    }
  }

}
