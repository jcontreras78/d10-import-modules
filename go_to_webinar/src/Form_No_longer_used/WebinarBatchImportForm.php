<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\go_to_webinar\Batch\WebinarBatchProcessor;

/**
 * Form to upload a CSV for webinar attendance import.
 */
class WebinarBatchImportForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'go_to_webinar_batch_import_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['csv_file'] = [
      '#type' => 'file',
      '#title' => $this->t('CSV file'),
      '#description' => $this->t('Upload a CSV file with headers: email, webinar_name, score (optional).'),
      '#required' => TRUE,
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
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $validators = ['file_validate_extensions' => ['csv']];
    $file = file_save_upload('csv_file', $validators, FALSE, 0);

    if (!$file) {
      $this->messenger()->addError($this->t('Failed to upload CSV.'));
      return;
    }

    $data = [];
    if (($handle = fopen($file->getFileUri(), 'r')) !== FALSE) {
      $headers = fgetcsv($handle);
      while (($row = fgetcsv($handle)) !== FALSE) {
        $data[] = array_combine($headers, $row);
      }
      fclose($handle);
    }

    $operations = [];
    foreach ($data as $row) {
      $operations[] = [
        [WebinarBatchProcessor::class, 'processRow'],
        [$row],
      ];
    }

    $batch = [
      'title' => $this->t('Importing Webinar Attendance...'),
      'operations' => $operations,
      'finished' => [WebinarBatchProcessor::class, 'finishBatch'],
    ];

    batch_set($batch);
  }
}
