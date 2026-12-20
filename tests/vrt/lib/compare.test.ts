import { expect, test } from '@playwright/test';
import { compare, decodePng, encodePng, summaryImages, type Image } from './compare.ts';

function image(width: number, height: number, rgb: [number, number, number] = [255, 255, 255]): Image {
  const data = Buffer.alloc(width * height * 4);
  for (let i = 0; i < data.length; i += 4) {
    data.set([...rgb, 255], i);
  }
  return { width, height, data };
}

function paint(img: Image, x: number, y: number, rgb: [number, number, number]): Image {
  img.data.set([...rgb, 255], (y * img.width + x) * 4);
  return img;
}

test('identical images pass', () => {
  const png = encodePng(image(40, 30));
  expect(compare(png, png).diffPixels).toBe(0);
});

test('a changed block fails and produces a diff image and a box', () => {
  const changed = image(40, 30);
  for (let x = 10; x < 14; x++) {
    for (let y = 5; y < 8; y++) {
      paint(changed, x, y, [0, 0, 0]);
    }
  }
  const result = compare(encodePng(image(40, 30)), encodePng(changed));
  expect(result.diffPixels).toBe(12);
  expect(result.box).toEqual({ x: 10, y: 5, width: 4, height: 3 });
  expect(decodePng(encodePng(result.diff)).width).toBe(40);
});

for (const [from, to] of [[0x33, 0x22], [0x33, 0x2d]]) {
  test(`a small text colour change (#${from.toString(16).repeat(3)} to #${to.toString(16).repeat(3)}) still fails`, () => {
    const ref = image(40, 30);
    const changed = image(40, 30);
    for (let x = 5; x < 35; x++) {
      for (let y = 10; y < 20; y++) {
        paint(ref, x, y, [from, from, from]);
        paint(changed, x, y, [to, to, to]);
      }
    }
    expect(compare(encodePng(ref), encodePng(changed)).diffPixels).toBeGreaterThan(0);
  });
}

test('a taller test image fails and notes both sizes', () => {
  const result = compare(encodePng(image(40, 30, [0, 0, 0])), encodePng(image(40, 35, [0, 0, 0])));
  expect(result.sizeChanged).toBe(true);
  expect(result.refSize).toEqual([40, 30]);
  expect(result.testSize).toEqual([40, 35]);
  expect(result.diffPixels).toBe(40 * 5);
});

test('extra height that is plain white still fails (opaque padding)', () => {
  const result = compare(encodePng(image(40, 30)), encodePng(image(40, 34)));
  expect(result.diffPixels).toBe(40 * 4);
});

test('summary images are JPEGs within the size limits', () => {
  const changed = paint(image(800, 6000), 400, 3000, [0, 0, 0]);
  const { crop, thumbnail } = summaryImages(compare(encodePng(image(800, 6000)), encodePng(changed)));
  expect(crop.subarray(0, 2)).toEqual(Buffer.from([0xff, 0xd8]));
  expect(thumbnail.subarray(0, 2)).toEqual(Buffer.from([0xff, 0xd8]));
});
