/**
 * The capture sequence, identical for the reference and the test side:
 *
 * navigate -> determinism layer -> waitFor -> actions -> hide/mask/remove
 * -> custom script -> settle -> screenshot
 *
 * The determinism layer only makes rendering repeatable (animations, lazy
 * images, carousels, fonts). It hides nothing that is page content: a
 * difference in content is a bug or a content-parity problem and should show
 * up as a diff. Per-page hide/mask/remove, each with a reason, live in the
 * scenario files.
 */
import { pathToFileURL } from 'node:url';
import { join } from 'node:path';
import type { Page, Request } from '@playwright/test';
import type { Box } from './compare.ts';
import type { Scenario } from './schema.ts';
import { VRT_ROOT } from './env.ts';

/**
 * CSS applied to every page. Each rule names the noise it removes; see the
 * determinism findings in docs/VisualRegressionTesting.md.
 */
const DETERMINISM_CSS = `
  *, *::before, *::after {
    animation-duration: 0s !important;
    animation-delay: 0s !important;
    animation-iteration-count: 1 !important;
    transition: none !important;
    caret-color: transparent !important;
    scroll-behavior: auto !important;
  }
  /* Shown or hidden 100 ms after a scroll, so it appears on one side only. */
  .hs-back-to-top { visibility: hidden !important; }
`;

/**
 * Runs before any page script. A seeded Math.random makes client-side random
 * choices match on both sides. The clock is deliberately left alone: a date
 * that differs between environments is content.
 */
export function initScript(): void {
  let seed = 1;
  Math.random = () => {
    seed = (seed * 16807) % 2147483647;
    return (seed - 1) / 2147483646;
  };
}

async function freezeMedia(page: Page): Promise<void> {
  await page.evaluate(() => {
    // Swiper: stop autoplay and show the first slide.
    document.querySelectorAll<HTMLElement & { swiper?: any }>('.swiper, .swiper-container').forEach((element) => {
      const swiper = element.swiper;
      if (swiper) {
        swiper.autoplay?.stop?.();
        swiper.params.speed = 0;
        if (swiper.params.loop) {
          swiper.slideToLoop?.(0, 0, false);
        }
        else {
          swiper.slideTo?.(0, 0, false);
        }
        // autoHeight follows the slide's height when it last measured, which
        // can be before its images and fonts arrived.
        swiper.update?.();
        swiper.updateAutoHeight?.(0);
      }
    });
    // Slick, if any page still uses it.
    const jq = (window as any).jQuery;
    if (jq?.fn?.slick) {
      jq('.slick-initialized').slick('slickPause').slick('slickGoTo', 0, true);
    }
    document.querySelectorAll('video').forEach((video) => {
      video.pause();
      video.currentTime = 0;
    });
  });
}

/**
 * Loads every lazy image by scrolling the page through, then waits for each
 * to decode. Images stay lazy: Drupal's lazy images use sizes="auto", which
 * picks a srcset candidate from the laid-out width; forcing them eager makes
 * the browser pick by timing, so the two sides can get different files.
 */
async function loadImages(page: Page): Promise<void> {
  await page.evaluate(async () => {
    const step = Math.max(200, window.innerHeight / 2);
    // Stay at each position until the images in view have loaded: Chrome
    // abandons a lazy image's request when it scrolls away too quickly, and
    // doesn't request it again.
    const inView = () => [...document.images].filter((image) => {
      const rect = image.getBoundingClientRect();
      return rect.width > 0 && rect.bottom > -window.innerHeight && rect.top < window.innerHeight * 2;
    });
    for (let y = 0; y < document.documentElement.scrollHeight; y += step) {
      window.scrollTo(0, y);
      await new Promise((done) => requestAnimationFrame(() => setTimeout(done, 50)));
      const until = Date.now() + 5000;
      while (Date.now() < until && inView().some((image) => !image.complete)) {
        await new Promise((done) => setTimeout(done, 100));
      }
    }
    window.scrollTo(0, 0);
    // Scrolls only the window. scrollIntoView() would also scroll
    // overflow: hidden ancestors, such as a slider, sideways.
    const centre = (element: Element) => {
      const rect = element.getBoundingClientRect();
      window.scrollTo(0, rect.top + window.scrollY - window.innerHeight / 2);
    };
    // Decode synchronously: with the default async decoding, Chrome can leave
    // a loaded image far from the viewport unpainted in a full-page
    // screenshot. (Idea from the fourkitchens/bcj BackstopJS helper.)
    document.querySelectorAll('img').forEach((image) => {
      image.decoding = 'sync';
    });
    const loaded = (image: HTMLImageElement) => {
      if (image.complete) {
        return image.decode().catch(() => undefined);
      }
      return new Promise((done) => {
        image.addEventListener('load', done, { once: true });
        image.addEventListener('error', done, { once: true });
        setTimeout(done, 10000);
      });
    };
    await Promise.all([...document.images].map(loaded));
    // A lazy image the quick scroll passed without starting (seen on slow
    // environments) still has no pixels. Bring each into view and wait for it.
    const deadline = Date.now() + 20000;
    for (const image of [...document.images]) {
      if (Date.now() < deadline && image.naturalWidth === 0 && (image.currentSrc || image.src || image.srcset) && image.getClientRects().length) {
        centre(image);
        await new Promise((done) => {
          image.addEventListener('load', done, { once: true });
          image.addEventListener('error', done, { once: true });
          setTimeout(done, Math.max(0, Math.min(10000, deadline - Date.now())));
        });
      }
    }
    window.scrollTo(0, 0);
    // Stage File Proxy fetches each file from production on first request,
    // and a first request sometimes fails. Retry broken images a few times,
    // so a missing image means the file is really missing.
    for (let attempt = 0; attempt < 3; attempt++) {
      const broken = [...document.images].filter((image) => image.complete && image.naturalWidth === 0 && (image.currentSrc || image.src));
      if (broken.length === 0) {
        break;
      }
      await new Promise((done) => setTimeout(done, 1000 * (attempt + 1)));
      // One at a time, in view: a lazy copy out of view would never load.
      for (const image of broken) {
        // On stage, an image style address Stage File Proxy first answered
        // can keep redirecting to itself after the file exists, until the
        // browser gives up. The last try asks for the same file at a new
        // address; a file that's really missing still fails.
        if (attempt === 2) {
          const { pathname, search } = new URL(image.currentSrc || image.src);
          const url = pathname + search;
          const busted = `${url}${search ? '&' : '?'}vrt-retry=1`;
          for (const element of [image, ...(image.parentElement?.tagName === 'PICTURE' ? image.parentElement.querySelectorAll('source') : [])]) {
            for (const attribute of ['src', 'srcset']) {
              const value = element.getAttribute(attribute);
              if (value?.includes(url)) {
                element.setAttribute(attribute, value.split(url).join(busted));
              }
            }
          }
        }
        const fresh = image.cloneNode(true) as HTMLImageElement;
        image.replaceWith(fresh);
        centre(fresh);
        await new Promise((done) => {
          fresh.addEventListener('load', done, { once: true });
          fresh.addEventListener('error', done, { once: true });
          setTimeout(done, 10000);
        });
      }
      window.scrollTo(0, 0);
    }
  });
}

/**
 * Waits until the page stops changing: no DOM mutations (scripts still
 * attaching, such as Drupal behaviors and the admin toolbar) and the page
 * height and the sizes of elements scripts resize (sliders, equal-height
 * grids) unchanged, for half a second in a row. A fixed delay would be too
 * short on a slow run and wasted on a fast one.
 */
async function settle(page: Page): Promise<void> {
  await page.evaluate(async () => {
    let mutations = 0;
    const observer = new MutationObserver((records) => {
      mutations += records.length;
    });
    observer.observe(document.documentElement, { subtree: true, childList: true, attributes: true, characterData: true });
    const signature = () => {
      const parts = [document.documentElement.scrollHeight, document.documentElement.scrollWidth];
      document.querySelectorAll<HTMLElement>('[style*="height"], .swiper, img').forEach((element) => {
        parts.push(element.offsetHeight, element.offsetWidth);
      });
      return parts.join(',');
    };
    let last = '';
    let stable = 0;
    const deadline = Date.now() + 10000;
    while (stable < 5 && Date.now() < deadline) {
      mutations = 0;
      await new Promise((done) => setTimeout(done, 100));
      const current = signature();
      // A font that starts loading late (text revealed by a script) re-wraps text.
      stable = current === last && mutations === 0 && document.fonts.status === 'loaded' ? stable + 1 : 0;
      last = current;
    }
    observer.disconnect();
  });
}

async function networkIdle(page: Page): Promise<void> {
  await page.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => undefined);
}

async function runAction(page: Page, action: Record<string, any>): Promise<void> {
  const [key] = Object.keys(action);
  const arg = action[key];
  switch (key) {
    // Actions use the first visible match, and fail in 15 s rather than
    // using up the whole test's time.
    case 'click':
      await page.locator(arg).filter({ visible: true }).first().click({ timeout: 15000 });
      break;
    case 'hover':
      await page.locator(arg).filter({ visible: true }).first().hover({ timeout: 15000 });
      break;
    case 'scrollTo':
      await page.locator(arg).first().scrollIntoViewIfNeeded({ timeout: 15000 });
      break;
    case 'waitFor':
      await page.locator(arg).first().waitFor({ timeout: 15000 });
      break;
    case 'press':
      await page.keyboard.press(arg);
      break;
    case 'delay':
      await page.waitForTimeout(arg);
      break;
    case 'swapClass':
      await page.locator(arg.selector).evaluateAll((elements, swap) => {
        elements.forEach((element) => {
          element.classList.remove(swap.remove);
          element.classList.add(swap.add);
        });
      }, arg);
      break;
  }
}

/** Retries a step when a client-side redirect or reload replaces the page under it. */
async function afterNavigations<T>(page: Page, step: () => Promise<T>): Promise<T> {
  for (let attempt = 1; ; attempt++) {
    try {
      return await step();
    }
    catch (error) {
      if (attempt >= 3 || !/Execution context was destroyed|navigation/i.test((error as Error).message)) {
        throw error;
      }
      await page.waitForLoadState('load');
    }
  }
}

/**
 * A capture whose page didn't load properly. The screenshot would show a
 * broken page rather than the page, so the caller retakes it.
 */
export class IncompleteCapture extends Error {}

/**
 * Throws IncompleteCapture when the server refused or failed requests the
 * page needs: Tugboat rate-limits previews (429) under parallel load, and a
 * page captured without its CSS or JavaScript isn't a screenshot of the page.
 */
function watchRequests(page: Page, url: string): () => Promise<void> {
  const host = new URL(url).hostname;
  const failures: string[] = [];
  page.on('response', (response) => {
    const status = response.status();
    if ((status === 429 || status >= 500) && new URL(response.url()).hostname === host && response.request().resourceType() !== 'document') {
      failures.push(`${status} ${response.url()}`);
    }
  });
  page.on('requestfailed', (request) => {
    const error = request.failure()?.errorText ?? '';
    // Stylesheets and fonts shape the page wherever they're hosted (Google
    // Fonts, www-media.stanford.edu). Only the site's own scripts count: a
    // blocked analytics script changes nothing visible.
    const type = request.resourceType();
    const sameHost = new URL(request.url()).hostname === host;
    // A browser block (ERR_BLOCKED_BY_ORB for a cross-site stylesheet in a
    // Smartsheet form) happens on every load, for visitors too: it's the page.
    if (!/ERR_ABORTED|ERR_BLOCKED_BY_/.test(error) && (['stylesheet', 'font'].includes(type) || (sameHost && type === 'script'))) {
      failures.push(`${error} ${request.url()}`);
    }
  });
  return async () => {
    // A font that failed leaves text in a fallback font, which re-wraps it.
    const fonts = await page.evaluate(() => [...document.fonts].filter((font) => font.status === 'error').map((font) => font.family));
    failures.push(...fonts.map((family) => `font ${family} failed to load`));
    if (failures.length) {
      throw new IncompleteCapture(`${failures.length} request(s) failed while loading ${url}, e.g. ${failures[0]}`);
    }
  };
}

/**
 * Returns a wait for the image requests still in flight. An image still
 * downloading is blank in the screenshot, and stage can take longer than
 * loadImages() waits to generate an image style the first time. Lazy images
 * never requested, such as those in hidden slides, don't count.
 */
function watchImages(page: Page): () => Promise<void> {
  const pending = new Set<Request>();
  page.on('request', (request) => {
    if (request.resourceType() === 'image') {
      pending.add(request);
    }
  });
  const done = (request: Request) => pending.delete(request);
  page.on('requestfinished', done);
  page.on('requestfailed', done);
  return async () => {
    const until = Date.now() + 20000;
    while (pending.size && Date.now() < until) {
      await page.waitForTimeout(250);
    }
    if (pending.size) {
      throw new IncompleteCapture(`${pending.size} image(s) still downloading after 20 seconds, e.g. ${[...pending][0].url()}`);
    }
  };
}

/**
 * Page-coordinate boxes of the visible images, grown by 2px for their
 * anti-aliased edges. compare.ts treats these as image areas.
 */
async function imageBoxes(page: Page): Promise<Box[]> {
  return page.evaluate(() => [...document.querySelectorAll('img, picture, video')].flatMap((element) => {
    const rect = element.getBoundingClientRect();
    if (rect.width === 0 || rect.height === 0 || getComputedStyle(element).visibility === 'hidden') {
      return [];
    }
    return [{ x: rect.left + window.scrollX - 2, y: rect.top + window.scrollY - 2, width: rect.width + 4, height: rect.height + 4 }];
  }));
}

/**
 * Runs one screenshot at a time per browser. Two full-page screenshots taken
 * at once in the same browser can leave loaded images unpainted, apparently
 * because they share Chrome's decoded-image cache.
 */
let screenshotQueue: Promise<unknown> = Promise.resolve();
function oneAtATime<T>(step: () => Promise<T>): Promise<T> {
  const run = screenshotQueue.then(step, step);
  screenshotQueue = run.catch(() => undefined);
  return run;
}

export async function capture(page: Page, url: string, scenario: Scenario): Promise<{ png: Buffer; status: number; imageBoxes: Box[] }> {
  const checkRequests = watchRequests(page, url);
  const waitForImages = watchImages(page);
  const response = await page.goto(url, { waitUntil: 'load', timeout: 60000 }).catch((error: Error) => {
    if (error.name === 'TimeoutError') {
      throw new IncompleteCapture(`${url} didn't load within 60 seconds`);
    }
    throw error;
  });
  // Rate limiting, gateway errors and timeouts are the server's state, not
  // the page's.
  // A Drupal 500 is left alone: if it's real, it repeats and shows as a diff.
  if (response && [429, 502, 503, 504].includes(response.status())) {
    throw new IncompleteCapture(`${url} answered ${response.status()}`);
  }
  // Every Drupal page, 404s included, says so. A page that doesn't is the
  // host's, such as Tugboat's "building" page while a preview rebuilds.
  if (response && !/drupal/i.test(response.headers()['x-generator'] ?? '')) {
    throw new IncompleteCapture(`${url} answered with a page Drupal didn't generate (is the preview rebuilding?)`);
  }
  const status = response?.status() ?? 0;

  await networkIdle(page);
  await afterNavigations(page, () => page.addStyleTag({ content: DETERMINISM_CSS }));
  await page.evaluate(() => document.fonts.ready);
  await loadImages(page);
  await waitForImages();
  await freezeMedia(page);

  if (scenario.waitFor) {
    await page.locator(scenario.waitFor).first().waitFor({ timeout: 15000 });
  }
  for (const action of scenario.actions ?? []) {
    await runAction(page, action);
  }

  const css: string[] = [];
  for (const { selector } of scenario.hide ?? []) {
    css.push(`${selector} { visibility: hidden !important; }`);
  }
  for (const { selector } of scenario.remove ?? []) {
    css.push(`${selector} { display: none !important; }`);
  }
  if (css.length) {
    await page.addStyleTag({ content: css.join('\n') });
  }

  if (scenario.script) {
    const module = await import(pathToFileURL(join(VRT_ROOT, 'scripts', scenario.script)).href);
    await module.default(page, scenario);
  }

  await networkIdle(page);
  // Scripts that size elements to their content (slider text heights, card
  // captions, sticky table headers) measure once on load, sometimes before
  // fonts and images arrive. A resize event makes them measure again, now
  // that everything is in.
  await page.evaluate(async () => {
    await document.fonts.ready;
    window.dispatchEvent(new Event('resize'));
  });
  await settle(page);
  // Again, now that resize handlers have run: some re-measure sliders.
  await freezeMedia(page);
  await settle(page);
  // And measure once more, from scratch. humsci_basic's carousel-slides-height.js
  // clears a slide text box's min-height before measuring it, but not the
  // min-height it also set on the spotlight wrapper, so the box stays stretched
  // and its first measurement sticks, whatever state the page was in then.
  // Remove this once SUHS-10439 fixes the script.
  await page.evaluate(async () => {
    await document.fonts.ready;
    document.querySelectorAll<HTMLElement>([
      '.paragraph--type--hs-carousel', '.paragraph--type--hs-gradient-hero-slider', '.paragraph--type--hs-sptlght-slder',
    ].map((slider) => `${slider} :is(.hb-hero-overlay__text, .hb-gradient-hero__text, .hb-spotlight__text, .hb-spotlight__wrapper)`).join(', '))
      .forEach((element) => element.style.removeProperty('min-height'));
    window.dispatchEvent(new Event('resize'));
  });
  await settle(page);
  await freezeMedia(page);
  // A container that hides its overflow can't be scrolled by a visitor, so a
  // sideways scroll in one is left over from a script, not page state.
  await page.evaluate(() => {
    document.querySelectorAll<HTMLElement>('body *').forEach((element) => {
      if ((element.scrollLeft || element.scrollTop) && /hidden|clip/.test(getComputedStyle(element).overflow)) {
        element.scrollLeft = 0;
        element.scrollTop = 0;
      }
    });
    window.scrollTo(0, 0);
  });
  await settle(page);
  await checkRequests();

  const png = await oneAtATime(() => page.screenshot({
    fullPage: true,
    animations: 'disabled',
    caret: 'hide',
    mask: (scenario.mask ?? []).map(({ selector }) => page.locator(selector)),
    maskColor: '#ff00ff',
  }));
  return { png, status, imageBoxes: await imageBoxes(page) };
}
