<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

class WebinarUploadForm extends FormBase {

  public function getFormId(): string {
    return 'webinar_upload_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['webinar_file'] = [
      '#type' => 'file',
      '#title' => $this->t('Upload Webinar Attendance File'),
      '#required' => TRUE,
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

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Upload is handled via JS and UploadHandlerController
    \Drupal::messenger()->addStatus($this->t('File submitted via JavaScript.'));
  }

}