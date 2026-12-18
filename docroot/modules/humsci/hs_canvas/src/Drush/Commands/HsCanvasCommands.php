<?php

namespace Drupal\hs_canvas\Drush\Commands;

use Drupal\canvas\ComponentIncompatibilityReasonRepository;
use Drupal\canvas\Entity\Component;
use Drupal\canvas\Entity\ContentTemplate;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\hs_canvas\ContentTemplateBuilder;
use Drupal\hs_canvas\Hook\HsCanvasHooks;
use Drupal\hs_canvas\LegacyContentGenerator;
use Drupal\hs_canvas\Migration\ParagraphToCanvasMigrator;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for the HSD8-2072 Canvas prototype.
 */
final class HsCanvasCommands extends DrushCommands {

  use AutowireTrait;

  public function __construct(
    protected LegacyContentGenerator $legacyContentGenerator,
    protected ContentTemplateBuilder $contentTemplateBuilder,
    protected ParagraphToCanvasMigrator $migrator,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ComponentIncompatibilityReasonRepository $reasons,
  ) {
    parent::__construct();
  }

  /**
   * Generates Paragraphs-built demo content to migrate into Canvas.
   */
  #[CLI\Command(name: 'hs-canvas:generate-legacy', aliases: ['hscg'])]
  #[CLI\Usage(name: 'drush hs-canvas:generate-legacy', description: 'Create demo Flexible Pages, events and news built with Paragraphs.')]
  public function generateLegacy(): void {
    foreach ($this->legacyContentGenerator->generate() as $key => $node) {
      $this->logger()->success(sprintf('%s: node/%s (%s)', $key, $node->id(), $node->label()));
    }
  }

  /**
   * Builds the Flexible Page, Event and News Canvas content templates.
   */
  #[CLI\Command(name: 'hs-canvas:templates', aliases: ['hsct'])]
  #[CLI\Usage(name: 'drush hs-canvas:templates', description: 'Create or rebuild the Canvas content templates and exposed slot fields.')]
  public function templates(): void {
    foreach ($this->contentTemplateBuilder->buildAll() as $id) {
      $this->logger()->success("Saved content template $id.");
    }
  }

  /**
   * Converts Flexible Page paragraphs into Canvas exposed slot content.
   */
  #[CLI\Command(name: 'hs-canvas:migrate', aliases: ['hscm'])]
  #[CLI\Argument(name: 'nids', description: 'Comma-separated node IDs. Defaults to every Flexible Page.')]
  #[CLI\Option(name: 'dry-run', description: 'Validate the conversion without saving.')]
  #[CLI\Usage(name: 'drush hs-canvas:migrate --dry-run', description: 'Check every Flexible Page converts cleanly.')]
  public function migrate(string $nids = '', array $options = ['dry-run' => FALSE]): void {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $nids ? explode(',', $nids) : $storage->getQuery()->accessCheck(FALSE)->condition('type', 'hs_basic_page')->execute();
    $failed = 0;
    foreach ($storage->loadMultiple($ids) as $node) {
      try {
        $result = $this->migrator->migrate($node, !$options['dry-run']);
      }
      catch (\RuntimeException $e) {
        $failed++;
        $this->logger()->error($e->getMessage());
        continue;
      }
      $skipped = $result['skipped'] ? ' Skipped: ' . http_build_query($result['skipped'], '', ', ') : '';
      $this->logger()->success(sprintf('node/%s "%s": %d components.%s', $node->id(), $node->label(), $result['migrated'], $skipped));
    }
    if ($failed) {
      $this->logger()->warning("$failed node(s) failed validation and were not migrated.");
    }
  }

  /**
   * Sets up the full demo: legacy content, then migrates it into Canvas.
   *
   * Templates and slot fields come from config, so run `drush ci` first on a
   * site that does not have them yet.
   */
  #[CLI\Command(name: 'hs-canvas:demo')]
  #[CLI\Usage(name: 'drush hs-canvas:demo', description: 'Create demo content with Paragraphs and migrate it to Canvas.')]
  public function demo(): void {
    if (!$this->entityTypeManager->getStorage('content_template')->load('node.hs_basic_page.full')) {
      $this->contentTemplateBuilder->buildAll();
      $this->logger()->notice('Content templates were missing and have been built.');
    }
    foreach ($this->legacyContentGenerator->generate() as $key => $node) {
      $line = sprintf('%s: node/%s (%s)', $key, $node->id(), $node->label());
      if ($node->bundle() === 'hs_basic_page') {
        $result = $this->migrator->migrate($node);
        $line .= sprintf(', migrated %d components', $result['migrated']);
      }
      $this->logger()->success($line);
    }
  }

  /**
   * Turns the Canvas content templates on or off, to compare with legacy.
   *
   * `drush cset` does not work for this: it reports success, but the template
   * status does not change.
   */
  #[CLI\Command(name: 'hs-canvas:template-status')]
  #[CLI\Argument(name: 'status', description: 'on or off.')]
  #[CLI\Usage(name: 'drush hs-canvas:template-status off', description: 'Show Flexible Pages, Events and News with their legacy displays.')]
  public function templateStatus(string $status): void {
    if (!in_array($status, ['on', 'off'], TRUE)) {
      throw new \InvalidArgumentException('Status must be "on" or "off".');
    }
    foreach (ContentTemplate::loadMultiple() as $template) {
      $template->setStatus($status === 'on')->save();
      $this->logger()->success(sprintf('%s: %s', $template->id(), $status));
    }
  }

  /**
   * Matches Canvas block components to the editor allowlist.
   */
  #[CLI\Command(name: 'hs-canvas:curate-library')]
  #[CLI\Usage(name: 'drush hs-canvas:curate-library', description: 'Hide Devel, dashboard and reporting blocks from the Canvas library.')]
  public function curateLibrary(): void {
    $changed = ['enabled' => 0, 'disabled' => 0];
    // Canvas records why it disabled a component (failed requirements, or a
    // site owner's choice). Never re-enable those.
    $reasons = $this->reasons->getReasons()['block'] ?? [];
    foreach (Component::loadMultiple() as $component) {
      if (!str_starts_with($component->id(), 'block.')) {
        continue;
      }
      $allowed = HsCanvasHooks::blockComponentAllowed($component->id()) && empty($reasons[$component->id()]);
      if ($component->status() !== $allowed) {
        $allowed ? $component->enable() : $component->disable();
        $component->save();
        $changed[$allowed ? 'enabled' : 'disabled']++;
      }
    }
    $this->logger()->success(sprintf('Enabled %d and disabled %d block components.', $changed['enabled'], $changed['disabled']));
  }

}
