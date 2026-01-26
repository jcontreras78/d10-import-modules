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
    $utilitiesConfig = \Drupal::config('txc_rba_utilities.settings');
    $goToConfig = \Drupal::config('go_to_webinar.settings');

    $serverType = $utilitiesConfig->get('server_type') ?? 'dev_clone';
    if ($serverType === 'new_server') {
      $client_id = $utilitiesConfig->get('client_id_prod');
      $client_secret = $utilitiesConfig->get('client_secret_prod');
    }
    else {
      $client_id = $utilitiesConfig->get('client_id_sandbox');
      $client_secret = $utilitiesConfig->get('client_secret_sandbox');
    }

    $redirect_uri = $goToConfig->get('redirect_uri') ?: $utilitiesConfig->get('redirect_uri');

    $clientPreview = $client_id ? substr($client_id, 0, 6) . '…' : '(missing)';
    \Drupal::logger('txc_rba_utilities')->notice('Starting GoTo OAuth exchange (server type: @type, client: @client, redirect: @redirect)', [
      '@type' => $serverType,
      '@client' => $clientPreview,
      '@redirect' => $redirect_uri ?? '(missing)',
    ]);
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
      // Record token metadata for reference.
      if (!empty($data['access_token'])) {
        $now = date('Y-m-d H:i:s');

        $goToEditable = \Drupal::service('config.factory')->getEditable('go_to_webinar.settings');
        $goToEditable
          ->set('access_token', $data['access_token'])
          ->set('refresh_token', $data['refresh_token'] ?? '')
          ->set('token_expiration', !empty($data['expires_in']) ? (time() + (int) $data['expires_in']) : 0)
          ->set('authenticated_user', $this->request->get('username') ?? $goToEditable->get('authenticated_user'))
          ->set('authenticated_at', $now)
          ->save();

        \Drupal::logger('txc_rba_utilities')->notice('GoTo access token stored (expires in @expires seconds).', [
          '@expires' => $data['expires_in'] ?? 'unknown',
        ]);
      }
      return $this->redirect('txc_rba_utilities.settings');
    } catch (\Exception $e) {
      \Drupal::logger('txc_rba_utilities')->error('GoTo OAuth exchange failed: @message', ['@message' => $e->getMessage()]);
      return new JsonResponse([
        'status' => 'error',
        'message' => $e->getMessage(),
      ], 500);
    }
  }

  public function refreshToken() {
    $utilitiesConfig = \Drupal::config('txc_rba_utilities.settings');
    $goToConfig = \Drupal::config('go_to_webinar.settings');
    $serverType = $utilitiesConfig->get('server_type') ?? 'dev_clone';
    if ($serverType === 'new_server') {
      $client_id = $utilitiesConfig->get('client_id_prod');
      $client_secret = $utilitiesConfig->get('client_secret_prod');
    }
    else {
      $client_id = $utilitiesConfig->get('client_id_sandbox');
      $client_secret = $utilitiesConfig->get('client_secret_sandbox');
    }

    $refresh_token = $goToConfig->get('refresh_token') ?? $utilitiesConfig->get('refresh_token');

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
      \Drupal::logger('txc_rba_utilities')->notice('GoTo access token refreshed successfully.');
      return new JsonResponse(['status' => 'success', 'data' => $data]);
    } catch (\Exception $e) {
      \Drupal::logger('txc_rba_utilities')->error('GoTo token refresh failed: @message', ['@message' => $e->getMessage()]);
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
    $utilitiesConfig = \Drupal::config('txc_rba_utilities.settings');
    $goToConfig = \Drupal::config('go_to_webinar.settings');
    $serverType = $utilitiesConfig->get('server_type') ?? 'dev_clone';
    if ($serverType === 'new_server') {
      $client_id = $utilitiesConfig->get('client_id_prod');
    }
    else {
      $client_id = $utilitiesConfig->get('client_id_sandbox');
    }

    $redirect_uri = $goToConfig->get('redirect_uri') ?: $utilitiesConfig->get('redirect_uri');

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

  private function storeTokenData(array $data) {
    $goToEditable = \Drupal::service('config.factory')->getEditable('go_to_webinar.settings');

    if (isset($data['access_token'])) {
      $goToEditable->set('access_token', $data['access_token']);
    }
    if (isset($data['refresh_token'])) {
      $goToEditable->set('refresh_token', $data['refresh_token']);
    }
    if (isset($data['expires_in'])) {
      $goToEditable->set('token_expiration', time() + $data['expires_in']);
    }
    if (!empty($data['account_key'])) {
      $goToEditable->set('account_key', $data['account_key']);
    }

    $goToEditable->save();
  }
}
