<?php

namespace Drupal\go_to_webinar\Services;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ConfigBase;
use Drupal\Core\Config\EditableConfig;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

class GoToWebinarService {

  protected ClientInterface $httpClient;
  protected LoggerInterface $logger;
  protected ConfigFactoryInterface $configFactory;

  public function __construct(ClientInterface $http_client, LoggerInterface $logger, ConfigFactoryInterface $config_factory) {
    $this->httpClient = $http_client;
    $this->logger = $logger;
    $this->configFactory = $config_factory;
  }

  /**
   * Fetch upcoming webinars for the authenticated organizer.
   */
  public function fetchUpcomingWebinars(?string $accessToken = NULL, ?string $organizerKey = NULL): array {
    $token = $accessToken ?? $this->getAccessToken();
    $organizer = $organizerKey ?? $this->getOrganizerKey();

    if (empty($token) || empty($organizer)) {
      $this->logger->error('GoTo webinar request aborted: missing credentials (token_present=@token, organizer_present=@organizer).', [
        '@token' => empty($token) ? 'no' : 'yes',
        '@organizer' => empty($organizer) ? 'no' : 'yes',
      ]);
      throw new \RuntimeException('GoTo Webinar credentials are not configured.');
    }

    try {
      $response = $this->requestWithTokenRefreshRetry(
        'GET',
        sprintf('https://api.getgo.com/G2W/rest/v2/organizers/%s/webinars', $organizer),
        [
          'headers' => [
            'Accept' => 'application/json',
          ],
        ],
        $accessToken
      );

      $data = json_decode($response->getBody()->getContents(), TRUE);
      return $data ?? [];
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to fetch webinars: @message', ['@message' => $e->getMessage()]);
      throw $e;
    }
  }

  /**
   * Creates a webinar using the GoTo Webinar REST API.
   *
   * @param array $payload
   *   The webinar payload to POST to the GoTo API.
   * @param string|null $accessToken
   *   Optional access token override.
   * @param string|null $organizerKey
   *   Optional organizer key override.
   *
   * @return array
   *   The decoded API response.
   *
   * @throws \RuntimeException
   *   When credentials are missing or the API returns an error.
   */
  public function createWebinar(array $payload, ?string $accessToken = NULL, ?string $organizerKey = NULL): array {
    $token = $accessToken ?? $this->getAccessToken();
    $organizer = $organizerKey ?? $this->getOrganizerKey();

    if (empty($token) || empty($organizer)) {
      throw new \RuntimeException('GoTo Webinar credentials are not configured.');
    }

    $endpoint = sprintf('https://api.getgo.com/G2W/rest/v2/organizers/%s/webinars', $organizer);

    $tokenPreview = substr($token, 0, 6) . '…';
    $this->logger->debug('Calling GoTo createWebinar endpoint @endpoint for organizer @organizer (token preview: @token). Payload: @payload', [
      '@endpoint' => $endpoint,
      '@organizer' => $organizer,
      '@token' => $tokenPreview,
      '@payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    ]);

    try {
      $response = $this->requestWithTokenRefreshRetry(
        'POST',
        $endpoint,
        [
          'headers' => [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
          ],
          'json' => $payload,
          'timeout' => 30,
        ],
        $accessToken
      );

      $data = json_decode((string) $response->getBody(), TRUE) ?? [];

      $this->logger->debug('GoTo createWebinar response status @status; headers: @headers', [
        '@status' => $response->getStatusCode(),
        '@headers' => json_encode($response->getHeaders(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      ]);

      if (empty($data['webinarKey'])) {
        throw new \RuntimeException('GoTo Webinar API response did not include a webinarKey.');
      }

      $verification = $this->fetchWebinarByKey($data['webinarKey'], $token, $organizer);
      if (!empty($verification)) {
        $this->logger->notice('Verified GoTo webinar @key exists for organizer @organizer; status: @status; start: @start', [
          '@key' => $data['webinarKey'],
          '@organizer' => $organizer,
          '@status' => $verification['status'] ?? 'unknown',
          '@start' => $verification['times'][0]['startTime'] ?? 'n/a',
        ]);
        $data['_verification'] = $verification;
      }
      else {
        $this->logger->warning('Unable to verify GoTo webinar @key immediately after creation for organizer @organizer.', [
          '@key' => $data['webinarKey'],
          '@organizer' => $organizer,
        ]);
      }

      return $data;
    }
    catch (RequestException $e) {
      $message = $e->hasResponse() ? (string) $e->getResponse()->getBody() : $e->getMessage();
      $this->logger->error('GoTo Webinar API request failed: @message', ['@message' => $message]);
      throw new \RuntimeException($message, 0, $e);
    }
    catch (\Exception $e) {
      $this->logger->error('GoTo Webinar API request failed: @message', ['@message' => $e->getMessage()]);
      throw new \RuntimeException($e->getMessage(), 0, $e);
    }
  }

  /**
   * Download the attendee report for a webinar as CSV text.
   *
   * The endpoint may be overridden via go_to_webinar.settings:attendee_report_endpoint.
   * Use {organizerKey} and {webinarKey} placeholders in the endpoint template.
   */
  public function fetchAttendeeReportCsv(string $webinarKey, ?string $accessToken = NULL, ?string $organizerKey = NULL): string {
    $token = $accessToken ?? $this->getAccessToken();
    $organizer = $organizerKey ?? $this->getOrganizerKey();

    if (empty($token) || empty($organizer)) {
      throw new \RuntimeException('GoTo Webinar credentials are not configured.');
    }

    $endpointTemplate = (string) ($this->configFactory->get('go_to_webinar.settings')->get('attendee_report_endpoint') ?? '');
    if ($endpointTemplate === '') {
      $endpointTemplate = 'https://api.getgo.com/G2W/rest/v2/organizers/{organizerKey}/webinars/{webinarKey}/attendees';
    }
    $endpoint = strtr($endpointTemplate, [
      '{organizerKey}' => $organizer,
      '{webinarKey}' => $webinarKey,
    ]);

    try {
      $response = $this->requestWithTokenRefreshRetry(
        'GET',
        $endpoint,
        [
          'headers' => [
            'Accept' => 'text/csv',
          ],
          'timeout' => 60,
        ],
        $accessToken
      );
      $body = (string) $response->getBody();
      if ($body === '') {
        throw new \RuntimeException('Attendee report response was empty.');
      }
      $trimmed = ltrim($body);
      if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
        throw new \RuntimeException('Attendee report endpoint returned JSON; configure a CSV report endpoint in go_to_webinar.settings.attendee_report_endpoint.');
      }
      return $body;
    }
    catch (RequestException $e) {
      $message = $e->hasResponse() ? (string) $e->getResponse()->getBody() : $e->getMessage();
      $this->logger->error('GoTo Webinar attendee report request failed: @message', ['@message' => $message]);
      throw new \RuntimeException($message, 0, $e);
    }
    catch (\Exception $e) {
      $this->logger->error('GoTo Webinar attendee report request failed: @message', ['@message' => $e->getMessage()]);
      throw new \RuntimeException($e->getMessage(), 0, $e);
    }
  }

  protected function getAccessToken(): ?string {
    $goToConfig = $this->configFactory->get('go_to_webinar.settings');
    if ($goToConfig) {
      $token = $goToConfig->get('access_token');
      $expiration = $goToConfig->get('token_expiration');
      if ($token) {
        if ($this->tokenIsValid($expiration)) {
          return trim($token);
        }

        $this->logger->notice('GoTo access token from go_to_webinar settings expired. Attempting refresh.');
        $refreshed = $this->refreshAccessToken();
        if ($refreshed) {
          return $refreshed;
        }
      }
      elseif ($goToConfig->get('refresh_token')) {
        $this->logger->notice('GoTo access token missing from go_to_webinar settings. Attempting refresh.');
        $refreshed = $this->refreshAccessToken();
        if ($refreshed) {
          return $refreshed;
        }
      }
    }

    $utilities = $this->configFactory->get('txc_rba_utilities.settings');
    if ($utilities) {
      $token = $utilities->get('access_token');
      $expiration = $utilities->get('token_expiration');
      if ($token) {
        if ($this->tokenIsValid($expiration)) {
          return trim($token);
        }

        $this->logger->notice('GoTo access token from txc_rba_utilities settings expired. Attempting refresh.');
        $refreshed = $this->refreshAccessToken();
        if ($refreshed) {
          return $refreshed;
        }
      }
      elseif ($utilities->get('refresh_token')) {
        $this->logger->notice('GoTo access token missing from txc_rba_utilities settings. Attempting refresh.');
        $refreshed = $this->refreshAccessToken();
        if ($refreshed) {
          return $refreshed;
        }
      }
    }

    return NULL;
  }

  protected function getOrganizerKey(): ?string {
    $config = $this->configFactory->get('go_to_webinar.settings');
    if ($config && ($key = $config->get('organizer_key'))) {
      return trim($key);
    }

    $utilities = $this->configFactory->get('txc_rba_utilities.settings');
    if ($utilities && ($legacyKey = $utilities->get('organizer_key'))) {
      return trim($legacyKey);
    }

    $key = getenv('GOTO_WEBINAR_ORGANIZER_KEY') ?: getenv('GOTO_ORGANIZER_KEY');
    return $key ? trim($key) : NULL;
  }

  private function tokenIsValid($expiration): bool {
    if (empty($expiration)) {
      return FALSE;
    }
    $expiration = (int) $expiration;
    $buffer = 300; // 5 minutes.
    return $expiration > (time() + $buffer);
  }

  private function refreshAccessToken(): ?string {
    $utilities = $this->configFactory->getEditable('txc_rba_utilities.settings');
    $goToConfig = $this->configFactory->getEditable('go_to_webinar.settings');

    if (!$utilities && !$goToConfig) {
      return NULL;
    }

    $refreshSource = $this->resolveRefreshSource($goToConfig, $utilities);
    $refreshToken = $refreshSource?->get('refresh_token');

    if (empty($refreshToken)) {
      $this->logger->warning('Unable to refresh GoTo access token: no refresh token stored.');
      return NULL;
    }

    $credentialsSource = $this->resolveCredentialsSource($goToConfig, $utilities);
    [$clientId, $clientSecret] = $this->resolveClientCredentials($credentialsSource);
    if (empty($clientId) || empty($clientSecret)) {
      $this->logger->warning('Unable to refresh GoTo access token: missing client credentials.');
      return NULL;
    }

    try {
      $response = $this->httpClient->request('POST', 'https://authentication.logmeininc.com/oauth/token', [
        'form_params' => [
          'grant_type' => 'refresh_token',
          'refresh_token' => $refreshToken,
        ],
        'headers' => [
          'Accept' => 'application/json',
          'Authorization' => 'Basic ' . base64_encode($clientId . ':' . $clientSecret),
        ],
      ]);

      $data = json_decode((string) $response->getBody(), TRUE) ?? [];
      if (empty($data['access_token'])) {
        $this->logger->error('GoTo token refresh response did not include an access_token.');
        return NULL;
      }

      if ($utilities) {
        $utilities->set('access_token', $data['access_token']);
        if (isset($data['refresh_token'])) {
          $utilities->set('refresh_token', $data['refresh_token']);
        }
        if (isset($data['expires_in'])) {
          $utilities->set('token_expiration', time() + (int) $data['expires_in']);
        }
        $utilities->save();
      }

      if ($goToConfig) {
        $goToConfig->set('access_token', $data['access_token']);
        if (isset($data['refresh_token'])) {
          $goToConfig->set('refresh_token', $data['refresh_token']);
        }
        if (isset($data['expires_in'])) {
          $goToConfig->set('token_expiration', time() + (int) $data['expires_in']);
        }
        $goToConfig->save();
      }

      $this->logger->notice('Successfully refreshed GoTo access token.');
      return trim($data['access_token']);
    }
    catch (RequestException $e) {
      $message = $e->hasResponse() ? (string) $e->getResponse()->getBody() : $e->getMessage();
      $this->logger->error('Failed to refresh GoTo access token: @message', ['@message' => $message]);
      return NULL;
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to refresh GoTo access token: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }
  }

  private function resolveClientCredentials($config): array {
    $serverType = $config->get('server_type') ?? 'dev_clone';
    if ($serverType === 'new_server') {
      return [
        $config->get('client_id_prod'),
        $config->get('client_secret_prod'),
      ];
    }

    return [
      $config->get('client_id_sandbox'),
      $config->get('client_secret_sandbox'),
    ];
  }

  private function resolveRefreshSource(?ConfigBase $goToConfig, ?ConfigBase $utilities): ?ConfigBase {
    if ($goToConfig && $goToConfig->get('refresh_token')) {
      return $goToConfig;
    }
    if ($utilities && $utilities->get('refresh_token')) {
      return $utilities;
    }
    return NULL;
  }

  private function resolveCredentialsSource(?ConfigBase $goToConfig, ?ConfigBase $utilities): ?ConfigBase {
    foreach ([$utilities, $goToConfig] as $config) {
      if (!$config) {
        continue;
      }
      [$clientId, $clientSecret] = $this->resolveClientCredentials($config);
      if (!empty($clientId) && !empty($clientSecret)) {
        return $config;
      }
    }
    return $goToConfig ?? $utilities;
  }

  private function requestWithTokenRefreshRetry(string $method, string $url, array $options = [], ?string $accessTokenOverride = NULL): ResponseInterface {
    $useOverride = !empty($accessTokenOverride);
    $token = $accessTokenOverride ?: $this->getAccessToken();
    if (empty($token)) {
      throw new \RuntimeException('GoTo Webinar credentials are not configured.');
    }

    $options['headers'] = ($options['headers'] ?? []) + [
      'Authorization' => 'Bearer ' . $token,
    ];

    try {
      return $this->httpClient->request($method, $url, $options);
    }
    catch (RequestException $e) {
      if ($useOverride || !$this->shouldRetryWithRefresh($e)) {
        throw $e;
      }

      $this->logger->notice('GoTo API request returned an auth failure. Attempting token refresh and retry.');
      $refreshedToken = $this->refreshAccessToken();
      if (empty($refreshedToken)) {
        throw $e;
      }

      $options['headers']['Authorization'] = 'Bearer ' . $refreshedToken;
      return $this->httpClient->request($method, $url, $options);
    }
  }

  private function shouldRetryWithRefresh(RequestException $e): bool {
    if (!$e->hasResponse()) {
      return FALSE;
    }

    $status = $e->getResponse()->getStatusCode();
    return in_array($status, [401, 403], TRUE);
  }

  private function fetchWebinarByKey(string $webinarKey, ?string $accessToken, ?string $organizerKey): array {
    if (empty($accessToken) || empty($organizerKey)) {
      return [];
    }

    try {
      $endpoint = sprintf('https://api.getgo.com/G2W/rest/v2/organizers/%s/webinars/%s', $organizerKey, $webinarKey);
      $response = $this->requestWithTokenRefreshRetry(
        'GET',
        $endpoint,
        [
          'headers' => [
            'Accept' => 'application/json',
          ],
          'timeout' => 30,
        ],
        $accessToken
      );

      $body = json_decode((string) $response->getBody(), TRUE) ?? [];
      $this->logger->debug('Verification response for webinar @key: status @status, payload @payload', [
        '@key' => $webinarKey,
        '@status' => $response->getStatusCode(),
        '@payload' => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      ]);

      return $body;
    }
    catch (RequestException $e) {
      $message = $e->hasResponse() ? (string) $e->getResponse()->getBody() : $e->getMessage();
      $this->logger->warning('Failed to verify GoTo webinar @key: @message', [
        '@key' => $webinarKey,
        '@message' => $message,
      ]);
    }
    catch (\Exception $e) {
      $this->logger->warning('Failed to verify GoTo webinar @key: @message', [
        '@key' => $webinarKey,
        '@message' => $e->getMessage(),
      ]);
    }

    return [];
  }

  /**
   * Registers an attendee for a GoTo webinar.
   *
   * @param string $webinarKey
   *   The GoTo webinar key.
   * @param array $registrant
   *   An array containing 'firstName', 'lastName', and 'email'.
   * @param string|null $accessToken
   *   Optional override for the access token.
   * @param string|null $organizerKey
   *   Optional override for the organizer key.
   *
   * @return array
   *   Decoded API response containing registrant details.
   *
   * @throws \InvalidArgumentException|\RuntimeException
   *   Throws when required data or credentials are missing, or the API call
   *   fails.
   */
  public function registerRegistrant(string $webinarKey, array $registrant, ?string $accessToken = NULL, ?string $organizerKey = NULL): array {
    $webinarKey = trim($webinarKey);
    if ($webinarKey === '') {
      throw new \InvalidArgumentException('A webinar key is required to register an attendee.');
    }

    $requiredKeys = ['firstName', 'lastName', 'email'];
    foreach ($requiredKeys as $requiredKey) {
      if (empty($registrant[$requiredKey])) {
        throw new \InvalidArgumentException(sprintf('Missing required registrant value: %s.', $requiredKey));
      }
    }

    $token = $accessToken ?? $this->getAccessToken();
    $organizer = $organizerKey ?? $this->getOrganizerKey();

    if (empty($token) || empty($organizer)) {
      throw new \RuntimeException('GoTo Webinar credentials are not configured.');
    }

    $endpoint = sprintf('https://api.getgo.com/G2W/rest/v2/organizers/%s/webinars/%s/registrants', $organizer, $webinarKey);
    $payload = [
      'firstName' => (string) $registrant['firstName'],
      'lastName' => (string) $registrant['lastName'],
      'email' => (string) $registrant['email'],
    ];
    if (!empty($registrant['source'])) {
      $payload['source'] = (string) $registrant['source'];
    }

    $this->logger->debug('Registering GoTo webinar attendee at @endpoint for @email. Payload: @payload', [
      '@endpoint' => $endpoint,
      '@email' => $payload['email'],
      '@payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    ]);

    try {
      $response = $this->requestWithTokenRefreshRetry(
        'POST',
        $endpoint,
        [
          'headers' => [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
          ],
          'json' => $payload,
          'timeout' => 30,
        ],
        $accessToken
      );

      $data = json_decode((string) $response->getBody(), TRUE) ?? [];

      $this->logger->notice('Registered @email for GoTo webinar @webinar. Response status @status.', [
        '@email' => $payload['email'],
        '@webinar' => $webinarKey,
        '@status' => $response->getStatusCode(),
      ]);
      $this->logger->debug('GoTo webinar registration response for @email (@webinar): @response', [
        '@email' => $payload['email'],
        '@webinar' => $webinarKey,
        '@response' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      ]);

      return $data;
    }
    catch (RequestException $e) {
      if ($e->hasResponse()) {
        $response = $e->getResponse();
        $body = json_decode((string) $response->getBody(), TRUE) ?? [];
        $status = $response->getStatusCode();

        // Treat "already registered" responses as success so downstream logic
        // can continue and store the existing join link.
        if ($status === 409 && !empty($body['joinUrl'])) {
          $this->logger->notice('Registrant @email already registered for GoTo webinar @webinar. Returning existing join link.', [
            '@email' => $payload['email'],
            '@webinar' => $webinarKey,
          ]);
          return $body;
        }

        $message = (string) $response->getBody();
        $this->logger->error('GoTo webinar registration HTTP error for webinar @webinar (status @status) and email @email. Body: @body', [
          '@webinar' => $webinarKey,
          '@status' => $status,
          '@email' => $payload['email'],
          '@body' => $message,
        ]);
      }
      else {
        $message = $e->getMessage();
        $this->logger->error('GoTo webinar registration transport error for webinar @webinar and email @email: @message', [
          '@webinar' => $webinarKey,
          '@email' => $payload['email'],
          '@message' => $message,
        ]);
      }

      $this->logger->error('Failed to register GoTo webinar attendee for @webinar: @message', [
        '@webinar' => $webinarKey,
        '@message' => $message,
      ]);
      throw new \RuntimeException($message, 0, $e);
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to register GoTo webinar attendee for @webinar: @message', [
        '@webinar' => $webinarKey,
        '@message' => $e->getMessage(),
      ]);
      throw new \RuntimeException($e->getMessage(), 0, $e);
    }
  }

}
