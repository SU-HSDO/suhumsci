<?php

namespace Drupal\Tests\hs_events\Kernel\Services;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\hs_entities\Entity\HsEntity;
use Drupal\hs_entities\Entity\HsEntityType;
use Drupal\hs_entities\HsEntityInterface;
use Drupal\hs_events\Services\EventStructuredData;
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
 * Tests the structured data of events.
 */
#[CoversClass(EventStructuredData::class)]
#[Group('hs_events')]
#[RunTestsInSeparateProcesses]
class EventStructuredDataTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'datetime',
    'datetime_range',
    'field',
    'hs_entities',
    'hs_events',
    'hs_field_helpers',
    'link',
    'node',
    'options',
    'smart_date',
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
    $this->config('system.date')->set('timezone.default', 'America/Los_Angeles')->save();
    Role::load(RoleInterface::ANONYMOUS_ID)
      ->grantPermission('access content')
      ->grantPermission('view humsci entity')
      ->save();

    foreach (['hs_event', 'hs_event_series', 'hs_person'] as $type) {
      NodeType::create(['type' => $type, 'name' => $type])->save();
    }
    HsEntityType::create(['id' => 'event_collections__speaker', 'label' => 'Speaker'])->save();

    $this->createField('node', 'hs_event', 'field_hs_event_date', 'smartdate');
    $this->createField('node', 'hs_event', 'field_hs_event_experience', 'list_string', [
      'allowed_values' => ['hybrid' => 'Hybrid', 'inperson' => 'In-Person', 'virtual' => 'Virtual'],
    ]);
    $this->createField('node', 'hs_event', 'field_hs_event_location', 'string_long');
    $this->createField('node', 'hs_event', 'field_hs_event_sponsor', 'string_long');
    $this->createField('node', 'hs_event', 'field_hs_event_stream', 'link');
    $this->createField('node', 'hs_event', 'field_hs_event_ticket', 'link');
    $this->createField('node', 'hs_event', 'field_hs_event_series', 'entity_reference', ['target_type' => 'node']);
    $this->createField('node', 'hs_event', 'field_hs_event_speaker', 'entity_reference', ['target_type' => 'hs_entity']);
    $this->createField('hs_entity', 'event_collections__speaker', 'field_speaker_person', 'entity_reference', ['target_type' => 'node']);

    EntityViewDisplay::create([
      'targetEntityType' => 'node',
      'bundle' => 'hs_event',
      'mode' => 'default',
      'status' => TRUE,
    ])->setComponent('field_hs_event_stream')->save();
  }

  /**
   * Empty fields have no property, so the defaults apply.
   */
  public function testEmptyEvent(): void {
    $this->assertSame([], $this->getProperties([]));
  }

  /**
   * Dates have the time zone of the event or else of the site.
   */
  #[DataProvider('dateProvider')]
  public function testDates(string $start, string $end, string $timezone, array $expected): void {
    $date_timezone = new \DateTimeZone($timezone ?: 'America/Los_Angeles');
    $properties = $this->getProperties([
      'field_hs_event_date' => [
        'value' => (new \DateTime($start, $date_timezone))->getTimestamp(),
        'end_value' => (new \DateTime($end, $date_timezone))->getTimestamp(),
        'timezone' => $timezone,
      ],
    ]);
    $this->assertSame($expected, $properties);
  }

  /**
   * Provides dates.
   */
  public static function dateProvider(): array {
    return [
      'standard time' => [
        '2027-01-15 16:00', '2027-01-15 17:30', '',
        ['startDate' => '2027-01-15T16:00:00-08:00', 'endDate' => '2027-01-15T17:30:00-08:00'],
      ],
      'daylight saving time' => [
        '2027-07-15 16:00', '2027-07-15 17:30', '',
        ['startDate' => '2027-07-15T16:00:00-07:00', 'endDate' => '2027-07-15T17:30:00-07:00'],
      ],
      'own time zone' => [
        '2027-01-15 16:00', '2027-01-15 17:30', 'Europe/Paris',
        ['startDate' => '2027-01-15T16:00:00+01:00', 'endDate' => '2027-01-15T17:30:00+01:00'],
      ],
      'all day' => [
        '2027-01-15 00:00', '2027-01-16 23:59', '',
        ['startDate' => '2027-01-15', 'endDate' => '2027-01-16'],
      ],
      'no end' => [
        '2027-01-15 16:00', '2027-01-15 16:00', '',
        ['startDate' => '2027-01-15T16:00:00-08:00'],
      ],
    ];
  }

  /**
   * The experience type decides which locations are used.
   */
  #[DataProvider('locationProvider')]
  public function testLocation(?string $experience, ?string $mode, array $expected): void {
    $properties = $this->getProperties([
      'field_hs_event_experience' => $experience,
      'field_hs_event_location' => "Building 460, Room 126\r\n\r\nStanford, CA",
      'field_hs_event_stream' => ['uri' => 'https://example.com/live?a=1,2'],
    ]);

    $place = [
      '@type' => 'Place',
      'name' => 'Building 460, Room 126',
      'address' => 'Building 460, Room 126, Stanford, CA',
    ];
    $virtual = ['@type' => 'VirtualLocation', 'url' => 'https://example.com/live?a=1,2'];
    $locations = array_map(fn (string $type) => $type === 'place' ? $place : $virtual, $expected);
    $this->assertSame(count($locations) === 1 ? $locations[0] : $locations, $properties['location']);
    $this->assertSame($mode, $properties['eventAttendanceMode'] ?? NULL);
  }

  /**
   * Provides experience types.
   */
  public static function locationProvider(): array {
    return [
      'in person' => ['inperson', 'https://schema.org/OfflineEventAttendanceMode', ['place']],
      'virtual' => ['virtual', 'https://schema.org/OnlineEventAttendanceMode', ['virtual']],
      'hybrid' => ['hybrid', 'https://schema.org/MixedEventAttendanceMode', ['place', 'virtual']],
      'not set' => [NULL, NULL, ['place', 'virtual']],
    ];
  }

  /**
   * A stream link that the page doesn't display can be private.
   */
  public function testHiddenStreamLink(): void {
    EntityViewDisplay::load('node.hs_event.default')
      ->removeComponent('field_hs_event_stream')
      ->save();
    $cache = new CacheableMetadata();
    $this->assertSame([
      'offers' => ['@type' => 'Offer', 'url' => 'https://example.com/tickets'],
    ], $this->getProperties([
      'field_hs_event_stream' => ['uri' => 'https://example.com/live'],
      'field_hs_event_ticket' => ['uri' => 'https://example.com/tickets'],
    ], $cache));
    $this->assertContains('config:core.entity_view_display.node.hs_event.default', $cache->getCacheTags());
  }

  /**
   * Links that importers saved without a scheme don't break the page.
   */
  public function testInvalidLink(): void {
    $this->assertSame([], $this->getProperties([
      'field_hs_event_stream' => ['uri' => 'example.com/live'],
      'field_hs_event_ticket' => ['uri' => ''],
    ]));
  }

  /**
   * The ticket link is an offer, and each line of the sponsor an organization.
   */
  public function testOffersAndOrganizer(): void {
    $properties = $this->getProperties([
      'field_hs_event_ticket' => ['uri' => 'https://example.com/tickets'],
      'field_hs_event_sponsor' => 'History, Science & Technology',
    ]);
    $this->assertSame(['@type' => 'Offer', 'url' => 'https://example.com/tickets'], $properties['offers']);
    $this->assertSame(['@type' => 'Organization', 'name' => 'History, Science & Technology'], $properties['organizer']);

    $properties = $this->getProperties(['field_hs_event_sponsor' => "English\r\nHistory"]);
    $this->assertSame(['English', 'History'], array_column($properties['organizer'], 'name'));
  }

  /**
   * Speakers use the person's page unless visitors can't see it.
   */
  public function testPerformers(): void {
    $person = $this->createNode('hs_person', ['title' => 'Ada Lovelace']);
    $unpublished = $this->createNode('hs_person', ['title' => 'Unpublished', 'status' => 0]);
    $cache = new CacheableMetadata();
    $properties = $this->getProperties([
      'field_hs_event_speaker' => [
        $this->createSpeaker('Label of Ada', $person),
        $this->createSpeaker('Smith, John "Jack"'),
        $this->createSpeaker('Label of unpublished', $unpublished),
      ],
    ], $cache);

    $this->assertSame([
      [
        '@type' => 'Person',
        'name' => 'Ada Lovelace',
        'url' => $person->toUrl()->setAbsolute()->toString(),
      ],
      ['@type' => 'Person', 'name' => 'Smith, John "Jack"'],
      ['@type' => 'Person', 'name' => 'Label of unpublished'],
    ], $properties['performer']);
    // Publishing or renaming a person has to update the event page.
    $this->assertContains("node:{$person->id()}", $cache->getCacheTags());
    $this->assertContains("node:{$unpublished->id()}", $cache->getCacheTags());
  }

  /**
   * Events in a series point to it, unless visitors can't see it.
   */
  public function testSeries(): void {
    $series = $this->createNode('hs_event_series', ['title' => 'Fall Lectures']);
    $unpublished = $this->createNode('hs_event_series', ['title' => 'Unpublished', 'status' => 0]);
    $properties = $this->getProperties(['field_hs_event_series' => [$series, $unpublished]]);
    $this->assertSame([
      'superEvent' => [
        '@type' => 'EventSeries',
        'name' => 'Fall Lectures',
        'url' => $series->toUrl()->setAbsolute()->toString(),
      ],
    ], $properties);
  }

  /**
   * Get the properties of a new event.
   */
  protected function getProperties(array $values, ?CacheableMetadata $cache = NULL): array {
    $event = $this->createNode('hs_event', $values);
    return $this->container->get('hs_events.event_structured_data')->getProperties($event, $cache ?? new CacheableMetadata());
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
   * Create a speaker.
   */
  protected function createSpeaker(string $label, ?NodeInterface $person = NULL): HsEntityInterface {
    $speaker = HsEntity::create([
      'bundle' => 'event_collections__speaker',
      'label' => $label,
      'field_speaker_person' => $person,
    ]);
    $speaker->save();
    return $speaker;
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
