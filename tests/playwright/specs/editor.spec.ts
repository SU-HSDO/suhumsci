import { expect, test } from '@playwright/test';
import { CanvasEditor } from '../lib/canvas';
import { createNode, deleteNodes, php } from '../lib/drupal';

/**
 * Editing exposed slots in the Canvas editor. Each test creates its own node.
 */
test.describe('Canvas editor', () => {
  const created: number[] = [];
  test.afterAll(() => deleteNodes(created));

  test('library lists the HumSci SDC components', async ({ page }) => {
    const nid = createNode('hs_basic_page', 'Playwright library check');
    created.push(nid);
    const canvas = new CanvasEditor(page);
    await canvas.open(nid);
    await canvas.openLibrary();
    for (const id of ['text', 'card', 'accordion', 'collection', 'spotlight', 'testimonial', 'color-band', 'hero', 'timeline']) {
      await expect(canvas.libraryItem(`sdc.humsci_basic.${id}`)).toBeAttached();
    }
    // The internal image helper is noUi and must not be offered to editors.
    await expect(canvas.libraryItem('sdc.humsci_basic.media-image')).toHaveCount(0);
  });

  test('builds and publishes a Flexible Page in the Page content slot', async ({ page }) => {
    const nid = createNode('hs_basic_page', 'Playwright flexible page');
    created.push(nid);
    const canvas = new CanvasEditor(page);
    await canvas.open(nid);

    // The template renders the title; only the exposed slots are editable.
    await expect(canvas.preview().locator('h1')).toHaveText('Playwright flexible page');

    await canvas.openLibrary();
    await canvas.dropIntoEmptySlot('sdc.humsci_basic.color-band', 'page-content');
    await canvas.editTextProp('title', 'Built in Canvas');
    await expect(canvas.preview().locator('.hb-color-band--title')).toHaveText('Built in Canvas');
    await canvas.publishAll();

    // Published content is stored in the node's exposed slot field...
    expect(php(`echo json_encode(\\Drupal\\node\\Entity\\Node::load(${nid})->get('canvas_slot_content')->getValue()[0]['component_id'] ?? '');`)).toContain('sdc.humsci_basic.color-band');

    // ...and rendered on the front end for anonymous visitors.
    await page.context().clearCookies();
    await page.goto(`/node/${nid}`);
    await expect(page.locator('main .hb-color-band--title')).toHaveText('Built in Canvas');
  });

  test('adds a section below the Event template in Additional content', async ({ page }) => {
    const nid = createNode('hs_event', 'Playwright event', "'field_hs_event_location' => 'Margaret Jacks Hall'");
    created.push(nid);
    const canvas = new CanvasEditor(page);
    await canvas.open(nid);

    // Template fields render read-only in the preview.
    await expect(canvas.preview().locator('.hb-highlighted-label').filter({ hasText: 'Location' })).toContainText('Margaret Jacks Hall');

    await canvas.openLibrary();
    await canvas.dropIntoEmptySlot('sdc.humsci_basic.callout-box', 'additional-content');
    await expect(canvas.preview().locator('.hb-callout-box')).toBeVisible();
    await canvas.publishAll();

    await page.context().clearCookies();
    await page.goto(`/node/${nid}`);
    await expect(page.locator('main .hb-callout-box')).toContainText('Applications close January 15');
    await expect(page.locator('main .hb-highlighted-label').filter({ hasText: 'Location' })).toContainText('Margaret Jacks Hall');
  });
});
