/**
 * Compares a reference and a test screenshot.
 *
 * pixelmatch needs images of equal size, so the shorter (or narrower) image is
 * padded with opaque magenta first. Extra height then shows up as diff. The
 * padding must be opaque: pixelmatch blends transparent pixels with white, so
 * transparent padding next to white space would pass.
 *
 * Sensitivity: zero differing pixels allowed, pixelmatch's anti-aliasing
 * detection on, and a per-pixel threshold well below pixelmatch's default of
 * 0.1, which lets a text colour change from #333 to #222 pass. 0.02 still
 * catches a change of 6 grey levels. Noise is removed at its cause in
 * capture.ts, never by loosening this, so small real changes still fail.
 *
 * The one exception is inside images. Each environment generates its own
 * image derivatives, and the same image re-generated elsewhere differs
 * slightly in every pixel (up to a threshold of about 0.15 on real pages).
 * Inside image boxes the threshold is IMAGE_THRESHOLD instead, which still
 * fails a missing, swapped or re-cropped image.
 */
import jpeg from 'jpeg-js';
import pixelmatch from 'pixelmatch';
import { PNG } from 'pngjs';

const MAGENTA = [255, 0, 255, 255];
export const THRESHOLD = 0.02;
export const IMAGE_THRESHOLD = 0.2;

export interface Image {
  width: number;
  height: number;
  data: Buffer;
}

export interface Box {
  x: number;
  y: number;
  width: number;
  height: number;
}

export interface Comparison {
  diffPixels: number;
  refSize: [number, number];
  testSize: [number, number];
  sizeChanged: boolean;
  /** Bounding box of every differing pixel, or null when identical. */
  box: Box | null;
  ref: Image;
  test: Image;
  diff: Image;
}

export function decodePng(buffer: Buffer): Image {
  const png = PNG.sync.read(buffer);
  return { width: png.width, height: png.height, data: png.data };
}

export function encodePng(image: Image): Buffer {
  const png = new PNG({ width: image.width, height: image.height });
  image.data.copy(png.data);
  return PNG.sync.write(png);
}

/** Pads an image to width x height with opaque magenta. */
export function pad(image: Image, width: number, height: number): Image {
  if (image.width === width && image.height === height) {
    return image;
  }
  const data = Buffer.alloc(width * height * 4);
  for (let i = 0; i < data.length; i += 4) {
    data.set(MAGENTA, i);
  }
  for (let y = 0; y < image.height; y++) {
    image.data.copy(data, y * width * 4, y * image.width * 4, (y + 1) * image.width * 4);
  }
  return { width, height, data };
}

/** True when pixelmatch painted this pixel as a counted difference. */
function isDiff(data: Buffer, i: number): boolean {
  return data[i] === 255 && data[i + 1] === 0 && data[i + 2] === 0;
}

/** Image boxes as a per-pixel mask, clipped to the canvas. */
function boxMask(boxes: Box[], width: number, height: number): Uint8Array {
  const mask = new Uint8Array(width * height);
  for (const box of boxes) {
    const x0 = Math.max(0, Math.floor(box.x));
    const y0 = Math.max(0, Math.floor(box.y));
    const x1 = Math.min(width, Math.ceil(box.x + box.width));
    const y1 = Math.min(height, Math.ceil(box.y + box.height));
    for (let y = y0; y < y1; y++) {
      mask.fill(1, y * width + x0, y * width + x1);
    }
  }
  return mask;
}

/**
 * Compares two screenshots. imageBoxes are the page's image areas (from
 * capture.ts, on both sides), where IMAGE_THRESHOLD applies.
 */
export function compare(refPng: Buffer, testPng: Buffer, imageBoxes: Box[] = []): Comparison {
  const refRaw = decodePng(refPng);
  const testRaw = decodePng(testPng);
  const width = Math.max(refRaw.width, testRaw.width);
  const height = Math.max(refRaw.height, testRaw.height);
  const ref = pad(refRaw, width, height);
  const test = pad(testRaw, width, height);
  const diff: Image = { width, height, data: Buffer.alloc(width * height * 4) };
  let diffPixels = pixelmatch(ref.data, test.data, diff.data, width, height, { threshold: THRESHOLD });
  if (diffPixels && imageBoxes.length) {
    const loose = Buffer.alloc(width * height * 4);
    pixelmatch(ref.data, test.data, loose, width, height, { threshold: IMAGE_THRESHOLD, diffMask: true });
    const mask = boxMask(imageBoxes, width, height);
    for (let p = 0; p < mask.length; p++) {
      const i = p * 4;
      if (mask[p] && isDiff(diff.data, i) && !isDiff(loose, i)) {
        // Within image noise: show it as unchanged.
        diff.data.set([235, 235, 235, 255], i);
        diffPixels--;
      }
    }
  }
  return {
    diffPixels,
    refSize: [refRaw.width, refRaw.height],
    testSize: [testRaw.width, testRaw.height],
    sizeChanged: refRaw.width !== testRaw.width || refRaw.height !== testRaw.height,
    box: diffPixels ? diffBox(diff) : null,
    ref,
    test,
    diff,
  };
}

/** pixelmatch paints counted differences pure red; unchanged pixels come out grey and anti-aliasing yellow. */
function diffBox(diff: Image): Box {
  let minX = diff.width;
  let minY = diff.height;
  let maxX = -1;
  let maxY = -1;
  for (let y = 0; y < diff.height; y++) {
    const row = y * diff.width * 4;
    for (let x = 0; x < diff.width; x++) {
      const i = row + x * 4;
      if (isDiff(diff.data, i)) {
        if (x < minX) minX = x;
        if (x > maxX) maxX = x;
        if (y < minY) minY = y;
        if (y > maxY) maxY = y;
      }
    }
  }
  return { x: minX, y: minY, width: maxX - minX + 1, height: maxY - minY + 1 };
}

export function crop(image: Image, box: Box): Image {
  const data = Buffer.alloc(box.width * box.height * 4);
  for (let y = 0; y < box.height; y++) {
    const start = ((box.y + y) * image.width + box.x) * 4;
    image.data.copy(data, y * box.width * 4, start, start + box.width * 4);
  }
  return { width: box.width, height: box.height, data };
}

/** Box-filter downscale by an integer-free ratio; good enough for thumbnails. */
export function scale(image: Image, width: number, height: number): Image {
  const data = Buffer.alloc(width * height * 4);
  const sx = image.width / width;
  const sy = image.height / height;
  for (let y = 0; y < height; y++) {
    const y0 = Math.floor(y * sy);
    const y1 = Math.max(y0 + 1, Math.floor((y + 1) * sy));
    for (let x = 0; x < width; x++) {
      const x0 = Math.floor(x * sx);
      const x1 = Math.max(x0 + 1, Math.floor((x + 1) * sx));
      const sum = [0, 0, 0];
      for (let yy = y0; yy < y1; yy++) {
        for (let xx = x0; xx < x1; xx++) {
          const i = (yy * image.width + xx) * 4;
          sum[0] += image.data[i];
          sum[1] += image.data[i + 1];
          sum[2] += image.data[i + 2];
        }
      }
      const n = (y1 - y0) * (x1 - x0);
      data.set([sum[0] / n, sum[1] / n, sum[2] / n, 255], (y * width + x) * 4);
    }
  }
  return { width, height, data };
}

/** Places images side by side on a white background with a 10px gutter. */
export function sideBySide(images: Image[]): Image {
  const gutter = 10;
  const width = images.reduce((sum, image) => sum + image.width, 0) + gutter * (images.length - 1);
  const height = Math.max(...images.map((image) => image.height));
  const data = Buffer.alloc(width * height * 4, 255);
  let offset = 0;
  for (const image of images) {
    for (let y = 0; y < image.height; y++) {
      image.data.copy(data, (y * width + offset) * 4, y * image.width * 4, (y + 1) * image.width * 4);
    }
    offset += image.width + gutter;
  }
  return { width, height, data };
}

/** Draws a rectangle outline in place. */
export function outline(image: Image, box: Box, thickness: number): void {
  const paint = (x: number, y: number) => {
    if (x >= 0 && y >= 0 && x < image.width && y < image.height) {
      image.data.set([255, 0, 0, 255], (y * image.width + x) * 4);
    }
  };
  for (let t = 0; t < thickness; t++) {
    for (let x = box.x - t; x <= box.x + box.width + t; x++) {
      paint(x, box.y - t);
      paint(x, box.y + box.height + t);
    }
    for (let y = box.y - t; y <= box.y + box.height + t; y++) {
      paint(box.x - t, y);
      paint(box.x + box.width + t, y);
    }
  }
}

export function encodeJpeg(image: Image, quality = 60): Buffer {
  return Buffer.from(jpeg.encode({ width: image.width, height: image.height, data: image.data }, quality).data);
}

/** Summary sizes, measured on real pages: about 0.2-0.65 MB per failure at these limits. */
export const CROP_MAX_HEIGHT = 1200;
export const THUMB_MAX_WIDTH = 400;
export const THUMB_MAX_HEIGHT = 2400;

/**
 * Builds the summary images for a failure: full-resolution crops of the same
 * area around the diff from the reference, the test side and the diff (at most
 * CROP_MAX_HEIGHT tall), and a full-page thumbnail of the test side with the
 * change outlined.
 */
export function summaryImages(result: Comparison): { ref: Buffer; test: Buffer; diff: Buffer; thumbnail: Buffer } {
  const { ref, test, diff } = result;
  const box = result.box ?? { x: 0, y: 0, width: ref.width, height: ref.height };
  const margin = 100;
  const x = Math.max(0, box.x - margin);
  const y = Math.max(0, box.y - margin);
  const area: Box = {
    x,
    y,
    width: Math.min(ref.width, box.x + box.width + margin) - x,
    height: Math.min(CROP_MAX_HEIGHT, Math.min(ref.height, box.y + box.height + margin) - y),
  };

  const ratio = Math.min(THUMB_MAX_WIDTH / test.width, THUMB_MAX_HEIGHT / test.height, 1);
  const thumb = scale(test, Math.max(1, Math.round(test.width * ratio)), Math.max(1, Math.round(test.height * ratio)));
  outline(thumb, {
    x: Math.round(box.x * ratio),
    y: Math.round(box.y * ratio),
    width: Math.max(1, Math.round(box.width * ratio)),
    height: Math.max(1, Math.round(box.height * ratio)),
  }, 2);
  return {
    ref: encodeJpeg(crop(ref, area)),
    test: encodeJpeg(crop(test, area)),
    diff: encodeJpeg(crop(diff, area)),
    thumbnail: encodeJpeg(thumb),
  };
}
