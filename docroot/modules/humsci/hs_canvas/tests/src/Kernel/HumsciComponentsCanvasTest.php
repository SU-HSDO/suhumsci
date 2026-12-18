<?php

namespace Drupal\Tests\hs_canvas\Kernel;

use Drupal\canvas\ComponentMetadataRequirementsChecker;
use Drupal\canvas\ComponentSource\ComponentSourceManager;
use Drupal\canvas\Entity\Component;
use Drupal\Core\Extension\ThemeInstallerInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks that the humsci_basic SDCs stay usable in Drupal Canvas.
 *
 * Canvas silently drops components whose metadata it cannot handle, so a
 * schema typo would only show up as a component missing from the library.
 */
#[Group('hs_canvas')]
#[RunTestsInSeparateProcesses]
class HumsciComponentsCanvasTest extends KernelTestBase {

  /**
   * Components editors place in Canvas.
   */
  const EDITOR_COMPONENTS = [
    'accordion', 'banner', 'button', 'callout-box', 'card', 'collection',
    'color-band', 'gradient-hero', 'heading', 'hero', 'image', 'labeled-value',
    'page-layout-image', 'page-section', 'page-wrapper', 'spotlight',
    'testimonial', 'text', 'timeline', 'timeline-item',
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'canvas',
    'block',
    'editor',
    'ckeditor5',
    'filter',
    'text',
    'datetime',
    'file',
    'image',
    'link',
    'media',
    'media_library',
    'options',
    'path',
    'path_alias',
    'views',
    // humsci_basic theme dependencies.
    'layout_discovery',
    'dashboard',
    'hs_layouts',
    'fontawesome',
    'components',
  ];

  /**
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $this->container->get(ThemeInstallerInterface::class)->install(['humsci_basic']);
    $this->config('system.theme')->set('default', 'humsci_basic')->save();
    $this->installConfig(['canvas']);
  }

  /**
   * Every editor component meets Canvas' metadata requirements.
   */
  public function testComponentsMeetCanvasRequirements(): void {
    $manager = $this->container->get('plugin.manager.sdc');
    foreach (self::EDITOR_COMPONENTS as $name) {
      $component = $manager->createInstance("humsci_basic:$name");
      try {
        ComponentMetadataRequirementsChecker::check("humsci_basic:$name", $component->metadata, []);
      }
      catch (\Exception $e) {
        $this->fail("humsci_basic:$name does not meet Canvas requirements: " . $e->getMessage());
      }
      $this->assertNotEmpty($component->metadata->group, "humsci_basic:$name has a Canvas category.");
    }
  }

  /**
   * Canvas creates an enabled Component entity for each editor component.
   */
  public function testCanvasComponentEntities(): void {
    $this->container->get(ComponentSourceManager::class)->generateComponents();
    foreach (self::EDITOR_COMPONENTS as $name) {
      $entity = Component::load("sdc.humsci_basic.$name");
      $this->assertNotNull($entity, "Canvas generated a component for humsci_basic:$name.");
      $this->assertTrue($entity->status(), "humsci_basic:$name is enabled in Canvas.");
    }
  }

  /**
   * Internal pattern and helper components are never offered to editors.
   */
  public function testInternalComponentsAreHidden(): void {
    $this->container->get(ComponentSourceManager::class)->generateComponents();
    $internal = array_filter(
      array_keys($this->container->get('plugin.manager.sdc')->getDefinitions()),
      fn (string $id) => $id === 'humsci_basic:media-image' || str_starts_with($id, 'humsci_basic:pattern-'),
    );
    $this->assertNotEmpty($internal);
    foreach ($internal as $id) {
      $entity = Component::load('sdc.' . str_replace(':', '.', $id));
      $this->assertTrue($entity === NULL || !$entity->status(), "$id is not offered in Canvas.");
    }
  }

}
