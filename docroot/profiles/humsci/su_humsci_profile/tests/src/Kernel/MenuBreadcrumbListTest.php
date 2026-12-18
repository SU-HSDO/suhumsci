<?php

namespace Drupal\Tests\su_humsci_profile\Kernel;

use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\su_humsci_profile\MenuBreadcrumbList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Tests the breadcrumb that is built from the main menu.
 */
#[CoversClass(MenuBreadcrumbList::class)]
#[Group('su_humsci_profile')]
#[RunTestsInSeparateProcesses]
class MenuBreadcrumbListTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'link',
    'menu_link_content',
    'metatag',
    'schema_metatag',
    'system',
    'token',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('menu_link_content');
    $this->installConfig(['system', 'user']);

    $request = Request::create('/user/login');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->attributes->add($this->container->get('router.no_access_checks')->matchRequest($request));
    $this->assertSame('user.login', $request->attributes->get(RouteObjectInterface::ROUTE_NAME));
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Pages outside of the menu sit directly below the home page.
   */
  public function testPageOutsideMenu(): void {
    $this->assertSame(['Home', 'Log in'], $this->getTrail());
  }

  /**
   * Parent links come first, and the current page is named by its title.
   */
  public function testNestedPage(): void {
    $parent = $this->createLink('Parent', 'internal:/user/password');
    $this->createLink('Menu title', 'internal:/user/login', $parent);

    $this->assertSame(['Home', 'Parent', 'Log in'], $this->getTrail());
  }

  /**
   * Links to the home page and to the current page are not repeated.
   */
  public function testNoDuplicates(): void {
    $home = $this->createLink('Welcome', 'internal:/');
    $this->createLink('Menu title', 'internal:/user/login', $home);

    $this->assertSame(['Home', 'Log in'], $this->getTrail());
  }

  /**
   * Links that visitors can't open are left out without losing the others.
   */
  public function testUnusableParents(): void {
    $top = $this->createLink('Top', 'internal:/user/password');
    $restricted = $this->createLink('Restricted', 'internal:/admin', $top);
    $heading = $this->createLink('Heading', 'route:<nolink>', $restricted);
    $external = $this->createLink('External', 'https://example.com', $heading);
    $this->createLink('Menu title', 'internal:/user/login', $external);

    $this->assertSame(['Home', 'Top', 'Log in'], $this->getTrail());
  }

  /**
   * The list has the shape that Schema.org expects.
   */
  public function testOutput(): void {
    $output = $this->createPlugin()->outputValue('Yes');

    $this->assertSame('BreadcrumbList', $output['@type']);
    $this->assertSame([1, 2], array_column($output['itemListElement'], 'position'));
    $this->assertSame('http://localhost/user/login', $output['itemListElement'][1]['item']);
    $this->assertSame([], $this->createPlugin()->outputValue(''));
  }

  /**
   * Create a link in the main menu.
   *
   * @return string
   *   The plugin ID, to use as a parent.
   */
  protected function createLink(string $title, string $uri, string $parent = ''): string {
    $link = MenuLinkContent::create([
      'title' => $title,
      'link' => ['uri' => $uri],
      'menu_name' => 'main',
      'parent' => $parent,
    ]);
    $link->save();
    return $link->getPluginId();
  }

  /**
   * Create the plugin under test.
   */
  protected function createPlugin(): MenuBreadcrumbList {
    return MenuBreadcrumbList::create($this->container, [], 'breadcrumb_list', []);
  }

  /**
   * Get the names of the items in the trail.
   */
  protected function getTrail(): array {
    return array_column($this->createPlugin()->getItems('Yes'), 'name');
  }

}
