<?php

namespace Drupal\txc_goto_webinar_users\Service;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\go_to_webinar\Services\GoToWebinarService;
use Drupal\node\NodeInterface;
use Drupal\profile\Entity\ProfileInterface;
use Drupal\txc_goto_webinar_users\Exception\WebinarRegistrationException;
use Drupal\webform\WebformSubmissionInterface;
use Psr\Log\LoggerInterface;

/**
 * Handles registering authenticated users for GoTo webinars.
 */
class WebinarRegistrar {

  protected GoToWebinarService $goToWebinarService;
  protected EntityTypeManagerInterface $entityTypeManager;
  protected LoggerInterface $logger;

  public function __construct(GoToWebinarService $goToWebinarService, EntityTypeManagerInterface $entityTypeManager, LoggerInterface $logger) {
    $this->goToWebinarService = $goToWebinarService;
    $this->entityTypeManager = $entityTypeManager;
    $this->logger = $logger;
  }

  /**
   * Registers the submission's owner for the referenced webinar.
   *
   * @throws \Drupal\txc_goto_webinar_users\Exception\WebinarRegistrationException
   */
  public function registerSubmission(WebformSubmissionInterface $submission, FormStateInterface $formState): array {
    // Skip if a join link is already present.
    $existingJoinLink = $submission->getElementData('join_link');
    if (is_string($existingJoinLink) && $existingJoinLink !== '') {
      return ['join_link' => $existingJoinLink];
    }

    $webform = $submission->getWebform();
    $hasTargetElement = $webform && $webform->getElement('webinar_presentation_node_id');

    $webinarNodeId = $this->extractWebinarNodeId($submission, $formState);
    if (!$webinarNodeId) {
      if ($hasTargetElement) {
        $message = sprintf('Missing webinar_presentation_node_id value on submission %d.', $submission->id());
        $this->logger->error($message, [
          'submission_id' => $submission->id(),
          'webform_id' => $webform ? $webform->id() : NULL,
        ]);
        throw new WebinarRegistrationException($message);
      }

      // Nothing to do if the form does not expose the webinar reference element.
      return [];
    }

    $webinarKey = $this->resolveWebinarKey($webinarNodeId);
    $registrant = $this->buildRegistrantPayload($submission);

    $response = $this->registerWithRetry($webinarKey, $registrant, (int) $submission->id());
    $joinUrl = $this->extractJoinLink($response);

    if (!$joinUrl) {
      $message = sprintf('GoTo webinar registration for %s (%s) did not return a join link.', $registrant['email'], $webinarKey);
      $this->logger->warning($message, [
        '@email' => $registrant['email'],
        '@webinar' => $webinarKey,
      ]);
      throw new WebinarRegistrationException($message);
    }

    return [
      'join_link' => $joinUrl,
      'response' => $response,
    ];
  }

  /**
   * Extracts the webinar node ID from the submission or form state.
   */
  protected function extractWebinarNodeId(WebformSubmissionInterface $submission, FormStateInterface $formState): ?int {
    $data = $submission->getData();
    $rawReference = $this->findValueByKey($data, 'webinar_presentation_node_id');
    if ($rawReference === NULL) {
      $rawReference = $form_state->getValue('webinar_presentation_node_id');
    }

    if (empty($rawReference)) {
      $rawReference = $this->deriveNodeIdFromSubmissionData($data);
      if (!$rawReference) {
        $sourceEntity = $submission->getSourceEntity();
        if ($sourceEntity instanceof NodeInterface) {
          return (int) $sourceEntity->id();
        }
        return NULL;
      }
    }

    if (is_array($rawReference)) {
      if (isset($rawReference['target_id'])) {
        $rawReference = $rawReference['target_id'];
      }
      elseif (isset($rawReference[0]['target_id'])) {
        $rawReference = $rawReference[0]['target_id'];
      }
      elseif (isset($rawReference[0])) {
        $rawReference = $rawReference[0];
      }
    }

    if (!is_scalar($rawReference)) {
      return NULL;
    }

    $rawReference = trim((string) $rawReference);
    if ($rawReference === '') {
      return NULL;
    }

    return (int) $rawReference;
  }

  /**
   * Attempts to infer a webinar node ID from arbitrary submission data.
   */
  protected function deriveNodeIdFromSubmissionData(array $data): ?int {
    foreach ($data as $key => $value) {
      if (!is_string($key) || stripos($key, 'webinar') === FALSE) {
        continue;
      }

      if (is_scalar($value) && $value !== '') {
        return (int) $value;
      }

      if (is_array($value)) {
        if (isset($value['target_id']) && $value['target_id'] !== '') {
          return (int) $value['target_id'];
        }
        if (isset($value[0]['target_id']) && $value[0]['target_id'] !== '') {
          return (int) $value[0]['target_id'];
        }
      }
    }

    return NULL;
  }

  /**
   * Recursively searches for the first matching key in submission data.
   */
  protected function findValueByKey($data, string $needle) {
    if (is_array($data)) {
      foreach ($data as $key => $value) {
        if ($key === $needle) {
          return $value;
        }
        if (is_array($value)) {
          $found = $this->findValueByKey($value, $needle);
          if ($found !== NULL) {
            return $found;
          }
        }
      }
    }
    return NULL;
  }

  /**
   * Resolves the GoTo webinar key from the referenced node.
   *
   * @throws \Drupal\txc_goto_webinar_users\Exception\WebinarRegistrationException
   */
  protected function resolveWebinarKey(int $nodeId): string {
    /** @var \Drupal\Core\Entity\EntityStorageInterface $nodeStorage */
    $nodeStorage = $this->entityTypeManager->getStorage('node');
    $node = $nodeStorage instanceof EntityStorageInterface ? $nodeStorage->load($nodeId) : NULL;

    if (!$node instanceof NodeInterface) {
      throw new WebinarRegistrationException(sprintf('Unable to load webinar presentation node %d.', $nodeId));
    }

    if (!$node->hasField('field_webinar_key') || $node->get('field_webinar_key')->isEmpty()) {
      throw new WebinarRegistrationException(sprintf('Webinar presentation node %d is missing a GoTo webinar key.', $nodeId));
    }

    $webinarKey = $node->get('field_webinar_key')->value;
    $webinarKey = trim((string) $webinarKey);

    if ($webinarKey === '') {
      throw new WebinarRegistrationException(sprintf('Webinar presentation node %d has an empty GoTo webinar key.', $nodeId));
    }

    return $webinarKey;
  }

  /**
   * Builds the registrant payload from the submission owner and profile.
   *
   * @throws \Drupal\txc_goto_webinar_users\Exception\WebinarRegistrationException
   */
  protected function buildRegistrantPayload(WebformSubmissionInterface $submission): array {
    $account = $submission->getOwner();
    if (!$account instanceof AccountInterface) {
      throw new WebinarRegistrationException('Only authenticated users can register for webinars.');
    }

    $profile = $this->loadContactProfile($account);
    if (!$profile instanceof ProfileInterface) {
      throw new WebinarRegistrationException(sprintf('No contact information profile found for user %d.', $account->id()));
    }

    $firstName = $this->getProfileFieldValue($profile, 'field_first_name');
    $lastName = $this->getProfileFieldValue($profile, 'field_last_name');

    if ($firstName === '' || $lastName === '') {
      throw new WebinarRegistrationException(sprintf('Contact profile for user %d is missing first or last name.', $account->id()));
    }

    $email = $this->resolveEmail($profile, $account);
    if ($email === '') {
      throw new WebinarRegistrationException(sprintf('Unable to determine email address for user %d.', $account->id()));
    }

    return [
      'firstName' => $firstName,
      'lastName' => $lastName,
      'email' => $email,
    ];
  }

  /**
   * Attempts to register and retries once if the first attempt fails.
   *
   * @throws \Drupal\txc_goto_webinar_users\Exception\WebinarRegistrationException
   */
  protected function registerWithRetry(string $webinarKey, array $registrant, int $submissionId = 0): array {
    $attempts = 0;
    $exceptions = [];

    while ($attempts < 2) {
      $attempts++;
      try {
        return $this->goToWebinarService->registerRegistrant($webinarKey, $registrant);
      }
      catch (\Throwable $throwable) {
        $exceptions[] = $throwable;
        $this->logger->warning('Attempt @attempt to register @email for webinar @webinar failed: @message', [
          '@attempt' => $attempts,
          '@email' => $registrant['email'],
          '@webinar' => $webinarKey,
          '@message' => $throwable->getMessage(),
        ]);
      }
    }

    $final = end($exceptions);
    $message = $final ? $final->getMessage() : 'Unknown error';

    throw new WebinarRegistrationException(sprintf('Failed to register %s for webinar %s after %d attempts: %s', $registrant['email'], $webinarKey, $attempts, $message), 0, $final instanceof \Throwable ? $final : NULL);
  }

  /**
   * Loads the contact profile for the given account.
   */
  protected function loadContactProfile(AccountInterface $account): ?ProfileInterface {
    if (!$this->entityTypeManager->hasDefinition('profile')) {
      return NULL;
    }

    $storage = $this->entityTypeManager->getStorage('profile');
    if (!$storage instanceof EntityStorageInterface) {
      return NULL;
    }

    $profiles = $storage->loadByProperties([
      'type' => 'contact_information',
      'uid' => $account->id(),
    ]);

    if (empty($profiles)) {
      // Fallback to loadByUser in case profiles are inactive or have multiple.
      if (method_exists($storage, 'loadByUser')) {
        $profiles = $storage->loadByUser($account, 'contact_information', TRUE);
      }
    }

    if (empty($profiles)) {
      return NULL;
    }

    $profile = reset($profiles);
    return $profile instanceof ProfileInterface ? $profile : NULL;
  }

  /**
   * Resolves the email address from the profile or user entity.
   */
  protected function resolveEmail(ProfileInterface $profile, AccountInterface $account): string {
    $emailFields = [
      'field_email',
      'mail',
      'field_work_email',
    ];

    foreach ($emailFields as $fieldName) {
      if ($profile->hasField($fieldName) && !$profile->get($fieldName)->isEmpty()) {
        $value = trim((string) $profile->get($fieldName)->value);
        if ($value !== '') {
          return $value;
        }
      }
    }

    $accountMail = trim((string) $account->getEmail());
    return $accountMail;
  }

  /**
   * Helper to fetch a string value from the profile.
   */
  protected function getProfileFieldValue(ProfileInterface $profile, string $fieldName): string {
    if ($profile->hasField($fieldName) && !$profile->get($fieldName)->isEmpty()) {
      return trim((string) $profile->get($fieldName)->value);
    }
    return '';
  }

  /**
   * Extracts the join link from the GoTo API response.
   */
  protected function extractJoinLink(array $response): ?string {
    $candidates = [
      $response['joinUrl'] ?? NULL,
      $response['joinLink'] ?? NULL,
      $response['joinlink'] ?? NULL,
    ];

    foreach ($candidates as $candidate) {
      if (!empty($candidate) && is_string($candidate)) {
        return trim($candidate);
      }
    }

    return NULL;
  }

}
