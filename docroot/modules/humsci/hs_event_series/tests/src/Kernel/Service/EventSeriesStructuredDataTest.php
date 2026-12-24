<?php

namespace Drupal\Tests\hs_event_series\Kernel\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\hs_event_series\Service\EventSeriesStructuredData;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the structured data of event series.
 */
#[CoversClass(EventSeriesStructuredData::class)]
#[Group('hs_event_series')]
#[RunTestsInSeparateProcesses]
class EventSeriesStructuredDataTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'datetime',
    'datetime_range',
    'field',
    'hs_event_series',
    'hs_events',
    'hs_field_helpers',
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
    $this->installConfig(['system', 'user']);
    $this->config('system.date')->set('timezone.default', 'America/Los_Angeles')->save();
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('access content')->save();

    foreach (['hs_event', 'hs_event_series'] as $type) {
      NodeType::create(['type' => $type, 'name' => $type])->save();
    }
    $this->createField('node', 'hs_event', 'field_hs_event_date', 'smartdate');
    $this->createField('node', 'hs_event', 'field_hs_event_series', 'entity_reference', ['target_type' => 'node']);
  }

  /**
   * Only public events of the series that have not ended are listed, in order.
   */
  public function testEvents(): void {
    $series = $this->createNode('hs_event_series', []);
    $other = $this->createNode('hs_event_series', []);
    $cache = new CacheableMetadata();
    $this->assertSame([], $this->getProperties($series, $cache));
    // Adding the first event has to update the series page.
    $this->assertContains('node_list:hs_event', $cache->getCacheTags());

    $later = $this->createEvent('Later, "part 2"', [$other, $series], '2099-07-15 17:00', '2099-07-15 18:00');
    $this->createEvent('Past', [$series], '2020-01-15 17:00', '2020-01-15 18:00');
    $this->createEvent('Other series', [$other], '2099-01-15 17:00', '2099-01-15 18:00');
    $this->createEvent('Unpublished', [$series], '2099-01-15 17:00', '2099-01-15 18:00', 0);
    $this->createNode('hs_event', ['title' => 'No date', 'field_hs_event_series' => [$series]]);

    $expected_later = [
      '@type' => 'Event',
      'name' => 'Later, "part 2"',
      'url' => $later->toUrl()->setAbsolute()->toString(),
      'startDate' => '2099-07-15T17:00:00-07:00',
    ];
    $this->assertSame(['subEvent' => $expected_later], $this->getProperties($series));

    // An event that started and has not ended is still listed.
    $ongoing = $this->createEvent('Ongoing', [$series], '2020-01-15 17:00', '2099-01-15 18:00');
    $this->assertSame([
      'subEvent' => [
        [
          '@type' => 'Event',
          'name' => 'Ongoing',
          'url' => $ongoing->toUrl()->setAbsolute()->toString(),
          'startDate' => '2020-01-15T17:00:00-08:00',
        ],
        $expected_later,
      ],
    ], $this->getProperties($series));
  }

  /**
   * Get the properties of an event series.
   */
  protected function getProperties(NodeInterface $series, ?CacheableMetadata $cache = NULL): array {
    return $this->container->get('hs_event_series.event_series_structured_data')->getProperties($series, $cache ?? new CacheableMetadata());
  }

  /**
   * Create an event, with dates in the time zone of the site.
   */
  protected function createEvent(string $title, array $series, string $start, string $end, int $status = 1): NodeInterface {
    $timezone = new \DateTimeZone('America/Los_Angeles');
    return $this->createNode('hs_event', [
      'title' => $title,
      'status' => $status,
      'field_hs_event_series' => $series,
      'field_hs_event_date' => [
        'value' => (new \DateTimeImmutable($start, $timezone))->getTimestamp(),
        'end_value' => (new \DateTimeImmutable($end, $timezone))->getTimestamp(),
      ],
    ]);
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
