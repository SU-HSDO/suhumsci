<?php

namespace Drupal\Tests\su_humsci_profile\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests which structured data is kept.
 */
#[Group('su_humsci_profile')]
#[RunTestsInSeparateProcesses]
class StructuredDataVisibilityTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    // The profile is not installed in kernel tests, so load its hooks.
    require_once dirname(__DIR__, 3) . '/su_humsci_profile.profile';
  }

  /**
   * Public pages keep their structured data.
   */
  public function testPublicPage(): void {
    $this->assertSame(['title', 'schema_organization_type'], $this->getTagNames('/user/login'));
  }

  /**
   * A page of the site that is used as the error page has none.
   *
   * Core then renders the route of that page, and only the query tells it apart
   * from a regular visit.
   */
  #[DataProvider('statusCodeProvider')]
  public function testCustomErrorPage(int $status_code): void {
    $this->assertSame(['title'], $this->getTagNames("/user/login?_exception_statuscode=$status_code"));
  }

  /**
   * Provides the status codes of the error pages that sites can set.
   */
  public static function statusCodeProvider(): array {
    return [
      'access denied' => [403],
      'not found' => [404],
    ];
  }

  /**
   * Blank values are left out, and other meta tags are not changed.
   */
  public function testBlankValues(): void {
    $tag = fn (mixed $content, bool $schema = TRUE) => [
      ['#tag' => 'meta', '#attributes' => ['content' => $content] + ($schema ? ['schema_metatag' => TRUE] : [])],
      'tag',
    ];
    $kept = [
      'text' => $tag('Text'),
      'zero' => $tag('0'),
      'list' => $tag(['@type' => 'Organization']),
      'other' => $tag('', FALSE),
    ];
    $attachments['#attached']['html_head'] = $kept + [
      'empty' => $tag(''),
      'spaces' => $tag(" \n\u{00A0}"),
    ];
    su_humsci_profile_metatags_attachments_alter($attachments);
    $this->assertSame($kept, $attachments['#attached']['html_head']);
  }

  /**
   * Get the names of the tags that are left on a page.
   */
  protected function getTagNames(string $uri): array {
    $request = Request::create($uri);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->attributes->add($this->container->get('router.no_access_checks')->matchRequest($request));
    $this->container->get('request_stack')->push($request);

    $metatags = ['title' => 'Title', 'schema_organization_type' => 'Organization'];
    $context = ['entity' => NULL];
    su_humsci_profile_metatags_alter($metatags, $context);
    return array_keys($metatags);
  }

}
