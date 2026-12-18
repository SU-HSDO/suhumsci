<?php

namespace Drupal\hs_canvas\Migration;

use Drupal\canvas\Entity\Component;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\hs_canvas\ContentTemplateBuilder;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;

/**
 * Converts Flexible Page paragraphs into Canvas exposed slot content.
 *
 * Paragraph fields are left untouched so a migrated page can be compared to,
 * or reverted to, its Paragraphs version. Only the canvas_slot_* fields are
 * written.
 */
class ParagraphToCanvasMigrator {

  /**
   * Paragraph types with no Canvas equivalent yet, and why.
   */
  const UNSUPPORTED = [
    'hs_cmap' => 'Curriculum map needs a dedicated component.',
    'hs_cmap_year' => 'Curriculum map needs a dedicated component.',
    'hs_cmap_qtr' => 'Curriculum map needs a dedicated component.',
    'hs_cmap_qtr_crs' => 'Curriculum map needs a dedicated component.',
    'hs_priv_text_area' => 'Private paragraphs need field access rules in Canvas.',
    'hs_priv_collection' => 'Private paragraphs need field access rules in Canvas.',
    'stanford_gallery' => 'Gallery needs a multi-image component.',
    'hs_gradient_hero_slider' => 'Sliders need a carousel component.',
    'hs_sptlght_slder' => 'Sliders need a carousel component.',
  ];

  /**
   * Tree items being built for the current slot.
   */
  protected array $items = [];

  /**
   * Paragraph types skipped during the current run, with counts.
   */
  protected array $skipped = [];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected UuidInterface $uuid,
  ) {}

  /**
   * Migrates one Flexible Page.
   *
   * @return array{migrated: int, skipped: array<string, int>}
   *   Count of component instances created and skipped paragraph types.
   */
  public function migrate(NodeInterface $node, bool $save = TRUE): array {
    $this->skipped = [];
    $count = 0;
    foreach ([
      'field_hs_page_hero' => ContentTemplateBuilder::SLOT_HERO,
      'field_hs_page_components' => ContentTemplateBuilder::SLOT_CONTENT,
    ] as $source => $slot_field) {
      if (!$node->hasField($source) || !$node->hasField($slot_field)) {
        continue;
      }
      $this->items = [];
      $this->convertList($node->get($source));
      $count += count($this->items);
      $node->set($slot_field, $this->items);
    }

    $violations = $node->validate()->filterByFields(array_diff(
      array_keys($node->getFieldDefinitions()),
      [ContentTemplateBuilder::SLOT_HERO, ContentTemplateBuilder::SLOT_CONTENT],
    ));
    if ($violations->count()) {
      $messages = [];
      foreach ($violations as $violation) {
        $messages[] = $violation->getPropertyPath() . ': ' . strip_tags((string) $violation->getMessage());
      }
      throw new \RuntimeException(sprintf("Node %s does not validate:\n%s", $node->id(), implode("\n", $messages)));
    }
    if ($save) {
      $node->setNewRevision();
      $node->setRevisionLogMessage('Migrated Paragraphs to Canvas (HSD8-2072 prototype).');
      $node->save();
    }
    return ['migrated' => $count, 'skipped' => $this->skipped];
  }

  /**
   * Converts every paragraph in a reference field into tree items.
   */
  protected function convertList(FieldItemListInterface $list, ?string $parent = NULL, ?string $slot = NULL): void {
    foreach ($list->referencedEntities() as $paragraph) {
      $this->convert($paragraph, $parent, $slot);
    }
  }

  /**
   * Converts one paragraph, recursing into child paragraphs.
   */
  protected function convert(ParagraphInterface $p, ?string $parent, ?string $slot): void {
    switch ($p->bundle()) {
      case 'hs_text_area':
        $this->add('text', ['text' => $this->html($p, 'field_hs_text_area')], $parent, $slot);
        return;

      case 'hs_postcard':
        $layout = $this->value($p, 'field_hs_postcard_layout') ?: 'vertical';
        $this->add('card', [
          'title' => $this->value($p, 'field_hs_postcard_title'),
          'body' => $this->html($p, 'field_hs_postcard_body'),
          'image' => $this->media($p, 'field_hs_postcard_image'),
          'link_url' => $this->linkUri($p, 'field_hs_postcard_link'),
          'link_text' => $this->linkTitle($p, 'field_hs_postcard_link'),
          'layout' => $layout,
          'style' => $this->value($p, 'field_hs_postcard_vertical_style') ?: 'plain',
          'alignment' => $this->value($p, 'field_hs_postcard_alignment') ?: 'left',
          'heading_level' => $layout === 'horizontal' ? 'h2' : 'h3',
        ], $parent, $slot);
        return;

      case 'hs_accordion':
        $this->add('accordion', [
          'title' => $this->value($p, 'field_hs_accordion_summary'),
          'body' => $this->html($p, 'field_hs_accordion_description'),
          'heading_level' => $this->value($p, 'field_summary_heading_level') ?: 'h2',
          'style' => $this->value($p, 'field_hs_accordion_style') ?: 'default',
          'open' => (bool) $this->value($p, 'field_hs_accord_expcol'),
        ], $parent, $slot);
        return;

      case 'hs_callout_box':
        $this->add('callout-box', [
          'body' => $this->html($p, 'field_hs_callout_box_body'),
          'alignment' => $this->value($p, 'field_hs_callout_align') ?: 'right',
          'background' => $this->value($p, 'field_hs_callout_background') ?: 'default',
        ], $parent, $slot);
        return;

      case 'hs_spotlight':
        $background = $this->value($p, 'field_hs_spotlight_background');
        $this->add('spotlight', [
          'title' => $this->value($p, 'field_hs_spotlight_title'),
          'body' => $this->html($p, 'field_hs_spotlight_body'),
          'image' => $this->media($p, 'field_hs_spotlight_image'),
          'link_url' => $this->linkUri($p, 'field_hs_spotlight_link'),
          'link_text' => $this->linkTitle($p, 'field_hs_spotlight_link'),
          'image_position' => $this->value($p, 'field_hs_spotlight_media_align') === 'image-left' ? 'left' : 'right',
          'style' => $this->value($p, 'field_hs_spotlight_style') ?: 'framed',
          'background' => $background === 'hb-spotlight--background-gray' ? 'gray' : 'default',
          'image_height' => $this->value($p, 'field_hs_spotlight_image_height') ?: 'tall',
        ], $parent, $slot);
        return;

      case 'hs_testimonial':
        $this->add('testimonial', [
          'quote' => $this->value($p, 'field_hs_testimonial_quote'),
          'name' => $this->value($p, 'field_hs_testimonial_name'),
          'position' => $this->value($p, 'field_hs_testimonial_position'),
          'image' => $this->media($p, 'field_hs_testimonial_image'),
          'link_url' => $this->linkUri($p, 'field_hs_testimonial_link'),
          'link_text' => $this->linkTitle($p, 'field_hs_testimonial_link'),
          'quote_position' => $this->value($p, 'field_hs_testimonial_align') === 'quote-bottom' ? 'bottom' : 'top',
        ], $parent, $slot);
        return;

      case 'hs_clr_bnd':
        $this->add('color-band', [
          'title' => $this->value($p, 'field_hs_clr_bnd_ttl'),
          'text' => $this->value($p, 'field_hs_clr_bnd_txt'),
          'link_url' => $this->linkUri($p, 'field_hs_clr_bnd_lnk'),
          'link_text' => $this->linkTitle($p, 'field_hs_clr_bnd_lnk'),
          'color' => $this->value($p, 'field_hs_clr_bnd_bg') ?: 'default',
          'width' => $this->value($p, 'field_hs_clr_bnd_width') ?: 'limited-width',
        ], $parent, $slot);
        return;

      case 'hs_hero_image':
        $this->add('hero', [
          'image' => $this->media($p, 'field_hs_hero_image'),
          'title' => $this->value($p, 'field_hs_hero_title'),
          'body' => $this->html($p, 'field_hs_hero_body'),
          'link_url' => $this->linkUri($p, 'field_hs_hero_link'),
          'link_text' => $this->linkTitle($p, 'field_hs_hero_link'),
        ], $parent, $slot);
        return;

      case 'hs_banner':
        $this->add('banner', [
          'image' => $this->media($p, 'field_hs_banner_image'),
          'height' => $this->value($p, 'field_hs_banner_image_height') ?: 'short',
        ], $parent, $slot);
        return;

      case 'hs_gradient_hero':
        $this->add('gradient-hero', [
          'title' => $this->value($p, 'field_hs_gradient_hero_title'),
          'body' => $this->html($p, 'field_hs_gradient_hero_body'),
          'image' => $this->media($p, 'field_hs_gradient_hero_image'),
          'link_url' => $this->linkUri($p, 'field_hs_gradient_hero_link'),
          'link_text' => $this->linkTitle($p, 'field_hs_gradient_hero_link'),
          'alignment' => $this->value($p, 'field_hs_gradient_hero_alignment') === 'content-right' ? 'right' : 'default',
        ], $parent, $slot);
        return;

      case 'hs_carousel':
        // A carousel component is out of scope for the prototype; keep the
        // first slide so the page still has a hero.
        $slides = $p->get('field_hs_carousel_slides')->referencedEntities();
        if ($slides) {
          $this->convert(reset($slides), $parent, $slot);
        }
        $this->skipped['hs_carousel (extra slides)'] = ($this->skipped['hs_carousel (extra slides)'] ?? 0) + max(0, count($slides) - 1);
        return;

      case 'hs_collection':
        $title_setting = $this->value($p, 'field_title_settings');
        $collection = $this->add('collection', [
          'title' => $this->value($p, 'field_title'),
          'title_display' => match ($title_setting) {
            'collection_title_sr_only' => 'visually-hidden',
            'collection_title_visible', NULL, '' => 'visible',
            default => 'none',
          },
          'per_row' => (int) ($this->value($p, 'field_hs_collection_per_row') ?: 3),
          'raised_cards' => (bool) $this->value($p, 'field_raised_cards'),
          'uniform_height' => (bool) $this->value($p, 'field_hs_collection_uh'),
          'background' => $this->value($p, 'field_hs_collection_background') ?: 'bg-none',
          'background_width' => $this->value($p, 'field_hs_collection_bg_width') ?: 'limited-width',
        ], $parent, $slot);
        $this->convertList($p->get('field_hs_collection_items'), $collection, 'items');
        return;

      case 'hs_timeline':
        $timeline = $this->add('timeline', [
          'title' => $this->value($p, 'field_hs_time_title'),
          'collapsed' => (bool) $this->value($p, 'field_hs_field_add_expand_collap'),
        ], $parent, $slot);
        $this->convertList($p->get('field_hs_timeline'), $timeline, 'items');
        return;

      case 'hs_timeline_item':
        $this->add('timeline-item', [
          'heading' => $this->value($p, 'field_hs_timeline_item_summary'),
          'subheading' => $this->value($p, 'field_hs_timeline_item_subheadin'),
          'description' => $this->html($p, 'field_hs_timeline_item_descripti'),
        ], $parent, $slot);
        return;

      case 'hs_view':
        $this->convertView($p, $parent, $slot);
        return;

      default:
        $this->skipped[$p->bundle()] = ($this->skipped[$p->bundle()] ?? 0) + 1;
    }
  }

  /**
   * Converts a View paragraph into the matching Views block component.
   */
  protected function convertView(ParagraphInterface $p, ?string $parent, ?string $slot): void {
    $value = $p->get('field_hs_view')->first()?->getValue() ?? [];
    $component = $value ? Component::load('block.views_block.' . $value['target_id'] . '-' . $value['display_id']) : NULL;
    if (!$component) {
      $this->skipped['hs_view (no Canvas block)'] = ($this->skipped['hs_view (no Canvas block)'] ?? 0) + 1;
      return;
    }
    // Start from the block's own defaults: the items_per_page type differs
    // between Views depending on whether the display allows overriding it.
    $inputs = array_diff_key($component->getSettings()['default_settings'] ?? [], array_flip(['id', 'provider']));
    $this->items[] = $this->item($component, ['label' => ''] + $inputs, $parent, $slot);
  }

  /**
   * Appends an SDC instance and returns its UUID.
   */
  protected function add(string $sdc, array $inputs, ?string $parent, ?string $slot): string {
    $component = Component::load("sdc.humsci_basic.$sdc");
    // Empty optional values are omitted so the component's own default applies.
    $inputs = array_filter($inputs, fn ($value) => $value !== NULL && $value !== '');
    $item = $this->item($component, $inputs, $parent, $slot);
    $this->items[] = $item;
    return $item['uuid'];
  }

  /**
   * Builds a component tree item.
   */
  protected function item(Component $component, array $inputs, ?string $parent, ?string $slot): array {
    $item = [
      'uuid' => $this->uuid->generate(),
      'component_id' => $component->id(),
      'component_version' => $component->getActiveVersion(),
      'inputs' => $inputs,
    ];
    if ($parent) {
      $item['parent_uuid'] = $parent;
      $item['slot'] = $slot;
    }
    return $item;
  }

  /**
   * Returns a scalar field value, or NULL.
   */
  protected function value(ParagraphInterface $p, string $field): mixed {
    return $p->hasField($field) && !$p->get($field)->isEmpty() ? $p->get($field)->value : NULL;
  }

  /**
   * Returns a formatted text value in Canvas' stored shape.
   */
  protected function html(ParagraphInterface $p, string $field): ?array {
    if (!$p->hasField($field) || $p->get($field)->isEmpty()) {
      return NULL;
    }
    return ['value' => $p->get($field)->value, 'format' => 'basic_html'];
  }

  /**
   * Returns a referenced media ID, which is how Canvas stores image props.
   */
  protected function media(ParagraphInterface $p, string $field): ?int {
    return $p->hasField($field) && !$p->get($field)->isEmpty() ? (int) $p->get($field)->target_id : NULL;
  }

  /**
   * Returns a link value in Canvas' stored uri-reference shape.
   */
  protected function linkUri(ParagraphInterface $p, string $field): ?array {
    if (!$p->hasField($field) || $p->get($field)->isEmpty()) {
      return NULL;
    }
    return ['uri' => $p->get($field)->uri, 'options' => []];
  }

  /**
   * Returns a link's title, or NULL.
   */
  protected function linkTitle(ParagraphInterface $p, string $field): ?string {
    return $p->hasField($field) && !$p->get($field)->isEmpty() ? ($p->get($field)->title ?: NULL) : NULL;
  }

}
