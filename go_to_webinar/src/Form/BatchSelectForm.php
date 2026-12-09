<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Symfony\Component\DependencyInjection\ContainerInterface;

class BatchSelectForm extends FormBase {

  protected WebinarBatchStorage $batchStorage;

  public function __construct(WebinarBatchStorage $batchStorage) {
    $this->batchStorage = $batchStorage;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('go_to_webinar.batch_storage')
    );
  }

  public function getFormId(): string {
    return 'go_to_webinar_batch_select_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['webinar_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Webinar node ID'),
      '#required' => TRUE,
      '#description' => $this->t('Enter the webinar node ID to create a new manual batch.'),
      '#autocomplete_route_name' => 'go_to_webinar.batch_autocomplete',
    ];

    $form['actions'] = [
      '#type' => 'actions',
      'submit' => [
        '#type' => 'submit',
        '#value' => $this->t('Create new batch'),
      ],
    ];

    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $inputKey = $this->extractKey((string) $form_state->getValue('webinar_key'));
    if ($inputKey === '') {
      $form_state->setErrorByName('webinar_key', $this->t('Please enter a webinar node ID.'));
      return;
    }

    $presentation = NULL;
    $webinarKey = '';
    if (ctype_digit($inputKey)) {
      $storage = \Drupal::entityTypeManager()->getStorage('node');
      $node = $storage->load((int) $inputKey);
      if ($node && in_array($node->bundle(), ['webinar_presentation', 'manufacturer_webinar'], TRUE)) {
        $presentation = $node;
        $webinarKey = $this->normalizeWebinarKey((string) ($node->get('field_webinar_id')->value ?? ''), (string) $node->id());
      }
    }
    if (!$presentation && ctype_digit($inputKey)) {
      $webinarKey = $inputKey;
      $presentation = $this->batchStorage->loadPresentationByWebinarId($webinarKey);
    }
    if (!$presentation && $inputKey !== '') {
      $storage = \Drupal::entityTypeManager()->getStorage('node');
      $query = $storage->getQuery()
        ->condition('type', ['webinar_presentation', 'manufacturer_webinar'], 'IN')
        ->condition('title', $inputKey, 'CONTAINS')
        ->accessCheck(TRUE)
        ->sort('field_event_date.value', 'ASC')
        ->range(0, 1);
      $nids = $query->execute();
      if (!empty($nids)) {
        $nid = reset($nids);
        $node = $storage->load($nid);
        if ($node) {
          $presentation = $node;
          $webinarKey = $this->normalizeWebinarKey((string) ($node->get('field_webinar_id')->value ?? ''), (string) $node->id());
        }
      }
    }
    if (!$presentation) {
      $form_state->setErrorByName('webinar_key', $this->t('Please select a valid webinar node ID.'));
      return;
    }
    if ($webinarKey === '' || strlen($webinarKey) > 128) {
      $webinarKey = (string) $presentation->id();
    }
    $metadata = [
      'webinar_key' => $webinarKey,
      'webinar_title' => $presentation ? $presentation->label() : '',
      'batch_source' => 'manual',
    ];
    $batch = $this->batchStorage->createBatch($metadata);

    $form_state->setRedirect('go_to_webinar.manage_attendance_batch', [
      'batch' => (int) $batch->id(),
    ]);
  }

  protected function extractKey(string $input): string {
    $value = trim($input);
    if ($value === '') {
      return '';
    }
    if (preg_match('/\bNID\s*:\s*(\d+)/i', $value, $matches)) {
      return $matches[1];
    }
    $parts = explode('|', $value, 2);
    $first = trim($parts[0]);
    if (preg_match('/\bNID\s*:\s*(\d+)/i', $first, $matches)) {
      return $matches[1];
    }
    if (ctype_digit($first)) {
      return $first;
    }
    return '';
  }

  protected function normalizeWebinarKey(string $value, string $fallbackId): string {
    $value = trim($value);
    if ($value === '') {
      return $fallbackId;
    }
    if (strpos($value, '|') !== FALSE) {
      $parts = array_map('trim', explode('|', $value));
      if (isset($parts[1]) && $parts[1] !== '') {
        $value = $parts[1];
      }
      else {
        $value = $parts[0] ?? $value;
      }
    }
    if (preg_match('/\bNID\s*:\s*(\d+)/i', $value, $matches)) {
      $value = $matches[1];
    }
    return $value !== '' ? $value : $fallbackId;
  }

}
