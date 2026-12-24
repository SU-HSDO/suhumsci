<?php

namespace Drupal\hs_publications\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;

/**
 * Builds the Schema.org properties of a publication that tokens can't express.
 *
 * The Schema.org type depends on the name of the publication type. The other
 * properties can have several values, or commas that Schema.org Metatag would
 * split.
 */
class PublicationStructuredData {

  /**
   * Patterns of publication type names, keyed by Schema.org type.
   *
   * The text that a pattern matches is not checked again, so the order matters:
   * a "Book Chapter" is not a book, and a "Working Paper" is not an article.
   */
  const TYPES = [
    'Chapter' => '/\bbooks?\s+chapters?\b|\bchapters?\b(\s+in\b.*\bbooks?\b)?/i',
    'Report' => '/\bworking\s+papers?\b|\breports?\b/i',
    'Book' => '/\be?-?books?\b/i',
    'ScholarlyArticle' => '/\b(journals?|articles?|papers?|proceedings?)\b/i',
    'Thesis' => '/\b(thesis|theses|dissertations?)\b/i',
    'Article' => '/\bnewsletters?\b/i',
  ];

  /**
   * Get the properties of a publication.
   *
   * @param \Drupal\node\NodeInterface $publication
   *   The publication.
   * @param \Drupal\Core\Cache\CacheableMetadata $cache
   *   Collects the cacheability of everything the properties are built from.
   *
   * @return array
   *   Property values keyed by their Schema.org name, without empty ones.
   */
  public function getProperties(NodeInterface $publication, CacheableMetadata $cache): array {
    $publisher = $this->getText($publication, 'field_hs_publication_publisher');
    return array_filter([
      '@type' => $this->getType($publication, $cache),
      'author' => $this->unwrap($this->getAuthors($publication, $cache)),
      'publisher' => $publisher === '' ? [] : ['@type' => 'Organization', 'name' => $publisher],
      // The field is a full date, but only the year is meaningful.
      'datePublished' => substr($this->getText($publication, 'field_hs_publication_year'), 0, 4),
      'sameAs' => $this->unwrap($this->getLinks($publication)),
    ]);
  }

  /**
   * Get the Schema.org type from the name of the publication type.
   */
  protected function getType(NodeInterface $publication, CacheableMetadata $cache): string {
    $field = $publication->hasField('field_hs_publication_type') ? $publication->get('field_hs_publication_type') : NULL;
    $term = $field instanceof EntityReferenceFieldItemListInterface ? current($field->referencedEntities()) : NULL;
    if (!$term) {
      return 'CreativeWork';
    }
    $cache->addCacheableDependency($term);

    $name = (string) $term->label();
    $types = [];
    foreach (self::TYPES as $type => $pattern) {
      $name = preg_replace($pattern, ' ', $name, -1, $count);
      if ($count) {
        $types[] = $type;
      }
    }
    return count($types) === 1 ? $types[0] : 'CreativeWork';
  }

  /**
   * Get the authors.
   */
  protected function getAuthors(NodeInterface $publication, CacheableMetadata $cache): array {
    $authors = [];
    foreach ($this->getPublicEntities($publication, 'field_hs_publication_author', $cache) as $author) {
      // The page shows the person instead of the author label when there is
      // one. The publication and the author have a field with the same name.
      $people = $this->getPublicEntities($author, 'field_hs_publication_author', $cache);
      foreach ($people as $person) {
        $url = $person->toUrl()->setAbsolute()->toString(TRUE);
        $cache->addCacheableDependency($url);
        $authors[] = [
          '@type' => 'Person',
          'name' => $person->label(),
          'url' => $url->getGeneratedUrl(),
        ];
      }
      if (!$people && trim((string) $author->label()) !== '') {
        $authors[] = ['@type' => 'Person', 'name' => trim($author->label())];
      }
    }
    return $authors;
  }

  /**
   * Get the referenced entities that everyone can see.
   *
   * @return \Drupal\Core\Entity\FieldableEntityInterface[]
   *   The entities.
   */
  protected function getPublicEntities(FieldableEntityInterface $entity, string $field_name, CacheableMetadata $cache): array {
    $field = $entity->hasField($field_name) ? $entity->get($field_name) : NULL;
    if (!$field instanceof EntityReferenceFieldItemListInterface) {
      return [];
    }
    // Pages are cached and shared, so what the current user can see must not
    // change the output.
    $anonymous = new AnonymousUserSession();
    $entities = [];
    foreach ($field->referencedEntities() as $referenced) {
      $access = $referenced->access('view', $anonymous, TRUE);
      $cache->addCacheableDependency($referenced)->addCacheableDependency($access);
      if ($referenced instanceof FieldableEntityInterface && $access->isAllowed()) {
        $entities[] = $referenced;
      }
    }
    return $entities;
  }

  /**
   * Get the absolute URLs of the publication links.
   */
  protected function getLinks(NodeInterface $publication): array {
    $links = $publication->hasField('field_hs_publication_link') ? $publication->get('field_hs_publication_link')->getValue() : [];
    $urls = [];
    foreach (array_column($links, 'uri') as $uri) {
      try {
        $url = Url::fromUri((string) $uri)->setAbsolute()->toString(TRUE)->getGeneratedUrl();
      }
      catch (\InvalidArgumentException) {
        // Importers save links without validating them.
        continue;
      }
      // Links without a destination don't identify the publication.
      if (preg_match('/^https?:/i', $url)) {
        $urls[] = $url;
      }
    }
    return array_values(array_unique($urls));
  }

  /**
   * Get the value of a text field.
   */
  protected function getText(NodeInterface $publication, string $field_name): string {
    return $publication->hasField($field_name) ? trim((string) $publication->get($field_name)->value) : '';
  }

  /**
   * Return a single item on its own instead of in a list.
   */
  protected function unwrap(array $items): array|string {
    return count($items) === 1 ? $items[0] : $items;
  }

}
