<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Form to upload webinar attendance files.
 */
class WebinarUploadForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'webinar_upload_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['webinar_file'] = [
      '#type' => 'file',
      '#title' => $this->t('Attendance CSV (AJAX Upload – up to 20 rows)'),
      '#description' => [
        '#type' => 'container',
        'line1' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('<strong>File:</strong> CSV (comma-separated). Recommended maximum: 20 rows per upload.'),
          '#attributes' => ['class' => ['webinar-upload-desc']],
        ],
        'table' => [
          '#type' => 'table',
          '#header' => [$this->t('email'), $this->t('webinar_name'), $this->t('score (optional)')],
          '#rows' => [
            ['member@example.com', '"Thermal Envelope Basics"', '100'],
          ],
          '#attributes' => ['class' => ['webinar-upload-sample']],
        ],
      ],
      '#required' => TRUE,
      '#attributes' => [
        'accept' => '.csv,text/csv',
      ],
    ];

    $form['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Upload'),
      '#attributes' => [
        'class' => ['use-ajax'],
      ],
    ];

    $form['#attributes']['id'] = 'webinar-upload-form';
    $form['#attached']['library'][] = 'go_to_webinar/attendance_upload';

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Upload processing handled by AJAX controller; add friendly message.
    \Drupal::messenger()->addStatus($this->t('File submitted via JavaScript.'));
  }

}
