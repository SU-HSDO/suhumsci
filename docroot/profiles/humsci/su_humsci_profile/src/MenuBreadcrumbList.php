<?php

namespace Drupal\su_humsci_profile;

use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Controller\TitleResolverInterface;
use Drupal\Core\Menu\MenuActiveTrailInterface;
use Drupal\Core\Menu\MenuLinkManagerInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\schema_metatag\Plugin\schema_metatag\PropertyType\BreadcrumbList;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Builds the structured data breadcrumb from the main menu.
 *
 * The platform shows no breadcrumb on the front end, and core's path based
 * trail only contains "Home" on most pages. The main menu is the only place
 * that describes how the pages of a site relate to each other.
 *
 * @see su_humsci_profile_schema_metatag_property_type_plugins_alter()
 */
class MenuBreadcrumbList extends BreadcrumbList {

  use StringTranslationTrait;

  /**
   * The menu that holds the site structure.
   */
  protected const MENU_NAME = 'main';

  /**
   * The active menu trail service.
   */
  protected MenuActiveTrailInterface $menuActiveTrail;

  /**
   * The menu link plugin manager.
   */
  protected MenuLinkManagerInterface $menuLinkManager;

  /**
   * The title resolver service.
   */
  protected TitleResolverInterface $titleResolver;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->menuActiveTrail = $container->get('menu.active_trail');
    $instance->menuLinkManager = $container->get('plugin.manager.menu.link');
    $instance->titleResolver = $container->get('title_resolver');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getItems($input_value) {
    if (empty($input_value)) {
      return [];
    }

    $home_url = $this->getUrlString(Url::fromRoute('<front>'));
    $current_url = $this->getUrlString(Url::fromRouteMatch($this->routeMatch));

    // Keyed by URL so that a menu link to the home page does not repeat it.
    $trail = [$home_url => (string) $this->t('Home')];
    $trail += $this->getMenuTrail($current_url);
    $current_title = $this->getCurrentTitle();
    if ($current_title !== '') {
      $trail[$current_url] = $current_title;
    }

    $items = [];
    foreach ($trail as $url => $title) {
      $items[count($items) + 1] = [
        '@id' => $url,
        'name' => $title,
        'item' => $url,
      ];
    }
    return $items;
  }

  /**
   * Get the menu links above the current page, starting at the top level.
   *
   * @param string $current_url
   *   The absolute URL of the current page.
   *
   * @return string[]
   *   Link titles keyed by their absolute URL.
   */
  protected function getMenuTrail(string $current_url): array {
    // Pages are cached and shared, and the data is meant for crawlers, so only
    // links that everyone can follow belong in the trail.
    $anonymous = new AnonymousUserSession();

    $trail = [];
    $link_ids = array_filter($this->menuActiveTrail->getActiveTrailIds(static::MENU_NAME));
    foreach (array_reverse($link_ids) as $link_id) {
      try {
        $link = $this->menuLinkManager->createInstance($link_id);
      }
      catch (PluginException) {
        continue;
      }

      // Menu position adds placeholder links that stand in for the current
      // page, which is already the last item.
      if (!$link->isEnabled() || $link->getProvider() === 'menu_position') {
        continue;
      }

      // Items need a page to point to, which excludes headings in the menu.
      $url = $link->getUrlObject();
      if (!$url->isRouted() || in_array($url->getRouteName(), ['<nolink>', '<none>', '<button>'], TRUE)) {
        continue;
      }

      // The current page is already the last item. Its menu link can carry a
      // query or a fragment, so compare the page that the link leads to.
      $page_url = Url::fromRoute($url->getRouteName(), $url->getRouteParameters());
      if ($this->getUrlString($page_url) === $current_url) {
        continue;
      }

      if ($url->access($anonymous)) {
        $trail[$this->getUrlString($url)] = (string) $link->getTitle();
      }
    }
    return $trail;
  }

  /**
   * Get the title of the current page as plain text.
   *
   * @return string
   *   The title, or an empty string if the page has none.
   */
  protected function getCurrentTitle(): string {
    $request = $this->requestStack->getCurrentRequest();
    $route = $this->routeMatch->getRouteObject();
    if (!$request || !$route) {
      return '';
    }

    $title = $this->titleResolver->getTitle($request, $route);
    if (is_array($title)) {
      $title = $this->renderer->renderInIsolation($title);
    }
    return trim(PlainTextOutput::renderFromHtml((string) $title));
  }

  /**
   * Get an absolute URL without leaking its cacheability into the page render.
   *
   * @param \Drupal\Core\Url $url
   *   The URL.
   *
   * @return string
   *   The absolute URL.
   */
  protected function getUrlString(Url $url): string {
    return $url->setAbsolute()->toString(TRUE)->getGeneratedUrl();
  }

}
