<?php

namespace Drupal\hs_canvas;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ExtensionPathResolver;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;

/**
 * Builds legacy Paragraphs content so the Canvas migration has real input.
 *
 * Local databases usually hold no Flexible Pages, so the prototype needs a
 * reproducible set of paragraph-built pages, events and news to migrate and
 * to compare against after migration.
 */
class LegacyContentGenerator {

  /**
   * Media created during this run, reused across nodes.
   *
   * @var \Drupal\media\MediaInterface[]
   */
  protected array $media = [];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FileSystemInterface $fileSystem,
    protected ExtensionPathResolver $extensionPathResolver,
  ) {}

  /**
   * Generates the demo content set.
   *
   * @return \Drupal\node\NodeInterface[]
   *   The created nodes keyed by a stable demo key.
   */
  public function generate(): array {
    $this->ensureMedia();
    $nodes = [];
    $nodes['flexible_page'] = $this->createFlexiblePage();
    $nodes['flexible_page_simple'] = $this->createSimpleFlexiblePage();
    foreach ([1, 2] as $i) {
      $nodes["event_$i"] = $this->createEvent($i);
      $nodes["news_$i"] = $this->createNews($i);
    }
    return $nodes;
  }

  /**
   * Creates image media items from images shipped with default content.
   */
  protected function ensureMedia(): void {
    if ($this->media) {
      return;
    }
    $source = $this->extensionPathResolver->getPath('module', 'humsci_default_content') . '/content/file';
    $directory = 'public://hs-canvas-demo';
    $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $files = [
      'sylwia-bartyzel-114124.jpg' => 'Open book on a table',
      'mari-helin-tuominen-38313.jpg' => 'Lake landscape',
      'sincerely-media-jzsbzvfw-2q-unsplash.jpg' => 'Students studying',
      '100611-050.jpg' => 'Stanford campus',
    ];
    foreach ($files as $filename => $alt) {
      $uri = $this->fileSystem->copy("$source/$filename", "$directory/$filename", FileExists::Replace);
      $file_storage = $this->entityTypeManager->getStorage('file');
      $existing = $file_storage->loadByProperties(['uri' => $uri]);
      $file = $existing ? reset($existing) : $file_storage->create(['uri' => $uri, 'status' => 1]);
      $file->save();
      $media = $this->entityTypeManager->getStorage('media')->create([
        'bundle' => 'image',
        'name' => "Canvas demo: $alt",
        'field_media_image' => ['target_id' => $file->id(), 'alt' => $alt],
        'status' => 1,
      ]);
      $media->save();
      $this->media[] = $media;
    }
  }

  /**
   * Returns a demo media item by index.
   */
  protected function media(int $index): MediaInterface {
    return $this->media[$index % count($this->media)];
  }

  /**
   * Creates and saves a paragraph.
   */
  protected function paragraph(string $type, array $values): ParagraphInterface {
    /** @var \Drupal\paragraphs\ParagraphInterface $paragraph */
    $paragraph = $this->entityTypeManager->getStorage('paragraph')->create(['type' => $type] + $values);
    $paragraph->save();
    return $paragraph;
  }

  /**
   * Shorthand for a formatted text value.
   */
  protected function html(string $markup): array {
    return ['value' => $markup, 'format' => 'basic_html'];
  }

  /**
   * Builds the full paragraph showcase Flexible Page.
   */
  protected function createFlexiblePage(): NodeInterface {
    $lorem = '<p>The School of Humanities and Sciences is the foundation of a liberal arts education at Stanford. Faculty, students and staff work across <a href="/">disciplines</a> to answer big questions.</p>';

    $hero = $this->paragraph('hs_hero_image', [
      'field_hs_hero_image' => $this->media(3),
      'field_hs_hero_title' => 'Legacy hero image',
      'field_hs_hero_body' => $this->html('<p>This hero is a paragraph in the page hero field.</p>'),
      'field_hs_hero_link' => ['uri' => 'internal:/', 'title' => 'Learn more'],
    ]);

    $postcards = [];
    foreach ([0, 1, 2] as $i) {
      $postcards[] = $this->paragraph('hs_postcard', [
        'field_hs_postcard_title' => 'Collection card ' . ($i + 1),
        'field_hs_postcard_body' => $this->html('<p>A short postcard summary inside a collection.</p>'),
        'field_hs_postcard_image' => $this->media($i),
        'field_hs_postcard_link' => ['uri' => 'internal:/', 'title' => 'Read more'],
        'field_hs_postcard_layout' => 'vertical',
        'field_hs_postcard_vertical_style' => 'plain',
      ]);
    }

    $timeline_items = [];
    $history = [
      '1891' => 'University founded',
      '1948' => 'School of Humanities and Sciences formed',
      '2026' => 'Canvas prototype',
    ];
    foreach ($history as $year => $summary) {
      $timeline_items[] = $this->paragraph('hs_timeline_item', [
        'field_hs_timeline_item_summary' => $year,
        'field_hs_timeline_item_subheadin' => $summary,
        'field_hs_timeline_item_descripti' => $this->html("<p>Details about $summary.</p>"),
      ]);
    }

    $components = [
      $this->paragraph('hs_text_area', [
        'field_hs_text_area' => $this->html('<h2>About this page</h2>' . $lorem . '<ul><li>First point</li><li>Second point</li></ul>'),
      ]),
      $this->paragraph('hs_postcard', [
        'field_hs_postcard_title' => 'Horizontal postcard',
        'field_hs_postcard_body' => $this->html($lorem),
        'field_hs_postcard_image' => $this->media(1),
        'field_hs_postcard_link' => ['uri' => 'internal:/', 'title' => 'Visit'],
        'field_hs_postcard_layout' => 'horizontal',
        'field_hs_postcard_alignment' => 'left',
      ]),
      $this->paragraph('hs_collection', [
        'field_title' => 'Featured programs',
        'field_title_settings' => 'collection_title_visible',
        'field_hs_collection_per_row' => 3,
        'field_raised_cards' => TRUE,
        'field_hs_collection_items' => $postcards,
        'field_hs_collection_background' => 'bg-none',
        'field_hs_collection_bg_width' => 'limited-width',
      ]),
      $this->paragraph('hs_accordion', [
        'field_hs_accordion_summary' => 'Frequently asked question',
        'field_hs_accordion_description' => $this->html('<p>Accordions hold content that is hidden until opened.</p>'),
        'field_hs_accordion_style' => 'default',
        'field_summary_heading_level' => 'h2',
        'field_hs_accord_expcol' => FALSE,
      ]),
      $this->paragraph('hs_callout_box', [
        'field_hs_callout_box_body' => $this->html('<p><strong>Callout:</strong> Applications close January 15.</p>'),
        'field_hs_callout_align' => 'right',
        'field_hs_callout_background' => 'light',
      ]),
      $this->paragraph('hs_spotlight', [
        'field_hs_spotlight_title' => 'Spotlight on research',
        'field_hs_spotlight_body' => $this->html($lorem),
        'field_hs_spotlight_image' => $this->media(2),
        'field_hs_spotlight_link' => ['uri' => 'internal:/', 'title' => 'Explore research'],
        'field_hs_spotlight_media_align' => 'image-left',
        'field_hs_spotlight_style' => 'framed',
        'field_hs_spotlight_background' => 'hb-spotlight--background-default',
        'field_hs_spotlight_image_height' => 'tall',
      ]),
      $this->paragraph('hs_testimonial', [
        'field_hs_testimonial_quote' => 'Studying here changed how I think about the world.',
        'field_hs_testimonial_name' => 'Jordan Lee',
        'field_hs_testimonial_position' => 'Class of 2026',
        'field_hs_testimonial_image' => $this->media(0),
        'field_hs_testimonial_link' => ['uri' => 'internal:/', 'title' => 'Read the story'],
        'field_hs_testimonial_align' => 'quote-top',
      ]),
      $this->paragraph('hs_clr_bnd', [
        'field_hs_clr_bnd_ttl' => 'Join us this fall',
        'field_hs_clr_bnd_txt' => 'Color bands separate sections and highlight calls to action.',
        'field_hs_clr_bnd_lnk' => ['uri' => 'internal:/', 'title' => 'Get started'],
        'field_hs_clr_bnd_bg' => 'cardinal',
        'field_hs_clr_bnd_width' => 'limited-width',
      ]),
      $this->paragraph('hs_timeline', [
        'field_hs_time_title' => 'Our history',
        'field_hs_timeline' => $timeline_items,
        'field_hs_field_add_expand_collap' => TRUE,
      ]),
    ];

    return $this->saveNode('hs_basic_page', 'Canvas demo: legacy flexible page', [
      'field_hs_page_hero' => [$hero],
      'field_hs_page_components' => $components,
    ]);
  }

  /**
   * Builds a short Flexible Page with only text and a banner.
   */
  protected function createSimpleFlexiblePage(): NodeInterface {
    $banner = $this->paragraph('hs_banner', [
      'field_hs_banner_image' => $this->media(1),
      'field_hs_banner_image_height' => 'short',
    ]);
    return $this->saveNode('hs_basic_page', 'Canvas demo: simple flexible page', [
      'field_hs_page_hero' => [$banner],
      'field_hs_page_components' => [
        $this->paragraph('hs_text_area', [
          'field_hs_text_area' => $this->html('<p>A minimal page with a banner and one text area.</p>'),
        ]),
      ],
    ]);
  }

  /**
   * Builds a demo event.
   */
  protected function createEvent(int $i): NodeInterface {
    $start = strtotime("2027-01-1$i 17:00:00 America/Los_Angeles");
    return $this->saveNode('hs_event', "Canvas demo event $i", [
      'body' => [
        'value' => "<p>Join us for the number $i lecture in the Canvas prototype series. Light refreshments will be served.</p>",
        'summary' => "Lecture $i in the Canvas prototype series.",
        'format' => 'basic_html',
      ],
      'field_hs_event_date' => [
        'value' => $start,
        'end_value' => $start + 5400,
        'duration' => 90,
        'timezone' => 'America/Los_Angeles',
      ],
      'field_hs_event_location' => 'Building 160, Room 124',
      'field_hs_event_image' => $this->media($i),
      'field_hs_event_registration' => ['uri' => 'https://www.stanford.edu', 'title' => 'Register'],
      'field_hs_event_admission' => $this->html('<p>Free and open to the public.</p>'),
      'field_hs_event_sponsor' => 'Department of Humanities',
    ]);
  }

  /**
   * Builds a demo news item.
   */
  protected function createNews(int $i): NodeInterface {
    return $this->saveNode('hs_news', "Canvas demo news $i", [
      'body' => [
        'value' => "<p>Story $i: faculty announce a new initiative exploring how page builders change publishing.</p><p>Second paragraph of the article.</p>",
        'summary' => "Story $i summary.",
        'format' => 'basic_html',
      ],
      'field_hs_news_date' => "2026-12-1$i",
      'field_hs_news_image' => $this->media($i + 1),
      'field_news_byline' => 'H&S Communications',
    ]);
  }

  /**
   * Creates and saves a published node.
   */
  protected function saveNode(string $bundle, string $title, array $values): NodeInterface {
    /** @var \Drupal\node\NodeInterface $node */
    $node = $this->entityTypeManager->getStorage('node')->create([
      'type' => $bundle,
      'title' => $title,
      'status' => 1,
      'uid' => 1,
    ] + $values);
    $node->save();
    return $node;
  }

}
