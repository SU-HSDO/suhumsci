<?php

namespace Drupal\hs_canvas;

use Drupal\canvas\Entity\Component;
use Drupal\canvas\Entity\ContentTemplate;
use Drupal\canvas\ShapeMatcher\PropSourceSuggester;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\TypedData\EntityDataDefinition;
use Drupal\Core\Theme\ComponentPluginManager;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;

/**
 * Creates the Canvas content templates and exposed slot fields.
 *
 * Templates are built in code instead of by hand in the Canvas UI so the
 * prototype can be rebuilt from scratch on any local site. Field links come
 * from Canvas' own PropSourceSuggester, so they are always expressions Canvas
 * considers valid for the bundle.
 */
class ContentTemplateBuilder {

  /**
   * Exposed slot field holding each node's own components.
   */
  const SLOT_CONTENT = 'canvas_slot_content';

  /**
   * Exposed slot field holding a Flexible Page's hero.
   */
  const SLOT_HERO = 'canvas_slot_hero';

  /**
   * The tree under construction.
   */
  protected array $tree = [];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PropSourceSuggester $suggester,
    protected ComponentPluginManager $componentPluginManager,
    protected UuidInterface $uuid,
  ) {}

  /**
   * Builds and saves every template.
   *
   * @return string[]
   *   IDs of the saved templates.
   */
  public function buildAll(): array {
    $this->ensureSlotField(self::SLOT_HERO, ['hs_basic_page' => 'Hero']);
    $this->ensureSlotField(self::SLOT_CONTENT, [
      'hs_basic_page' => 'Page content',
      'hs_event' => 'Additional content',
      'hs_news' => 'Additional content',
    ]);
    return [
      $this->save('hs_basic_page', $this->flexiblePage(), [
        self::SLOT_HERO => 'Hero',
        self::SLOT_CONTENT => 'Page content',
      ]),
      $this->save('hs_event', $this->event(), [self::SLOT_CONTENT => 'Additional content']),
      $this->save('hs_news', $this->news(), [self::SLOT_CONTENT => 'Additional content']),
    ];
  }

  /**
   * Flexible Page: hero slot, page title, then the editable content slot.
   *
   * @return array<string, array{0: string, 1: string}>
   *   Exposed slot attachment points keyed by slot field name.
   */
  protected function flexiblePage(): array {
    $wrapper = $this->add('page-wrapper', ['page_type' => 'flexible-page']);
    $hero = $this->add('page-section', ['width' => 'full'], $wrapper, 'content');
    $title = $this->add('page-section', ['width' => 'main'], $wrapper, 'content');
    $this->add('heading', [
      'text' => $this->link('hs_basic_page', 'heading', 'text', 'title'),
      'level' => 'h1',
      'page_title' => TRUE,
    ], $title, 'content');
    $content = $this->add('page-section', ['width' => 'main'], $wrapper, 'content');
    return [
      self::SLOT_HERO => [$hero, 'content'],
      self::SLOT_CONTENT => [$content, 'content'],
    ];
  }

  /**
   * Event: structured fields in the image layout, then an editable slot.
   */
  protected function event(): array {
    $bundle = 'hs_event';
    $wrapper = $this->add('page-wrapper', ['page_type' => 'event']);
    $layout = $this->add('page-layout-image', ['image_alignment' => 'right'], $wrapper, 'content');
    $this->add('heading', [
      'text' => $this->link($bundle, 'heading', 'text', 'title'),
      'level' => 'h1',
      'page_title' => TRUE,
    ], $layout, 'title');
    foreach ([
      'hs_canvas_event_when' => 'Date',
      'field_hs_event_sponsor' => 'Event Sponsor',
      'field_hs_event_location' => 'Location',
    ] as $field => $label) {
      $this->add('labeled-value', [
        'label' => $label,
        'value' => $this->link($bundle, 'labeled-value', 'value', $field),
      ], $layout, 'details');
    }
    $this->add('text', [
      'text' => $this->link($bundle, 'text', 'text', 'field_hs_event_admission'),
    ], $layout, 'details');
    $this->add('button', [
      'text' => $this->link($bundle, 'button', 'text', 'field_hs_event_registration'),
      'url' => $this->link($bundle, 'button', 'url', 'field_hs_event_registration'),
      'style' => 'button',
    ], $layout, 'details');
    $this->add('image', [
      'image' => $this->link($bundle, 'image', 'image', 'field_hs_event_image'),
    ], $layout, 'image');
    $this->add('text', [
      'text' => $this->link($bundle, 'text', 'text', 'body'),
    ], $layout, 'body');
    $content = $this->add('page-section', ['width' => 'main'], $wrapper, 'content');
    return [self::SLOT_CONTENT => [$content, 'content']];
  }

  /**
   * News: title, image, date, byline and body, then an editable slot.
   */
  protected function news(): array {
    $bundle = 'hs_news';
    $wrapper = $this->add('page-wrapper', ['page_type' => 'news-item']);
    $layout = $this->add('page-layout-image', ['image_alignment' => 'right'], $wrapper, 'content');
    $this->add('heading', [
      'text' => $this->link($bundle, 'heading', 'text', 'title'),
      'level' => 'h1',
      'page_title' => TRUE,
    ], $layout, 'details');
    $this->add('image', [
      'image' => $this->link($bundle, 'image', 'image', 'field_hs_news_image'),
    ], $layout, 'body');
    $this->add('labeled-value', [
      'label' => 'Published',
      'value' => $this->link($bundle, 'labeled-value', 'value', 'hs_canvas_news_date'),
    ], $layout, 'body');
    $this->add('labeled-value', [
      'label' => 'By',
      'value' => $this->link($bundle, 'labeled-value', 'value', 'field_news_byline'),
    ], $layout, 'body');
    $this->add('text', [
      'text' => $this->link($bundle, 'text', 'text', 'body'),
    ], $layout, 'body');
    $content = $this->add('page-section', ['width' => 'main'], $wrapper, 'content');
    return [self::SLOT_CONTENT => [$content, 'content']];
  }

  /**
   * Appends a component instance to the tree.
   *
   * @return string
   *   The new instance UUID.
   */
  protected function add(string $sdc, array $inputs, ?string $parent = NULL, ?string $slot = NULL): string {
    $component = Component::load("sdc.humsci_basic.$sdc");
    if (!$component) {
      throw new \RuntimeException("Canvas component sdc.humsci_basic.$sdc does not exist. Rebuild caches first.");
    }
    $uuid = $this->uuid->generate();
    $item = [
      'uuid' => $uuid,
      'component_id' => $component->id(),
      'component_version' => $component->getActiveVersion(),
      'inputs' => $inputs,
    ];
    if ($parent) {
      $item['parent_uuid'] = $parent;
      $item['slot'] = $slot;
    }
    $this->tree[] = $item;
    return $uuid;
  }

  /**
   * Returns the entity-field prop source linking a prop to a field.
   */
  protected function link(string $bundle, string $sdc, string $prop, string $field): array {
    $plugin_id = "humsci_basic:$sdc";
    $metadata = $this->componentPluginManager->createInstance($plugin_id)->metadata;
    $suggestions = $this->suggester->suggest($plugin_id, $metadata, EntityDataDefinition::create('node', $bundle));
    $needle = "␜entity:node:{$bundle}␝{$field}␞";
    foreach ($suggestions as $key => $info) {
      if (!str_ends_with($key, "␟{$prop}")) {
        continue;
      }
      foreach ($info['entity-field'] as $source) {
        if (str_contains((string) $source->expression, $needle)) {
          return $source->toArray();
        }
      }
    }
    throw new \RuntimeException("Canvas cannot link $sdc.$prop to $bundle.$field.");
  }

  /**
   * Validates and saves a template from the current tree.
   */
  protected function save(string $bundle, array $slots, array $labels): string {
    $id = "node.$bundle.full";
    $storage = $this->entityTypeManager->getStorage(ContentTemplate::ENTITY_TYPE_ID);
    if ($existing = $storage->load($id)) {
      $existing->delete();
    }
    $exposed = [];
    foreach ($slots as $field => [$component_uuid, $slot_name]) {
      $exposed[$field] = [
        'component_uuid' => $component_uuid,
        'slot_name' => $slot_name,
        'label' => $labels[$field],
      ];
    }
    $template = $storage->create([
      'id' => $id,
      'content_entity_type_id' => 'node',
      'content_entity_type_bundle' => $bundle,
      'content_entity_type_view_mode' => 'full',
      'component_tree' => $this->tree,
      'exposed_slots' => $exposed,
      'status' => TRUE,
    ]);
    $this->tree = [];
    $violations = $template->getTypedData()->validate();
    if ($violations->count()) {
      $messages = [];
      foreach ($violations as $violation) {
        $messages[] = $violation->getPropertyPath() . ': ' . strip_tags((string) $violation->getMessage());
      }
      throw new \RuntimeException("Template $id is invalid:\n" . implode("\n", $messages));
    }
    $template->save();
    return $id;
  }

  /**
   * Creates a component_tree slot field on the given bundles.
   *
   * @param string $field_name
   *   The field machine name; must start with canvas_slot_.
   * @param array<string, string> $bundles
   *   Field labels keyed by node bundle.
   */
  protected function ensureSlotField(string $field_name, array $bundles): void {
    if (!FieldStorageConfig::loadByName('node', $field_name)) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'type' => 'component_tree',
        'cardinality' => -1,
        'translatable' => TRUE,
      ])->save();
      // The storage definitions cache is not always rebuilt in the same
      // request, and FieldConfig refuses to attach to an unknown storage.
      \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
    }
    foreach ($bundles as $bundle => $label) {
      if (!FieldConfig::loadByName('node', $bundle, $field_name)) {
        FieldConfig::create([
          'field_name' => $field_name,
          'entity_type' => 'node',
          'bundle' => $bundle,
          'label' => $label,
        ])->save();
      }
    }
  }

}
