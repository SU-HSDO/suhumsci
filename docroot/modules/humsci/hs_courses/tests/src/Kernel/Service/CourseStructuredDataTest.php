<?php

namespace Drupal\Tests\hs_courses\Kernel\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\hs_courses\Service\CourseStructuredData;
use Drupal\hs_entities\Entity\HsEntity;
use Drupal\hs_entities\Entity\HsEntityType;
use Drupal\hs_entities\HsEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the structured data of courses.
 */
#[CoversClass(CourseStructuredData::class)]
#[Group('hs_courses')]
#[RunTestsInSeparateProcesses]
class CourseStructuredDataTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'datetime',
    'field',
    'hs_courses',
    'hs_entities',
    'link',
    'node',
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
    $this->installEntitySchema('hs_entity');
    $this->installConfig(['system', 'user']);
    Role::load(RoleInterface::ANONYMOUS_ID)
      ->grantPermission('access content')
      ->grantPermission('view humsci entity')
      ->save();

    foreach (['hs_course', 'hs_person'] as $type) {
      NodeType::create(['type' => $type, 'name' => $type])->save();
    }
    HsEntityType::create(['id' => 'course_collections__instructor', 'label' => 'Instructor'])->save();

    foreach (['subject', 'code', 'section_quarter', 'section_location'] as $name) {
      $this->createField('node', 'hs_course', "field_hs_course_$name", 'string');
    }
    foreach (['academic_year', 'section_st_date', 'section_end_date'] as $name) {
      $this->createField('node', 'hs_course', "field_hs_course_$name", 'datetime', ['datetime_type' => 'date']);
    }
    $this->createField('node', 'hs_course', 'field_hs_course_link', 'link');
    $this->createField('node', 'hs_course', 'field_hs_course_section_instruc', 'entity_reference', ['target_type' => 'hs_entity']);
    $this->createField('hs_entity', 'course_collections__instructor', 'field_instructor_person', 'entity_reference', ['target_type' => 'node']);
  }

  /**
   * Empty fields have no property, and there is no instance without details.
   */
  public function testEmptyCourse(): void {
    $this->assertSame([], $this->getProperties([
      'field_hs_course_code' => ' ',
      'field_hs_course_section_location' => ' ',
    ]));
  }

  /**
   * The section is the only instance of the course.
   */
  public function testCourse(): void {
    $this->assertSame([
      'courseCode' => 'ENGLISH 10A',
      'sameAs' => 'https://explorecourses.stanford.edu/search?q=ENGLISH10A',
      'hasCourseInstance' => [
        '@type' => 'CourseInstance',
        'name' => 'Autumn 2026-2027',
        'startDate' => '2026-09-21',
        'endDate' => '2026-12-04',
        'location' => ['@type' => 'Place', 'name' => 'Building 460, Room 126'],
      ],
    ], $this->getProperties([
      'field_hs_course_subject' => 'ENGLISH',
      'field_hs_course_code' => '10A',
      'field_hs_course_link' => ['uri' => 'https://explorecourses.stanford.edu/search?q=ENGLISH10A'],
      'field_hs_course_section_quarter' => 'Autumn',
      'field_hs_course_academic_year' => '2027-06-01',
      'field_hs_course_section_st_date' => '2026-09-21',
      'field_hs_course_section_end_date' => '2026-12-04',
      'field_hs_course_section_location' => 'Building 460, Room 126',
    ]));
  }

  /**
   * A missing half of a value leaves no extra space.
   */
  public function testPartialValues(): void {
    $this->assertSame([
      'courseCode' => 'ENGLISH',
      'hasCourseInstance' => ['@type' => 'CourseInstance', 'name' => '2026-2027'],
    ], $this->getProperties([
      'field_hs_course_subject' => 'ENGLISH',
      'field_hs_course_academic_year' => '2027-06-01',
    ]));
    $this->assertSame('Winter', $this->getProperties(['field_hs_course_section_quarter' => 'Winter'])['hasCourseInstance']['name']);
  }

  /**
   * Links that don't lead to a web page are left out.
   */
  #[DataProvider('invalidLinkProvider')]
  public function testInvalidLink(string $uri): void {
    $this->assertSame([], $this->getProperties(['field_hs_course_link' => ['uri' => $uri]]));
  }

  /**
   * Provides links that don't lead to a web page.
   */
  public static function invalidLinkProvider(): array {
    return [
      'no scheme' => ['explorecourses.stanford.edu'],
      'no destination' => ['route:<nolink>'],
      'email' => ['mailto:registrar@example.com'],
    ];
  }

  /**
   * Instructors use their person page if visitors can see it.
   */
  public function testInstructors(): void {
    $person = $this->createNode('hs_person', ['title' => 'Ada Lovelace']);
    $unpublished = $this->createNode('hs_person', ['title' => 'Hidden', 'status' => 0]);
    $ada = [
      '@type' => 'Person',
      'name' => 'Ada Lovelace',
      'url' => $person->toUrl()->setAbsolute()->toString(),
    ];

    $cache = new CacheableMetadata();
    $linked = $this->createInstructor('Lovelace, A.', $person);
    $properties = $this->getProperties(['field_hs_course_section_instruc' => [$linked]], $cache);
    $this->assertSame(['@type' => 'CourseInstance', 'instructor' => $ada], $properties['hasCourseInstance']);
    // Renaming or unpublishing the person has to update the course page.
    $this->assertContains("node:{$person->id()}", $cache->getCacheTags());

    $properties = $this->getProperties([
      'field_hs_course_section_instruc' => [
        $linked,
        $this->createInstructor('Turing, A.', $unpublished),
        $this->createInstructor('Hopper, G.'),
      ],
    ]);
    $this->assertSame([
      $ada,
      ['@type' => 'Person', 'name' => 'Turing, A.'],
      ['@type' => 'Person', 'name' => 'Hopper, G.'],
    ], $properties['hasCourseInstance']['instructor']);
  }

  /**
   * Get the properties of a new course.
   */
  protected function getProperties(array $values, ?CacheableMetadata $cache = NULL): array {
    $course = $this->createNode('hs_course', $values);
    return $this->container->get('hs_courses.course_structured_data')->getProperties($course, $cache ?? new CacheableMetadata());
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
   * Create an instructor.
   */
  protected function createInstructor(string $label, ?NodeInterface $person = NULL): HsEntityInterface {
    $instructor = HsEntity::create([
      'bundle' => 'course_collections__instructor',
      'label' => $label,
      'field_instructor_person' => $person,
    ]);
    $instructor->save();
    return $instructor;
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
