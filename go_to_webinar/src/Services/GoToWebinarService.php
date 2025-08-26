<?php

namespace Drupal\go_to_webinar\Service;

use GuzzleHttp\ClientInterface;
use Psr\Log\LoggerInterface;

class GoToWebinarService {

  protected ClientInterface $httpClient;
  protected LoggerInterface $logger;

  public function __construct(ClientInterface $http_client, LoggerInterface $logger) {
    $this->httpClient = $http_client;
    $this->logger = $logger;
  }

  /**
   * Example method to fetch webinars.
   */
  public function fetchUpcomingWebinars(string $accessToken): array {
    try {
      $response = $this->httpClient->request('GET', 'https://api.getgo.com/G2W/rest/organizers/me/webinars', [
        'headers' => [
          'Authorization' => 'Bearer ' . $accessToken,
          'Accept' => 'application/json',
        ],
      ]);

      $data = json_decode($response->getBody()->getContents(), true);
      return $data ?? [];
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to fetch webinars: @message', ['@message' => $e->getMessage()]);
      return [];
    }
  }

}