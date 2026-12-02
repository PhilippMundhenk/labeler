import { test } from 'node:test';
import assert from 'node:assert/strict';
import { findCutouts, components, toGray, clampCrop, pxToMm, mmToPx } from '../../public/js/crop.js';

const DPI = 100; // about 4 px per mm: quick, and 1 px lines stay thin like real ones
const px = (mm) => mmToPx(mm, DPI);

/** A white A4 page to draw on in mm. */
function page() {
  const w = px(210);
  const h = px(297);
  const gray = new Uint8Array(w * h).fill(255);
  const fill = (x, y, fw, fh) => {
    for (let yy = px(y); yy < px(y + fh); yy++) gray.fill(0, yy * w + px(x), yy * w + px(x + fw));
  };
  const hline = (x, y, len) => gray.fill(0, px(y) * w + px(x), px(y) * w + px(x + len));
  const vline = (x, y, len) => {
    for (let yy = px(y); yy < px(y + len); yy++) gray[yy * w + px(x)] = 0;
  };
  return {
    w, h, gray,
    /** a Data Matrix like square of 1 mm modules */
    code(x, y, size) {
      for (let r = 0; r < size; r++) {
        for (let c = 0; c < size; c++) if (r === 0 || c === 0 || (r * 7 + c * 3) % 5 < 2) fill(x + c, y + r, 1, 1);
      }
    },
    /** text-like: thin strokes, not dense */
    text(x, y, len, lines) {
      for (let l = 0; l < lines; l++) for (let i = 0; i < len; i += 2) vline(x + i, y + l * 5, 3);
    },
    /** a crop mark: a cross of 1 px lines centred at (x, y) */
    mark(x, y) {
      hline(x - 5, y, 10);
      vline(x, y - 5, 10);
    },
    box(x, y, bw, bh) {
      hline(x, y, bw);
      hline(x, y + bh, bw);
      vline(x, y, bh);
      vline(x + bw, y, bh);
    },
  };
}

const mm = (c) => ({ x: pxToMm(c.x, DPI), y: pxToMm(c.y, DPI), w: pxToMm(c.w, DPI), h: pxToMm(c.h, DPI) });
const near = (actual, expected, tolerance, what) => {
  for (const k of Object.keys(expected)) assert.ok(Math.abs(actual[k] - expected[k]) <= tolerance, `${what} ${k}: ${actual[k]} not near ${expected[k]}`);
};

test('a stamp between four crop marks is cut out at the marks', () => {
  const p = page();
  p.code(40, 50, 14);
  p.text(58, 50, 30, 3);
  for (const [x, y] of [[25, 35], [115, 35], [25, 85], [115, 85]]) p.mark(x, y);
  p.text(20, 150, 150, 12); // instructions: lots of ink, no code
  const found = findCutouts(p.gray, p.w, p.h, DPI);
  assert.equal(found.length, 1, 'the instructions are no candidate');
  assert.equal(found[0].marks, true);
  near(mm(found[0]), { x: 25, y: 35, w: 90, h: 50 }, 1.2, 'cut-out');
});

test('without crop marks: the code and what is next to it, with a margin', () => {
  const p = page();
  p.code(100, 200, 20);
  p.text(124, 200, 20, 4);
  const [found] = findCutouts(p.gray, p.w, p.h, DPI);
  assert.equal(found.marks, false);
  near(mm(found), { x: 97.5, y: 197, w: 47, h: 25.5 }, 1.2, 'cut-out');
});

test('a parcel label in a frame is cut out with its frame', () => {
  const p = page();
  p.box(20, 20, 100, 150);
  for (let i = 0; i < 40; i += 2) p.code(30 + i, 120, 1); // barcode-like bars
  p.code(30, 30, 25);
  const found = findCutouts(p.gray, p.w, p.h, DPI);
  assert.equal(found.length, 1, 'the code and the bars are in the same frame');
  near(mm(found[0]), { x: 17.5, y: 17.5, w: 105.5, h: 155.5 }, 1.2, 'cut-out');
});

test('several stamps: the one with the most code first', () => {
  const p = page();
  p.code(20, 20, 10);
  p.code(120, 200, 18);
  const found = findCutouts(p.gray, p.w, p.h, DPI);
  assert.equal(found.length, 2);
  assert.ok(found[0].score > found[1].score);
  assert.ok(mm(found[0]).y > 150, 'the bigger code is lower on the page');
});

test('marks that do not form a rectangle are ignored', () => {
  const p = page();
  p.code(40, 50, 14);
  for (const [x, y] of [[25, 35], [115, 35], [25, 85], [123, 97]]) p.mark(x, y);
  const [found] = findCutouts(p.gray, p.w, p.h, DPI);
  assert.equal(found.marks, false);
  assert.equal(findCutouts(page().gray, px(210), px(297), DPI).length, 0, 'an empty page has nothing');
});

test('helpers', () => {
  assert.deepEqual(components(Uint8Array.from([1, 1, 0, 0, 0, 1, 1, 0, 1]), 3, 3).map((c) => c.sort((a, b) => a - b)), [[0, 1], [5, 8], [6]]);
  assert.deepEqual([...toGray(Uint8ClampedArray.from([0, 0, 0, 255, 255, 255, 255, 255, 0, 0, 0, 0, 255, 0, 0, 255]))], [0, 255, 255, 76]);
  assert.deepEqual(clampCrop([-5, 10, 500, 'x'], [210, 297]), [0, 10, 210, 1]);
  assert.deepEqual(clampCrop([209.5, 296.9, 5, 5], [210, 297]), [209, 296, 1, 1]);
  assert.deepEqual(clampCrop([10.04, 20.06, 30, 40], [210, 297]), [10, 20.1, 30, 40]);
  assert.equal(mmToPx(25.4, 300), 300);
  assert.equal(pxToMm(300, 300), 25.4);
});
