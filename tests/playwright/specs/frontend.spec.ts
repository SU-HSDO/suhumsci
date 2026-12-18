import { expect, test } from '@playwright/test';
import { nodeIdByTitle } from '../lib/drupal';

/**
 * Front-end rendering of content migrated from Paragraphs and of the Event and
 * News content templates. Requires `drush hs-canvas:demo`.
 */
test.describe('Canvas front end', () => {
  test.use({ storageState: { cookies: [], origins: [] } });

  const visit = async (page, title: string) => {
    const nid = nodeIdByTitle(title);
    test.skip(!nid, `"${title}" is missing; run drush hs-canvas:demo first.`);
    await page.goto(`/node/${nid}`);
  };

  test('migrated Flexible Page renders through Canvas, not Paragraphs', async ({ page }) => {
    await visit(page, 'Canvas demo: legacy flexible page');
    const main = page.locator('main');

    // Canvas renders the content template, so the Paragraphs field wrapper and
    // Layout Builder blocks are gone.
    await expect(main.locator('.field-hs-page-components')).toHaveCount(0);
    await expect(main.locator('.block-layout-builder')).toHaveCount(0);

    await expect(main.locator('.hb-hero-overlay')).toContainText('Legacy hero image');
    await expect(main.locator('h1')).toHaveText('Canvas demo: legacy flexible page');
    await expect(main.getByRole('heading', { name: 'About this page' })).toBeVisible();
    await expect(main.locator('.hb-card--horizontal')).toContainText('Horizontal postcard');
    await expect(main.locator('.paragraph--type--hs-collection .item-per-row--3 .hb-vertical-card')).toHaveCount(3);
    await expect(main.locator('details.hs-accordion summary')).toContainText('Frequently asked question');
    await expect(main.locator('.hb-callout-box--align-right')).toContainText('Applications close');
    await expect(main.locator('.hb-spotlight--image-left .hb-spotlight__title')).toHaveText('Spotlight on research');
    await expect(main.locator('.hb-testimonial__name')).toHaveText('Jordan Lee');
    await expect(main.locator('.hb-color-band--cardinal')).toContainText('Join us this fall');
    await expect(main.locator('.hb-timeline-item')).toHaveCount(3);
  });

  test('migrated rich text keeps headings and links from basic_html', async ({ page }) => {
    await visit(page, 'Canvas demo: legacy flexible page');
    const text = page.locator('.field-hs-text-area').first();
    await expect(text.locator('h2')).toHaveText('About this page');
    await expect(text.locator('a', { hasText: 'disciplines' })).toHaveAttribute('href', '/');
    await expect(text.locator('li')).toHaveCount(2);
  });

  test('migrated images load through Canvas responsive image styles', async ({ page }) => {
    await visit(page, 'Canvas demo: legacy flexible page');
    const images = page.locator('main img');
    await expect(images.first()).toBeVisible();
    for (const img of await images.all()) {
      await img.scrollIntoViewIfNeeded();
      await expect(img).toHaveAttribute('srcset', /canvas_parametrized_width/);
      await expect.poll(() => img.evaluate((el: HTMLImageElement) => el.complete && el.naturalWidth > 0)).toBe(true);
    }
  });

  test('Event template renders structured fields', async ({ page }) => {
    await visit(page, 'Canvas demo event 1');
    const main = page.locator('main');
    await expect(main.locator('h1')).toHaveText('Canvas demo event 1');
    const labels = main.locator('.hb-highlighted-label');
    await expect(labels.filter({ hasText: 'Date' })).toContainText('January 11th 2027, 5:00 - 6:30pm');
    await expect(labels.filter({ hasText: 'Location' })).toContainText('Building 160, Room 124');
    await expect(labels.filter({ hasText: 'Event Sponsor' })).toContainText('Department of Humanities');
    await expect(main.getByRole('link', { name: 'Register' })).toHaveAttribute('href', 'https://www.stanford.edu');
    await expect(main.locator('.hb-three-column-w-image__main-top-image img')).toBeVisible();
    await expect(main.locator('.hb-three-column-w-image__main-body')).toContainText('Canvas prototype series');
  });

  test('News template renders structured fields', async ({ page }) => {
    await visit(page, 'Canvas demo news 1');
    const main = page.locator('main');
    await expect(main.locator('h1')).toHaveText('Canvas demo news 1');
    await expect(main.locator('.hb-highlighted-label').filter({ hasText: 'Published' })).toContainText('December 11, 2026');
    await expect(main.locator('.hb-highlighted-label').filter({ hasText: 'By' })).toContainText('H&S Communications');
    await expect(main.locator('.hb-three-column-w-image__main-body')).toContainText('Second paragraph of the article.');
  });
});
