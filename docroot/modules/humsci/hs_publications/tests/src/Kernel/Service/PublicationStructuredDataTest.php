<?php

namespace Drupal\Tests\hs_publications\Kernel\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\hs_entities\Entity\HsEntity;
use Drupal\hs_entities\Entity\HsEntityType;
use Drupal\hs_entities\HsEntityInterface;
use Drupal\hs_publications\Service\PublicationStructuredData;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the structured data of publications.
 */
#[CoversClass(PublicationStructuredData::class)]
#[Group('hs_publications')]
#[RunTestsInSeparateProcesses]
class PublicationStructuredDataTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'datetime',
    'field',
    'hs_entities',
    'hs_publications',
    'link',
    'node',
    'system',
    'taxonomy',
    'text',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('hs_entity');
    $this->installEntitySchema('taxonomy_term');
    $this->installConfig(['system', 'user']);
    Role::load(RoleInterface::ANONYMOUS_ID)
      ->grantPermission('access content')
      ->grantPermission('view humsci entity')
      ->save();

    foreach (['hs_publications', 'hs_person'] as $type) {
      NodeType::create(['type' => $type, 'name' => $type])->save();
    }
    HsEntityType::create(['id' => 'publications_collections__public', 'label' => 'Author'])->save();
    Vocabulary::create(['vid' => 'hs_publication_type', 'name' => 'Publication Type'])->save();

    $this->createField('node', 'hs_publications', 'field_hs_publication_type', 'entity_reference', ['target_type' => 'taxonomy_term']);
    $this->createField('node', 'hs_publications', 'field_hs_publication_author', 'entity_reference', ['target_type' => 'hs_entity']);
    $this->createField('node', 'hs_publications', 'field_hs_publication_publisher', 'string');
    $this->createField('node', 'hs_publications', 'field_hs_publication_year', 'datetime', ['datetime_type' => 'date']);
    $this->createField('node', 'hs_publications', 'field_hs_publication_link', 'link');
    $this->createField('hs_entity', 'publications_collections__public', 'field_hs_publication_author', 'entity_reference', ['target_type' => 'node']);
  }

  /**
   * Empty fields have no property, and there is always a type.
   */
  public function testEmptyPublication(): void {
    $this->assertSame(['@type' => 'CreativeWork'], $this->getProperties(['field_hs_publication_publisher' => ' ']));
  }

  /**
   * The type comes from keywords in the name of the publication type.
   */
  public function testType(): void {
    $types = [
      'Chapter' => 'Chapter',
      'Book Chapters' => 'Chapter',
      'Chapter in an Edited Book' => 'Chapter',
      'Book' => 'Book',
      'BOOKS' => 'Book',
      'Journal Article' => 'ScholarlyArticle',
      'journal articles' => 'ScholarlyArticle',
      'Paper' => 'ScholarlyArticle',
      'Conference Proceedings' => 'ScholarlyArticle',
      'Honors Thesis' => 'Thesis',
      'Theses and Dissertations' => 'Thesis',
      'Technical Report' => 'Report',
      'Working Papers' => 'Report',
      'Newsletter' => 'Article',
      'Journal Articles & Book Chapters' => 'CreativeWork',
      'Books and Book Chapters' => 'CreativeWork',
      'Books & Reports' => 'CreativeWork',
      'Bookmarks' => 'CreativeWork',
      'Podcast' => 'CreativeWork',
    ];
    foreach ($types as $name => $expected) {
      $term = Term::create(['vid' => 'hs_publication_type', 'name' => $name]);
      $term->save();
      $cache = new CacheableMetadata();
      $this->assertSame(['@type' => $expected], $this->getProperties(['field_hs_publication_type' => $term], $cache), $name);
      // Renaming the publication type has to update the publication page.
      $this->assertContains("taxonomy_term:{$term->id()}", $cache->getCacheTags());
    }
  }

  /**
   * Only the year of the date is used, and only links to web pages.
   */
  public function testDetails(): void {
    $this->assertSame([
      '@type' => 'CreativeWork',
      'publisher' => ['@type' => 'Organization', 'name' => 'Farrar, Straus and Giroux'],
      'datePublished' => '2019',
      'sameAs' => 'https://doi.org/10.1000/182',
    ], $this->getProperties([
      'field_hs_publication_publisher' => 'Farrar, Straus and Giroux',
      'field_hs_publication_year' => '2019-01-01',
      'field_hs_publication_link' => [
        ['uri' => 'https://doi.org/10.1000/182'],
        ['uri' => 'doi.org/10.1000/182'],
        ['uri' => 'route:<nolink>'],
      ],
    ]));
    $links = ['https://doi.org/10.1000/182', 'https://example.com/publication'];
    $this->assertSame($links, $this->getProperties(['field_hs_publication_link' => $links])['sameAs']);
  }

  /**
   * Authors use their person page if visitors can see it.
   */
  public function testAuthors(): void {
    $person = $this->createNode('hs_person', ['title' => 'Ada Lovelace']);
    $unpublished = $this->createNode('hs_person', ['title' => 'Hidden', 'status' => 0]);
    $ada = [
      '@type' => 'Person',
      'name' => 'Ada Lovelace',
      'url' => $person->toUrl()->setAbsolute()->toString(),
    ];

    $cache = new CacheableMetadata();
    $linked = $this->createAuthor('Lovelace, A.', $person);
    $this->assertSame($ada, $this->getProperties(['field_hs_publication_author' => [$linked]], $cache)['author']);
    // Renaming or unpublishing the person has to update the publication page.
    $this->assertContains("node:{$person->id()}", $cache->getCacheTags());

    $this->assertSame([
      $ada,
      ['@type' => 'Person', 'name' => 'Turing, A.'],
      ['@type' => 'Person', 'name' => 'Hopper, G.'],
    ], $this->getProperties([
      'field_hs_publication_author' => [
        $linked,
        $this->createAuthor('Turing, A.', $unpublished),
        $this->createAuthor('Hopper, G.'),
      ],
    ])['author']);
  }

  /**
   * Get the properties of a new publication.
   */
  protected function getProperties(array $values, ?CacheableMetadata $cache = NULL): array {
    $publication = $this->createNode('hs_publications', $values);
    return $this->container->get('hs_publications.publication_structured_data')->getProperties($publication, $cache ?? new CacheableMetadata());
  }

  /**
   * Create an author.
   */
  protected function createAuthor(string $label, ?NodeInterface $person = NULL): HsEntityInterface {
    $author = HsEntity::create([
      'bundle' => 'publications_collections__public',
      'label' => $label,
      'field_hs_publication_author' => $person,
    ]);
    $author->save();
    return $author;
  }

  /**
   * Create a node, published by default.
   */
  protected function createNode(string $type, array $values): NodeInterface {
    $node = Node::create($values + ['type' => $type, 'title' => 'Test', 'status' => 1]);
    $node->save();
    return $node;
  }

  /**
   * Create a field with any number of values.
   */
  protected function createField(string $entity_type, string $bundle, string $name, string $type, array $settings = []): void {
    FieldStorageConfig::create([
      'entity_type' => $entity_type,
      'field_name' => $name,
      'type' => $type,
      'settings' => $settings,
      'cardinality' => -1,
    ])->save();
    FieldConfig::create(['entity_type' => $entity_type, 'bundle' => $bundle, 'field_name' => $name])->save();
  }

}
