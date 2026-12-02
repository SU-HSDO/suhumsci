<?php

namespace Drupal\Tests\hs_capx\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Connection as DatabaseConnection;
use Drupal\Core\Database\Query\Merge;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Site\Settings;
use Drupal\hs_capx\Capx;
use Drupal\key\KeyInterface;
use Drupal\Tests\UnitTestCase;
use Drush\Log\Logger;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Class CapxTest.
 */
#[CoversClass(Capx::class)]
#[Group('hs_capx')]
class CapxTest extends UnitTestCase {

  /**
   * @var \GuzzleHttp\Client&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $guzzle;

  /**
   * @var \Drupal\Tests\hs_capx\Unit\TestCapx
   */
  protected $capx;

  /**
   * @var \Drupal\Core\Cache\CacheBackendInterface&\PHPUnit\Framework\MockObject\MockObject
   */
  protected $cache;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    new Settings([]);

    /** @var \GuzzleHttp\Client&\PHPUnit\Framework\MockObject\MockObject $guzzle */
    $guzzle = $this->createMock(Client::class);
    $this->guzzle = $guzzle;

    /** @var \Drupal\Core\Cache\CacheBackendInterface&\PHPUnit\Framework\MockObject\MockObject $cache */
    $cache = $this->createMock(CacheBackendInterface::class);
    $this->cache = $cache;
    $database = $this->createMock(DatabaseConnection::class);
    $merge = $this->createMock(Merge::class);
    $merge->method('fields')->willReturn($merge);
    $merge->method('key')->willReturn($merge);
    $database->method('merge')->willReturn($merge);

    $config_object = $this->createMock(ImmutableConfig::class);
    $config_object->method('get')->willReturn($this->randomMachineName());

    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->addLogger($this->createMock(Logger::class));
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));

    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')->willReturn($config_object);

    $key = $this->createMock(KeyInterface::class);
    $key->method('getKeyValue')->willReturn($this->randomMachineName());

    $key_storage = $this->createMock(EntityStorageBase::class);
    $key_storage->method('load')->willReturn($key);

    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturn($key_storage);
    $this->capx = new TestCapx($this->cache, $database, $logger, $config_factory, $entity_type_manager);

    $container = new ContainerBuilder();
    $container->set('http_client', $this->guzzle);
    $container->set('logger.factory', $logger);
    \Drupal::setContainer($container);
  }

  /**
   * Test the static methods.
   */
  public function testStaticMethods() {
    $url = Capx::getWorkgroupUrl('test:group');
    $this->assertEquals('https://api.med.stanford.edu/profiles/v1?privGroups=TEST:GROUP&filter=publications.featured:equals:true', $url);

    $url = Capx::getOrganizationUrl('test', TRUE);
    $this->assertEquals('https://api.med.stanford.edu/profiles/v1?orgCodes=TEST&includeChildren=true&filter=publications.featured:equals:true', $url);
  }

  /**
   * Test the CAP urls can be overridden in settings.php.
   */
  public function testSettingsOverrides() {
    $this->assertEquals(Capx::API_URL, Capx::getApiUrl());
    $this->assertEquals(Capx::AUTH_URL, Capx::getAuthUrl());
    $this->assertEquals(Capx::CAP_URL, Capx::getProfilesUrl());

    new Settings([
      'CAP_API_URL' => 'https://api.example.com',
      'CAP_AUTH_URL' => 'https://auth.example.com/oauth/token',
      'CAP_PROFILES_URL' => 'https://profiles.example.com/v1',
    ]);
    $this->assertEquals('https://api.example.com', Capx::getApiUrl());
    $this->assertEquals('https://auth.example.com/oauth/token', Capx::getAuthUrl());
    $this->assertEquals('https://profiles.example.com/v1?privGroups=TEST:GROUP&filter=publications.featured:equals:true', Capx::getWorkgroupUrl('test:group'));

    $requested = [];
    $this->guzzle->method('request')
      ->willReturnCallback(function ($method, $url) use (&$requested) {
        $requested[] = $url;
        return new Response(200, [], json_encode([
          'access_token' => 'foo',
          'expires_in' => 3600,
        ]));
      });
    $this->capx->getOrgData();
    $this->assertEquals([
      'https://auth.example.com/oauth/token',
      'https://api.example.com/cap/v1/orgs/AA00',
    ], $requested);
  }

  /**
   * Tests failed credentials is handled well.
   */
  public function testFailedConnection() {
    $request = $this->createStub(RequestInterface::class);
    $response = $this->createStub(ResponseInterface::class);
    $this->guzzle->method('request')
      ->withAnyParameters()
      ->willThrowException(new ClientException('Failed!', $request, $response));

    $this->assertFalse($this->capx->testConnection());
  }

  /**
   * Test the requests use the CAP gateway's authentication methods.
   */
  public function testGatewayAuthentication() {
    $requests = [];
    $this->guzzle->method('request')
      ->willReturnCallback(function ($method, $url, $options) use (&$requests) {
        $requests[] = [$method, $url, $options];
        return new Response(200, [], json_encode([
          'access_token' => 'foo',
          'expires_in' => 3600,
          'totalCount' => 20,
        ]));
      });
    $this->capx->setUsername('client');
    $this->capx->setPassword('secret');
    $this->assertEquals(20, $this->capx->getTotalProfileCount(Capx::getWorkgroupUrl('test:group')));

    [$method, $url, $options] = $requests[0];
    $this->assertEquals('POST', $method);
    $this->assertEquals(Capx::AUTH_URL, $url);
    $this->assertEquals(['grant_type' => 'client_credentials'], $options['form_params']);
    $this->assertEquals(['client', 'secret'], $options['auth']);
    $this->assertArrayNotHasKey('query', $options);

    [$method, $url, $options] = $requests[1];
    $this->assertEquals('GET', $method);
    $this->assertStringNotContainsString('access_token', $url);
    $this->assertEquals('Bearer foo', $options['headers']['Authorization']);

    // The count is only requested from the API once per url.
    $this->capx->getTotalProfileCount(Capx::getWorkgroupUrl('test:group'));
    $this->assertCount(2, $requests);
  }

  /**
   * Tests successful credentials is handled well.
   */
  public function testSuccessfulConnection() {
    $this->guzzle->method('request')
      ->withAnyParameters()
      ->willReturn(new Response(200, [], '{}'));

    $this->capx->setUsername($this->getRandomGenerator()->string());
    $this->capx->setPassword($this->getRandomGenerator()->string());
    $this->assertEquals('{}', $this->capx->testConnection());
  }

  /**
   * Test the orgdata is returned.
   */
  public function testOrgData() {
    $this->guzzle->method('request')
      ->withAnyParameters()
      ->willReturnCallback([$this, 'guzzleRequestCallback']);
    $data = $this->capx->getOrgData();

    $this->assertArrayHasKey('name', $data);
    $this->assertArrayHasKey('alias', $data);
    $this->assertArrayHasKey('orgCodes', $data);
    $this->assertArrayHasKey('children', $data);
  }

  public function testCachedOrgData() {
    $this->cache->method('GET')
      ->withAnyParameters()
      ->willReturnCallback([$this, 'cacheGetCallback']);
    $this->testOrgData();

    $this->assertNotEmpty($this->capx->getAccessToken());
  }

  public function testSync() {
    $this->cache->method('GET')
      ->withAnyParameters()
      ->willReturnCallback([$this, 'cacheGetCallback']);

    $this->assertNull($this->capx->syncOrganizations());
  }

  /**
   * Callback function for guzzle mock service.
   *
   * @param string $method
   *   Request method.
   * @param string $url
   *   Request url.
   *
   * @return \GuzzleHttp\Psr7\Response
   *   Guzzle's mock response.
   */
  public function guzzleRequestCallback($method, $url) {
    $body = [];
    switch ($url) {
      case 'https://authz.med.stanford.edu/oauth2/token':
        $body = [
          'access_token' => $this->getRandomGenerator()->string(),
          'expires_in' => rand(1000, 9999),
        ];
        break;
      case 'https://api.med.stanford.edu/cap/v1/orgs/AA00':
        $body = json_decode(file_get_contents(__DIR__ . '/orgs.json'), TRUE);
        break;
    }

    return new Response(200, [], json_encode($body));
  }

  /**
   * Cache get callback to return desired test data.
   *
   * @param string $cid
   *   Cache ID.
   *
   * @return array|mixed|string
   *   Cached data.
   */
  public function cacheGetCallback($cid) {
    $data = '';
    switch ($cid) {
      case 'capx:org_data':
        $data = json_decode(file_get_contents(__DIR__ . '/orgs.json'), TRUE);
        break;
      case 'capx:access_token:' . Capx::AUTH_URL:
        $data = ['access_token' => $this->getRandomGenerator()->string()];
        break;
    }
    return (object) ['data' => $data];
  }

}

/**
 * Class TestCapx to expose methods as public.
 */
class TestCapx extends Capx {

  /**
   * {@inheritdoc}
   */
  public function getOrgData() {
    return parent::getOrgData();
  }

  /**
   * {@inheritdoc}
   */
  public function getAccessToken(): string {
    return parent::getAccessToken();
  }

}
