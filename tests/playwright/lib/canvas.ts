import { expect, type Locator, type Page } from '@playwright/test';

/**
 * Small subset of the page-object helpers in Canvas' own Playwright suite
 * (docroot/modules/contrib/canvas/tests/src/Playwright/objects), trimmed to
 * what these tests need.
 */
export class CanvasEditor {
  constructor(readonly page: Page) {}

  async open(nid: number): Promise<void> {
    await this.page.goto(`/canvas/editor/node/${nid}`);
    await this.waitForFrame();
  }

  async waitForFrame(): Promise<void> {
    await expect(this.page.getByTestId('canvas-topbar')).toBeAttached();
    await expect(this.page.locator('.canvasEditorFrameScalingContainer')).toHaveCSS('opacity', '1');
    await expect(this.page.locator('[data-test-canvas-content-initialized="true"][data-canvas-swap-active="true"]')).toBeAttached();
  }

  preview() {
    return this.page.locator('[data-testid="canvas-editor-frame-scaling"] iframe[data-test-canvas-content-initialized="true"][data-canvas-swap-active="true"]').contentFrame();
  }

  async openLibrary(): Promise<void> {
    const heading = this.page.getByRole('heading', { name: 'Library' });
    if (!(await heading.isVisible())) {
      await this.page.getByTestId('canvas-side-menu').getByLabel('Library').click();
      await expect(this.page.getByTestId('canvas-components-library-loading')).toBeHidden();
      await expect(heading).toBeVisible();
    }
    await this.page.getByTestId('canvas-library-components-tab-select').click();
  }

  libraryItem(componentId: string): Locator {
    return this.page.getByTestId('canvas-primary-panel').locator(`[data-canvas-type="component"][data-canvas-component-id="${componentId}"]`);
  }

  /**
   * Drags a library component onto an empty exposed slot.
   */
  async dropIntoEmptySlot(componentId: string, slotLabelSlug: string): Promise<void> {
    const saved = this.page.waitForResponse((r) => r.url().includes('/canvas/api/v0/layout/node/') && r.request().method() === 'POST' && r.status() === 200);
    const source = this.libraryItem(componentId);
    const target = this.page.locator(`[data-testid="canvas-empty-region-drop-zone-${slotLabelSlug}"]`);
    await source.hover({ force: true });
    await this.page.mouse.down();
    await target.hover({ force: true });
    await target.hover({ force: true });
    await this.page.mouse.up();
    await saved;
  }

  /**
   * Fills a plain text prop in the component instance form.
   */
  async editTextProp(prop: string, value: string): Promise<void> {
    const saved = this.page.waitForResponse((r) => r.url().includes('/canvas/api/v0/layout/node/') && r.request().method() === 'PATCH' && r.status() === 200);
    const field = this.page.locator(`[data-testid="canvas-contextual-panel"] [data-drupal-selector="component-instance-form"] .field--name-${prop.replaceAll('_', '-')}`);
    await field.locator('input').first().fill(value);
    await field.locator('label').first().click();
    await saved;
  }

  async publishAll(): Promise<void> {
    await this.page.getByRole('button', { name: /Review \d+ changes?/ }).click();
    await expect(async () => {
      await this.page.getByLabel('Select all changes', { exact: true }).click();
      await this.page.getByRole('button', { name: /Publish \d+ selected?/ }).click();
      await expect(this.page.getByText('All changes published!')).toBeVisible();
    }).toPass({ intervals: [1_000, 2_000, 10_000], timeout: 60_000 });
  }
}
