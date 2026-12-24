<?php

namespace Drupal\Tests\hs_person\Kernel\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\hs_person\Service\PersonStructuredData;
use Drupal\KernelTests\KernelTestBase;
use Drupal\layout_builder\Entity\LayoutEntityDisplayInterface;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the structured data of people.
 */
#[CoversClass(PersonStructuredData::class)]
#[Group('hs_person')]
#[RunTestsInSeparateProcesses]
class PersonStructuredDataTest extends KernelTestBase {

  /**
   * Block groups have no configuration schema.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'address',
    'config_pages',
    'externalauth',
    'field',
    'hs_field_helpers',
    'hs_person',
    'layout_builder',
    'layout_discovery',
    'link',
    'node',
    'options',
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['system', 'user']);
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('access content')->save();

    foreach (['hs_person', 'hs_research'] as $type) {
      NodeType::create(['type' => $type, 'name' => $type])->save();
    }
    $this->createField('field_hs_person_title', 'string');
    $this->createField('field_hs_person_interests', 'string');
    $this->createField('field_hs_person_mail', 'address');
    $this->createField('field_hs_person_external_profile', 'link');
    $this->createField('field_hs_person_links', 'link');
    $this->createField('field_hs_person_research', 'entity_reference', ['target_type' => 'node']);
    $this->createField('field_hs_person_alt_email', 'string');
    $this->createField('field_hs_person_sunet_id', 'string');

    EntityViewDisplay::create([
      'targetEntityType' => 'node',
      'bundle' => 'hs_person',
      'mode' => 'default',
      'status' => TRUE,
    ])->setComponent('field_hs_person_mail')->save();
  }

  /**
   * Empty fields have no property, and private details are never used.
   */
  public function testEmptyPerson(): void {
    $this->assertSame([], $this->getProperties([
      'field_hs_person_alt_email' => 'assistant@example.com',
      'field_hs_person_sunet_id' => 'ada',
    ]));
  }

  /**
   * Several job titles are a list, and commas don't split them.
   */
  public function testJobTitle(): void {
    $title = 'Professor of English, and "by courtesy" of History';
    $this->assertSame(['jobTitle' => $title], $this->getProperties(['field_hs_person_title' => $title]));
    $this->assertSame(
      ['jobTitle' => [$title, 'Chair']],
      $this->getProperties(['field_hs_person_title' => [$title, ' ', 'Chair']])
    );
  }

  /**
   * An address where only the country is set is empty.
   */
  public function testAddress(): void {
    $this->assertSame([], $this->getProperties(['field_hs_person_mail' => ['country_code' => 'US']]));

    $properties = $this->getProperties([
      'field_hs_person_mail' => [
        'country_code' => 'US',
        'administrative_area' => 'CA',
        'locality' => 'Stanford',
        'postal_code' => '94305',
        'address_line1' => '450 Jane Stanford Way',
        'address_line2' => 'Building 460',
      ],
    ]);
    $this->assertSame([
      '@type' => 'PostalAddress',
      'streetAddress' => '450 Jane Stanford Way, Building 460',
      'addressLocality' => 'Stanford',
      'addressRegion' => 'CA',
      'postalCode' => '94305',
      'addressCountry' => 'US',
    ], $properties['address']);
  }

  /**
   * The address is only used if the layout of the page has it.
   */
  public function testAddressInLayout(): void {
    $values = ['field_hs_person_mail' => ['country_code' => 'US', 'locality' => 'Stanford']];
    $block = ['id' => 'field_block:node:hs_person:field_hs_person_mail'];
    $display = EntityViewDisplay::load('node.hs_person.default');
    $this->assertInstanceOf(LayoutEntityDisplayInterface::class, $display);
    // Displayed fields would be moved to the layout.
    $display->removeComponent('field_hs_person_mail');
    $display->enableLayoutBuilder()->save();

    $layouts = [
      'without the address' => [['id' => 'field_block:node:hs_person:field_hs_person_title'], FALSE],
      'with the address' => [$block, TRUE],
      'with the address in a group' => [['id' => 'group_block:node', 'children' => ['uuid' => $block]], TRUE],
    ];
    foreach ($layouts as $name => [$configuration, $expected]) {
      $display->removeAllSections()
        ->appendSection(new Section('layout_onecol', [], [new SectionComponent('uuid', 'content', $configuration)]))
        ->save();
      $this->assertSame($expected, isset($this->getProperties($values)['address']), $name);
    }
  }

  /**
   * Interests and research areas are one list, without hidden or repeated ones.
   */
  public function testKnowsAbout(): void {
    $research = $this->createNode('hs_research', ['title' => 'Race, Gender & Power']);
    $repeated = $this->createNode('hs_research', ['title' => 'Poetry']);
    $unpublished = $this->createNode('hs_research', ['title' => 'Unpublished', 'status' => 0]);
    $cache = new CacheableMetadata();
    $properties = $this->getProperties([
      'field_hs_person_interests' => ['Poetry', 'Drama, 1500-1700'],
      'field_hs_person_research' => [$research, $repeated, $unpublished],
    ], $cache);

    $this->assertSame(['Poetry', 'Drama, 1500-1700', 'Race, Gender & Power'], $properties['knowsAbout']);
    // Publishing or renaming a research area has to update the person page.
    $this->assertContains("node:{$research->id()}", $cache->getCacheTags());
    $this->assertContains("node:{$unpublished->id()}", $cache->getCacheTags());
  }

  /**
   * Only links to web pages identify the person.
   */
  public function testSameAs(): void {
    $properties = $this->getProperties([
      'field_hs_person_external_profile' => ['uri' => 'https://profiles.stanford.edu/ada'],
      'field_hs_person_links' => [
        ['uri' => 'https://example.com/ada?a=1,2'],
        ['uri' => 'https://profiles.stanford.edu/ada'],
        ['uri' => 'mailto:ada@example.com'],
        ['uri' => 'route:<nolink>'],
        ['uri' => 'example.com/ada'],
      ],
    ]);
    $this->assertSame(['https://profiles.stanford.edu/ada', 'https://example.com/ada?a=1,2'], $properties['sameAs']);
  }

  /**
   * The default image of the site is not a photo of the person.
   */
  public function testDefaultImage(): void {
    $default = $this->createNode('hs_research', []);
    $photo = $this->createNode('hs_research', []);
    // The type of the referenced entity makes no difference.
    $this->createField('field_hs_person_square_img', 'entity_reference', ['target_type' => 'node']);
    $service = $this->container->get('hs_person.person_structured_data');
    $this->assertFalse($service->hasDefaultImage($this->createNode('hs_person', [])));

    FieldConfig::loadByName('node', 'hs_person', 'field_hs_person_square_img')
      ->set('default_value', [['target_uuid' => $default->uuid()]])
      ->save();
    $this->assertTrue($service->hasDefaultImage($this->createNode('hs_person', [])));
    $this->assertFalse($service->hasDefaultImage($this->createNode('hs_person', ['field_hs_person_square_img' => $photo])));
  }

  /**
   * Get the properties of a new person.
   */
  protected function getProperties(array $values, ?CacheableMetadata $cache = NULL): array {
    $person = $this->createNode('hs_person', $values);
    return $this->container->get('hs_person.person_structured_data')->getProperties($person, $cache ?? new CacheableMetadata());
  }

  /**
   * Create a published node.
   */
  protected function createNode(string $type, array $values): NodeInterface {
    $node = Node::create($values + ['type' => $type, 'title' => 'Test', 'status' => 1]);
    $node->save();
    return $node;
  }

  /**
   * Create a person field with any number of values.
   */
  protected function createField(string $name, string $type, array $settings = []): void {
    FieldStorageConfig::create([
      'entity_type' => 'node',
      'field_name' => $name,
      'type' => $type,
      'settings' => $settings,
      'cardinality' => -1,
    ])->save();
    FieldConfig::create(['entity_type' => 'node', 'bundle' => 'hs_person', 'field_name' => $name])->save();
  }

}
