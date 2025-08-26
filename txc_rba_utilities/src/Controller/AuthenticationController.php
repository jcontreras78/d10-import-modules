<?php

namespace Drupal\txc_rba_utilities\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;

class AuthenticationController extends ControllerBase {

  protected $request;

  public function __construct(RequestStack $request_stack) {
    $this->request = $request_stack->getCurrentRequest();
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('request_stack')
    );
  }

  public function authenticate() {
    $client_id = $this->getConfig('client_id');
    $client_secret = $this->getConfig('client_secret');
    $redirect_uri = $this->getConfig('redirect_uri'); // Must match the one set in GoTo dev console
    $authorization_code = $this->request->query->get('code');

    if (!$authorization_code) {
      return new JsonResponse([
        'status' => 'error',
        'message' => 'Missing authorization code (?code=XYZ).',
      ], 400);
    }

        \Drupal::logger('txc_rba_utilities')->notice('Auth attempt with client_id: @id and redirect_uri: @uri', [
      '@id' => $client_id,
      '@uri' => $redirect_uri,
    ]);


    try {
      $client = \Drupal::httpClient();
      $server_type = \Drupal::config('txc_rba_utilities.settings')->get('server_type') ?? 'dev_clone';
      $token_url = 'https://authentication.logmeininc.com/oauth/token';
      $response = $client->request('POST', $token_url, [
        'form_params' => [
          'grant_type' => 'authorization_code',
          'code' => $authorization_code,
          'redirect_uri' => $redirect_uri,
        ],
        'headers' => [
          'Accept' => 'application/json',
          'Authorization' => 'Basic ' . base64_encode($client_id . ':' . $client_secret),
        ],
      ]);

      $data = json_decode($response->getBody(), true);
      $this->storeTokenData($data);
      // Fetch authenticated user info from GoToWebinar.
      if (!empty($data['access_token'])) {
        try {
          $userResponse = $client->request('GET', 'https://api.getgo.com/userInfo', [
            'headers' => [
              'Authorization' => 'Bearer ' . $data['access_token'],
              'Accept' => 'application/json',
            ],
          ]);
          $userData = json_decode($userResponse->getBody(), true);
          $config = \Drupal::service('config.factory')->getEditable('txc_rba_utilities.settings');
          $config->set('authenticated_user', $userData['email'] ?? 'Unknown');
          $config->set('authenticated_at', date('Y-m-d H:i:s'));
          $config->save();
        } catch (\Exception $userEx) {
          \Drupal::logger('txc_rba_utilities')->warning('Could not fetch user info: @message', ['@message' => $userEx->getMessage()]);
        }
      }
      return $this->redirect('txc_rba_utilities.settings');
    } catch (\Exception $e) {
      return new JsonResponse([
        'status' => 'error',
        'message' => $e->getMessage(),
      ], 500);
    }
  }

  public function refreshToken() {
    $client_id = $this->getConfig('client_id');
    $client_secret = $this->getConfig('client_secret');
    $refresh_token = $this->getConfig('refresh_token');

    if (!$refresh_token) {
      return new JsonResponse([
        'status' => 'error',
        'message' => 'Missing refresh token.',
      ], 400);
    }

    try {
      $client = \Drupal::httpClient();
      $server_type = \Drupal::config('txc_rba_utilities.settings')->get('server_type') ?? 'dev_clone';
      $token_url = 'https://authentication.logmeininc.com/oauth/token';
      $response = $client->request('POST', $token_url, [
        'form_params' => [
          'grant_type' => 'refresh_token',
          'refresh_token' => $refresh_token,
        ],
        'headers' => [
          'Accept' => 'application/json',
          'Authorization' => 'Basic ' . base64_encode($client_id . ':' . $client_secret),
        ],
      ]);

      $data = json_decode($response->getBody(), true);
      $this->storeTokenData($data);
      return new JsonResponse(['status' => 'success', 'data' => $data]);
    } catch (\Exception $e) {
      return new JsonResponse([
        'status' => 'error',
        'message' => $e->getMessage(),
      ], 500);
    }
  }

  public function manualTokenRefresh() {
    return $this->refreshToken();
  }

  public function redirectToGotoAuth() {
    $client_id = $this->getConfig('client_id');
    $redirect_uri = $this->getConfig('redirect_uri');

    if (!$client_id || !$redirect_uri) {
      $this->messenger()->addError($this->t('Missing Client ID or Redirect URI in configuration.'));
      return $this->redirect('<front>');
    }

    $auth_url = 'https://authentication.logmeininc.com/oauth/authorize?' . http_build_query([
      'client_id' => $client_id,
      'response_type' => 'code',
      'redirect_uri' => $redirect_uri,
    ]);

    return new \Drupal\Core\Routing\TrustedRedirectResponse($auth_url);
  }

  private function getConfig($key) {
    $config = \Drupal::config('txc_rba_utilities.settings');

    // Resolve dynamic keys for client_id and client_secret based on server_type.
    if ($key === 'client_id' || $key === 'client_secret') {
      $server_type = $config->get('server_type') ?? 'dev_clone';

      if ($server_type === 'new_server') {
        return $config->get($key . '_prod');
      } else {
        return $config->get($key . '_sandbox');
      }
    }

    return $config->get($key);
  }

  private function storeTokenData(array $data) {
    $config = \Drupal::service('config.factory')->getEditable('txc_rba_utilities.settings');
    if (isset($data['access_token'])) {
      $config->set('access_token', $data['access_token']);
    }
    if (isset($data['refresh_token'])) {
      $config->set('refresh_token', $data['refresh_token']);
    }
    if (isset($data['expires_in'])) {
      $config->set('token_expiration', time() + $data['expires_in']);
    }
    $config->save();
  }
}
