<?php

namespace Drupal\hs_news\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node\NodeInterface;

/**
 * Builds the Schema.org properties of a news item that tokens can't express.
 *
 * Schema.org Metatag splits nested and multiple values at every comma, which
 * breaks bylines and category names.
 */
class NewsStructuredData {

  /**
   * Get the properties of a news item.
   *
   * @param \Drupal\node\NodeInterface $news
   *   The news item.
   * @param \Drupal\Core\Cache\CacheableMetadata $cache
   *   Collects the cacheability of everything the properties are built from.
   *
   * @return array
   *   Property values keyed by their Schema.org name, without empty ones.
   */
  public function getProperties(NodeInterface $news, CacheableMetadata $cache): array {
    $categories = $this->getCategories($news, $cache);
    return array_filter([
      'author' => $this->getAuthor($news),
      'articleSection' => count($categories) === 1 ? $categories[0] : $categories,
    ]);
  }

  /**
   * Get the author from the byline.
   */
  protected function getAuthor(NodeInterface $news): array {
    // The byline is free text, so it is used as it is.
    $byline = $news->hasField('field_news_byline') ? trim((string) $news->get('field_news_byline')->value) : '';
    return $byline === '' ? [] : ['@type' => 'Person', 'name' => $byline];
  }

  /**
   * Get the names of the categories that everyone can see.
   */
  protected function getCategories(NodeInterface $news, CacheableMetadata $cache): array {
    $field = $news->hasField('field_hs_news_categories') ? $news->get('field_hs_news_categories') : NULL;
    if (!$field instanceof EntityReferenceFieldItemListInterface) {
      return [];
    }
    // Pages are cached and shared, so what the current user can see must not
    // change the output.
    $anonymous = new AnonymousUserSession();
    $names = [];
    foreach ($field->referencedEntities() as $category) {
      $access = $category->access('view', $anonymous, TRUE);
      $cache->addCacheableDependency($category)->addCacheableDependency($access);
      if ($access->isAllowed()) {
        $names[] = $category->label();
      }
    }
    return $names;
  }

}
