<?php

namespace Drupal\Tests\hs_news\Kernel\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\hs_news\Service\NewsStructuredData;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\TermInterface;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the structured data of news items.
 */
#[CoversClass(NewsStructuredData::class)]
#[Group('hs_news')]
#[RunTestsInSeparateProcesses]
class NewsStructuredDataTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'hs_news',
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
    $this->installEntitySchema('taxonomy_term');
    $this->installConfig(['system', 'user']);
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('access content')->save();

    NodeType::create(['type' => 'hs_news', 'name' => 'News'])->save();
    Vocabulary::create(['vid' => 'hs_news_categories', 'name' => 'Categories'])->save();
    $this->createField('field_news_byline', 'string');
    $this->createField('field_hs_news_categories', 'entity_reference', ['target_type' => 'taxonomy_term']);
  }

  /**
   * Empty fields have no property, so the defaults apply.
   */
  public function testEmptyNews(): void {
    $this->assertSame([], $this->getProperties(['field_news_byline' => ' ']));
  }

  /**
   * The byline is the name of the author, without parsing it.
   */
  public function testAuthor(): void {
    $byline = 'By Jane "JD" Doe, Stanford Report';
    $this->assertSame(
      ['author' => ['@type' => 'Person', 'name' => $byline]],
      $this->getProperties(['field_news_byline' => $byline])
    );
  }

  /**
   * Categories are a list of names, without the ones visitors can't see.
   */
  public function testArticleSection(): void {
    $category = $this->createCategory('Arts, Culture & Society');
    $second = $this->createCategory('Research');
    $unpublished = $this->createCategory('Unpublished', 0);
    $this->assertSame(
      ['articleSection' => 'Arts, Culture & Society'],
      $this->getProperties(['field_hs_news_categories' => [$category]])
    );

    $cache = new CacheableMetadata();
    $properties = $this->getProperties(['field_hs_news_categories' => [$category, $second, $unpublished]], $cache);
    $this->assertSame(['articleSection' => ['Arts, Culture & Society', 'Research']], $properties);
    // Publishing or renaming a category has to update the news page.
    $this->assertContains("taxonomy_term:{$category->id()}", $cache->getCacheTags());
    $this->assertContains("taxonomy_term:{$unpublished->id()}", $cache->getCacheTags());
  }

  /**
   * Get the properties of a new news item.
   */
  protected function getProperties(array $values, ?CacheableMetadata $cache = NULL): array {
    $news = Node::create($values + ['type' => 'hs_news', 'title' => 'Test', 'status' => 1]);
    $news->save();
    return $this->container->get('hs_news.news_structured_data')->getProperties($news, $cache ?? new CacheableMetadata());
  }

  /**
   * Create a category.
   */
  protected function createCategory(string $name, int $status = 1): TermInterface {
    $term = Term::create(['vid' => 'hs_news_categories', 'name' => $name, 'status' => $status]);
    $term->save();
    return $term;
  }

  /**
   * Create a news field with any number of values.
   */
  protected function createField(string $name, string $type, array $settings = []): void {
    FieldStorageConfig::create([
      'entity_type' => 'node',
      'field_name' => $name,
      'type' => $type,
      'settings' => $settings,
      'cardinality' => -1,
    ])->save();
    FieldConfig::create(['entity_type' => 'node', 'bundle' => 'hs_news', 'field_name' => $name])->save();
  }

}
