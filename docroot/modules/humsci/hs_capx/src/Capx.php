<?php

namespace Drupal\hs_capx;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Site\Settings;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

/**
 * Service to test CAPx connection and import organization data.
 */
class Capx {

  /**
   * API url used for organization data.
   *
   * Can be overridden with $settings['CAP_API_URL'].
   */
  const API_URL = 'https://api.med.stanford.edu';

  /**
   * Authentication url.
   *
   * Can be overridden with $settings['CAP_AUTH_URL'].
   */
  const AUTH_URL = 'https://authz.med.stanford.edu/oauth2/token';

  /**
   * The actual CAP API.
   *
   * Can be overridden with $settings['CAP_PROFILES_URL'].
   */
  const CAP_URL = 'https://api.med.stanford.edu/profiles/v1';

  /**
   * CAPx API username.
   *
   * @var string
   */
  protected $username;

  /**
   * CAPx API password.
   *
   * @var string
   */
  protected $password;

  /**
   * Guzzle client service.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  protected $client;

  /**
   * Cache service.
   *
   * @var \Drupal\Core\Cache\CacheBackendInterface
   */
  protected $cache;

  /**
   * Database connection service.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * Database logging service.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected $logger;

  /**
   * Profile counts already fetched in this request, keyed by CAP url.
   *
   * @var int[]
   */
  protected $profileCounts = [];

  /**
   * Capx constructor.
   *
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   Cache service.
   * @param \Drupal\Core\Database\Connection $database
   *   Database connection service.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   Database logging service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   Config factory service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   Entity type manager service.
   */
  public function __construct(CacheBackendInterface $cache, Connection $database, LoggerChannelFactoryInterface $logger_factory, ConfigFactoryInterface $config_factory, EntityTypeManagerInterface $entity_type_manager) {
    $this->cache = $cache;
    $this->database = $database;
    $this->logger = $logger_factory->get('capx');
    $capx_settings = $config_factory->get('hs_capx.settings');
    if ($username = $capx_settings->get('username')) {
      $this->setUsername($username);
      try {
        /** @var \Drupal\key\Entity\Key $key */
        $key = $entity_type_manager->getStorage('key')
          ->load($capx_settings->get('password'));
        $password = $key->getKeyValue();
        $this->setPassword($password);
      }
      catch (\Throwable $e) {
        $this->logger->error('Unable to load key entity: @id', ['@id' => $capx_settings->get('password')]);
      }
    }
  }

  /**
   * Set the CAPx Username.
   *
   * @param string $username
   *   Username.
   */
  public function setUsername($username) {
    $this->username = $username;
  }

  /**
   * Set the CAPx Password.
   *
   * @param string $password
   *   Password.
   */
  public function setPassword($password) {
    $this->password = $password;
  }

  /**
   * Call the API and return the response.
   *
   * @param string $url
   *   API Url.
   * @param array $options
   *   Guzzle request options.
   * @param string $method
   *   HTTP method.
   *
   * @return bool|string
   *   Response string or false if failed.
   *
   * @throws \GuzzleHttp\Exception\GuzzleException
   */
  protected static function getApiResponse($url, array $options = [], string $method = 'GET') {
    /** @var \GuzzleHttp\ClientInterface $guzzle */
    $guzzle = \Drupal::service('http_client');
    try {
      $response = $guzzle->request($method, $url, $options);
    }
    catch (GuzzleException $e) {
      // The CAP gateway reports rate limits and its own failures in headers,
      // which tell those apart from bad credentials or a CAP API error.
      // Connection failures have no response but are logged too. The
      // exception is rethrown so callers stop instead of importing with
      // missing urls.
      $response = $e instanceof RequestException ? $e->getResponse() : NULL;
      \Drupal::logger('capx')->error('CAP API request failed with status @status (X-Gateway-Limit: @limit, X-Gateway-Error: @error): @message', [
        '@status' => $response ? $response->getStatusCode() : 'none',
        '@limit' => $response ? ($response->getHeaderLine('X-Gateway-Limit') ?: 'none') : 'none',
        '@error' => $response ? ($response->getHeaderLine('X-Gateway-Error') ?: 'none') : 'none',
        '@message' => strtok($e->getMessage(), "\n"),
      ]);
      throw $e;
    }
    return $response->getStatusCode() == 200 ? (string) $response->getBody() : FALSE;
  }

  /**
   * Get the Guzzle options to request an access token.
   *
   * The CAP gateway only accepts the grant type in the POST body.
   *
   * @return array
   *   Guzzle request options.
   */
  protected function getTokenRequestOptions(): array {
    return [
      'form_params' => ['grant_type' => 'client_credentials'],
      'auth' => [$this->username, $this->password],
    ];
  }

  /**
   * Get the Guzzle options to authenticate a CAP API request.
   *
   * The CAP gateway only accepts the access token as a bearer token header.
   *
   * @return array
   *   Guzzle request options.
   */
  protected function getAuthenticatedRequestOptions(): array {
    return ['headers' => ['Authorization' => 'Bearer ' . $this->getAccessToken()]];
  }

  /**
   * Get the url for CAPx for the given organizations.
   *
   * @param string $organizations
   *   Comma separated organization codes.
   * @param bool $children
   *   Include all children of the organizations.
   *
   * @return string
   *   CAPx URLs.
   */
  public static function getOrganizationUrl($organizations, $children = FALSE) {
    $organizations = preg_replace('/[^A-Z,]/', '', strtoupper($organizations));
    $url = self::getProfilesUrl() . "?orgCodes=$organizations";
    if ($children) {
      $url .= '&includeChildren=true';
    }
    return $url . '&filter=publications.featured:equals:true';
  }

  /**
   * Get the url for CAPx for given workgroups.
   *
   * @param string $workgroups
   *   Commas separated list of workgroups.
   *
   * @return string
   *   CAPx URLs.
   */
  public static function getWorkgroupUrl($workgroups) {
    $workgroups = preg_replace('/[^A-Z,:\-_]/', '', strtoupper($workgroups));
    return self::getProfilesUrl() . "?privGroups=$workgroups&filter=publications.featured:equals:true";
  }

  /**
   * Get the total number of profiles for the given cap url.
   *
   * @param string $url
   *   Cap API Url.
   *
   * @return int
   *   Total number of profiles.
   */
  public function getTotalProfileCount($url): int {
    // The capx_tagging process plugin rebuilds every importer's urls for each
    // row, so without this an import makes hundreds of identical requests,
    // which the CAP gateway rate limits or leaves to time out.
    if (isset($this->profileCounts[$url])) {
      return $this->profileCounts[$url];
    }
    $response = self::getApiResponse("$url&ps=1", $this->getAuthenticatedRequestOptions());
    if ($response) {
      $response = json_decode($response, TRUE);
      return $this->profileCounts[$url] = (int) ($response['totalCount'] ?? 0);
    }
    return 0;
  }

  /**
   * Test the connection with the username and passwords is valid.
   *
   * @return bool
   *   The connection was successful.
   */
  public function testConnection() {
    try {
      return self::getApiResponse(self::getAuthUrl(), $this->getTokenRequestOptions(), 'POST');
    }
    catch (GuzzleException $e) {
      return FALSE;
    }
  }

  /**
   * Sync the organization database with the api data from CAP.
   */
  public function syncOrganizations() {
    $this->insertOrgData($this->getOrgData());
  }

  /**
   * Insert the given organization data into the database.
   *
   * @param array $org_data
   *   Keyed array of organization data.
   * @param array $parent
   *   The organization parent if one exists.
   *
   * @throws \Exception
   */
  protected function insertOrgData(array $org_data, array $parent = []) {
    if (!empty($org_data['children'])) {
      foreach ($org_data['children'] as $child) {
        $this->insertOrgData($child, $org_data);
      }
    }

    $insert_data = [
      'name' => $org_data['name'],
      'alias' => $org_data['alias'],
      'orgcodes' => serialize($org_data['orgCodes']),
      'parent' => $parent ? $parent['alias'] : '',
    ];

    $this->database->merge('hs_capx_organizations')
      ->fields($insert_data)
      ->key('alias', $insert_data['alias'])
      ->execute();
  }

  /**
   * Get the organization data array from the API.
   *
   * @return array
   *   Keyed array of all organization data.
   */
  protected function getOrgData() {
    if ($cache = $this->cache->get('capx:org_data')) {
      return $cache->data;
    }

    // AA00 is the root level of all Stanford.
    $result = self::getApiResponse(self::getApiUrl() . '/cap/v1/orgs/AA00', $this->getAuthenticatedRequestOptions());

    if ($result) {
      $result = json_decode($result, TRUE);
      $this->cache->set('capx:org_data', $result, time() + 60 * 60 * 24 * 7, [
        'capx',
        'capx:ord-data',
      ]);
      return $result;
    }
    return [];
  }

  /**
   * Get the API token for CAP.
   *
   * @return string
   *   API Token.
   */
  protected function getAccessToken(): string {
    // Key the token to the auth url so a token from a previous auth server is
    // not reused after the url changes.
    $cid = 'capx:access_token:' . self::getAuthUrl();
    if ($cache = $this->cache->get($cid)) {
      return $cache->data['access_token'];
    }

    if ($result = self::getApiResponse(self::getAuthUrl(), $this->getTokenRequestOptions(), 'POST')) {
      $result = json_decode($result, TRUE);
      $this->cache->set($cid, $result, time() + $result['expires_in'] - 60, [
        'capx',
        'capx:token',
      ]);
      return $result['access_token'];
    }
    return '';
  }

  /**
   * Get the API url used for organization data.
   *
   * @return string
   *   API url.
   */
  public static function getApiUrl(): string {
    return Settings::get('CAP_API_URL', self::API_URL);
  }

  /**
   * Get the OAuth token url.
   *
   * @return string
   *   Authentication url.
   */
  public static function getAuthUrl(): string {
    return Settings::get('CAP_AUTH_URL', self::AUTH_URL);
  }

  /**
   * Get the CAP profiles API url.
   *
   * @return string
   *   Profiles API url.
   */
  public static function getProfilesUrl(): string {
    return Settings::get('CAP_PROFILES_URL', self::CAP_URL);
  }

}
