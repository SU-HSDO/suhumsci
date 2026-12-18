<?php

namespace Drupal\hs_canvas\Hook;

use Drupal\canvas\PropShape\CandidateStorablePropShape;
use Drupal\block\BlockInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\Display\EntityFormDisplayInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\hs_canvas\Field\FormattedFieldItemList;

/**
 * Hook implementations for the Canvas prototype.
 */
class HsCanvasHooks {

  /**
   * Formatted copies of fields Canvas cannot link to directly.
   *
   * Keyed by bundle, then computed field name. Each value is the source
   * field, the label, and an optional formatter overriding the default
   * display's formatter.
   */
  const FORMATTED_FIELDS = [
    'hs_event' => ['hs_canvas_event_when' => ['field_hs_event_date', 'Date (formatted)', NULL]],
    'hs_news' => [
      'hs_canvas_news_date' => [
        'field_hs_news_date',
        'Date (formatted)',
        ['type' => 'datetime_custom', 'settings' => ['date_format' => 'F j, Y']],
      ],
    ],
  ];

  /**
   * Legacy layout fields replaced by Canvas exposed slots, keyed by bundle.
   */
  const REPLACED_FIELDS = [
    'hs_basic_page' => ['field_hs_page_components', 'field_hs_page_hero', 'layout_builder__layout'],
  ];

  /**
   * Implements hook_block_access().
   *
   * The theme hides its page title block on node pages by path, which does not
   * match Canvas' preview routes, so previews showed the title twice: once from
   * the block and once from the content template.
   */
  #[Hook('block_access')]
  public function blockAccess(BlockInterface $block, string $operation, AccountInterface $account): AccessResultInterface {
    $route = \Drupal::routeMatch()->getRouteName() ?? '';
    return AccessResult::forbiddenIf($operation === 'view' && $block->getPluginId() === 'page_title_block' && str_starts_with($route, 'canvas.'))
      ->addCacheContexts(['route.name']);
  }

  /**
   * Implements hook_entity_form_display_alter().
   *
   * Once Canvas renders a bundle, its Paragraphs and Layout Builder widgets
   * would edit data nobody sees. The data stays on the entity so the page can
   * be reverted; only the widgets are removed.
   */
  #[Hook('entity_form_display_alter')]
  public function entityFormDisplayAlter(EntityFormDisplayInterface $form_display, array $context): void {
    if ($context['entity_type'] !== 'node' || empty(self::REPLACED_FIELDS[$context['bundle']])) {
      return;
    }
    $template = \Drupal::entityTypeManager()->getStorage('content_template')->load("node.{$context['bundle']}.full");
    if (!$template || !$template->status()) {
      return;
    }
    foreach (self::REPLACED_FIELDS[$context['bundle']] as $field) {
      $form_display->removeComponent($field);
    }
  }

  /**
   * Implements hook_entity_bundle_field_info().
   */
  #[Hook('entity_bundle_field_info')]
  public function entityBundleFieldInfo(EntityTypeInterface $entity_type, string $bundle): array {
    $fields = [];
    if ($entity_type->id() !== 'node') {
      return $fields;
    }
    foreach (self::FORMATTED_FIELDS[$bundle] ?? [] as $name => [$source, $label, $formatter]) {
      $fields[$name] = BaseFieldDefinition::create('string')
        ->setName($name)
        ->setTargetEntityTypeId('node')
        ->setTargetBundle($bundle)
        // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
        ->setLabel(new TranslatableMarkup($label))
        ->setComputed(TRUE)
        // Canvas skips read-only base fields when suggesting links.
        ->setReadOnly(FALSE)
        ->setClass(FormattedFieldItemList::class)
        ->setSetting('source_field', $source)
        ->setSetting('formatter', $formatter)
        ->setDisplayConfigurable('view', FALSE)
        ->setDisplayConfigurable('form', FALSE);
    }
    return $fields;
  }

  /**
   * Implements hook_canvas_storable_prop_shape_alter().
   *
   * Canvas stores block-level HTML props in its own locked format, which only
   * allows paragraphs, lists and inline markup. Existing H&S body content
   * relies on headings, tables, buttons and embedded media, so block HTML
   * props use the site's main editor format instead.
   */
  #[Hook('canvas_storable_prop_shape_alter')]
  public function canvasStorablePropShapeAlter(CandidateStorablePropShape $storable_prop_shape): void {
    $schema = $storable_prop_shape->shape->schema;
    if (($schema['contentMediaType'] ?? NULL) === 'text/html' && ($schema['x-formatting-context'] ?? 'block') === 'block') {
      $storable_prop_shape->fieldInstanceSettings = ['allowed_formats' => ['basic_html']];
      $storable_prop_shape->addCacheTags(['config:filter.format.basic_html']);
    }
  }

}
