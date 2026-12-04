// Finds the printable part of a page, such as a stamp or a parcel label on an A4 PDF: groups of
// ink close together, the ones with codes (dense ink: Data Matrix, QR, barcodes) first, and the
// rectangle between four crop marks when such marks surround them.

const MM = 25.4;

/**
 * @param {Uint8Array} gray one byte per pixel, 0 black to 255 white
 * @param {number} width
 * @param {number} height
 * @param {number} dpi
 * @returns {{x: number, y: number, w: number, h: number, marks: boolean, score: number}[]} cut-outs in
 *   px, best first; empty when there is no code on the page
 */
export function findCutouts(gray, width, height, dpi) {
  const cell = Math.max(1, Math.round(dpi / MM)); // about 1 mm
  const gw = Math.ceil(width / cell);
  const gh = Math.ceil(height / cell);
  const ink = new Uint32Array(gw * gh);
  for (let y = 0; y < height; y++) {
    const row = Math.floor(y / cell) * gw;
    for (let x = 0; x < width; x++) {
      if (gray[y * width + x] < 128) ink[row + Math.floor(x / cell)] += 1;
    }
  }
  const area = cell * cell;
  const denseCell = new Uint8Array(gw * gh);
  for (let i = 0; i < denseCell.length; i++) denseCell[i] = ink[i] / area >= 0.35 ? 1 : 0;
  // codes are patches of dense ink at least 5 mm in both directions; text has dense cells too,
  // but a line of text is only 2 to 3 mm high
  const codeCell = new Uint8Array(gw * gh);
  for (const patch of components(denseCell, gw, gh)) {
    let [x0, y0, x1, y1] = [gw, gh, 0, 0];
    for (const i of patch) {
      x0 = Math.min(x0, i % gw);
      x1 = Math.max(x1, i % gw);
      y0 = Math.min(y0, Math.floor(i / gw));
      y1 = Math.max(y1, Math.floor(i / gw));
    }
    if (x1 - x0 >= 4 && y1 - y0 >= 4) for (const i of patch) codeCell[i] = 1;
  }
  // join what is less than about 6 mm apart: the parts of one stamp, not the crop marks around it
  const R = 3;
  const joined = new Uint8Array(gw * gh);
  for (let gy = 0; gy < gh; gy++) {
    for (let gx = 0; gx < gw; gx++) {
      if (!ink[gy * gw + gx]) continue;
      for (let y = Math.max(0, gy - R); y <= Math.min(gh - 1, gy + R); y++) {
        joined.fill(1, y * gw + Math.max(0, gx - R), y * gw + Math.min(gw - 1, gx + R) + 1);
      }
    }
  }
  const groups = components(joined, gw, gh).map((cells) => {
    let x0 = gw;
    let y0 = gh;
    let x1 = -1;
    let y1 = -1;
    let dense = 0;
    let solid = 0;
    let used = 0;
    for (const i of cells) {
      if (!ink[i]) continue;
      const gx = i % gw;
      const gy = Math.floor(i / gw);
      used += 1;
      if (denseCell[i]) dense += 1;
      if (codeCell[i]) solid += 1;
      x0 = Math.min(x0, gx);
      y0 = Math.min(y0, gy);
      x1 = Math.max(x1, gx);
      y1 = Math.max(y1, gy);
    }
    return { x0, y0, x1, y1, dense, solid, used, cx: (x0 + x1 + 1) / 2, cy: (y0 + y1 + 1) / 2 };
  }).filter((g) => g.used > 0);

  // crop marks: small and thin (where the lines cross, a cell can be dense)
  const marks = groups.filter((g) => g.dense <= 2 && g.x1 - g.x0 < 20 && g.y1 - g.y0 < 20 && g.used <= 45);
  // groups with a code in them
  const codes = groups.filter((g) => g.solid > 0)
    .sort((a, b) => b.solid - a.solid || a.y0 - b.y0 || a.x0 - b.x0);
  const size = (g) => (g.x1 - g.x0 + 1) * (g.y1 - g.y0 + 1);
  // a frame around a code, further away than the joining distance (parcel labels)
  const frameOf = (g) => groups
    .filter((o) => o !== g && o.x0 <= g.x0 && o.y0 <= g.y0 && o.x1 >= g.x1 && o.y1 >= g.y1 && size(o) < 0.8 * gw * gh)
    .sort((a, b) => size(a) - size(b))[0];
  const toPx = (x0, y0, x1, y1) => {
    const x = Math.max(0, Math.round(x0 * cell));
    const y = Math.max(0, Math.round(y0 * cell));
    return { x, y, w: Math.min(width, Math.round(x1 * cell)) - x, h: Math.min(height, Math.round(y1 * cell)) - y };
  };
  const pad = 2; // mm around the ink
  const found = codes.map((g) => {
    const frame = framingMarks(g, marks);
    if (frame) return { ...toPx(frame.left, frame.top, frame.right, frame.bottom), marks: true, score: g.solid };
    const o = frameOf(g) || g;
    return { ...toPx(o.x0 - pad, o.y0 - pad, o.x1 + 1 + pad, o.y1 + 1 + pad), marks: false, score: g.solid };
  });
  // several codes in one frame or between the same marks: one cut-out
  const close = (a, b) => ['x', 'y', 'w', 'h'].every((k) => Math.abs(a[k] - b[k]) <= cell);
  return found.filter((c, i) => !found.slice(0, i).some((d) => close(c, d)));
}

/** The nearest crop mark beyond each corner of the group, within 60 mm; null unless all four. */
function framingMarks(g, marks) {
  const near = (test, cornerX, cornerY) => marks.filter(test)
    .map((m) => ({ m, d: Math.hypot(m.cx - cornerX, m.cy - cornerY) }))
    .filter((c) => c.d <= 60)
    .sort((a, b) => a.d - b.d)[0];
  const tl = near((m) => m.cx < g.x0 && m.cy < g.y0, g.x0, g.y0);
  const tr = near((m) => m.cx > g.x1 + 1 && m.cy < g.y0, g.x1 + 1, g.y0);
  const bl = near((m) => m.cx < g.x0 && m.cy > g.y1 + 1, g.x0, g.y1 + 1);
  const br = near((m) => m.cx > g.x1 + 1 && m.cy > g.y1 + 1, g.x1 + 1, g.y1 + 1);
  if (!tl || !tr || !bl || !br) return null;
  // the marks must form a rectangle (within 3 mm)
  if (Math.abs(tl.m.cx - bl.m.cx) > 3 || Math.abs(tr.m.cx - br.m.cx) > 3
    || Math.abs(tl.m.cy - tr.m.cy) > 3 || Math.abs(bl.m.cy - br.m.cy) > 3) return null;
  return {
    left: (tl.m.cx + bl.m.cx) / 2,
    right: (tr.m.cx + br.m.cx) / 2,
    top: (tl.m.cy + tr.m.cy) / 2,
    bottom: (bl.m.cy + br.m.cy) / 2,
  };
}

/** Groups of set cells that touch (4-neighbourhood), as lists of cell indices. */
export function components(grid, w, h) {
  const seen = new Uint8Array(w * h);
  const out = [];
  const stack = [];
  for (let start = 0; start < w * h; start++) {
    if (!grid[start] || seen[start]) continue;
    const cells = [];
    seen[start] = 1;
    stack.push(start);
    while (stack.length) {
      const i = stack.pop();
      cells.push(i);
      const x = i % w;
      const next = [x > 0 ? i - 1 : -1, x < w - 1 ? i + 1 : -1, i - w, i + w];
      for (const n of next) {
        if (n >= 0 && n < w * h && grid[n] && !seen[n]) {
          seen[n] = 1;
          stack.push(n);
        }
      }
    }
    out.push(cells);
  }
  return out;
}

/** Luminance of RGBA pixels (canvas image data), one byte per pixel; transparent counts as white. */
export function toGray(rgba) {
  const gray = new Uint8Array(rgba.length / 4);
  for (let i = 0; i < gray.length; i++) {
    const a = rgba[i * 4 + 3] / 255;
    const lum = 0.299 * rgba[i * 4] + 0.587 * rgba[i * 4 + 1] + 0.114 * rgba[i * 4 + 2];
    gray[i] = Math.round(lum * a + 255 * (1 - a));
  }
  return gray;
}

export const pxToMm = (px, dpi) => Math.round((px / dpi) * MM * 10) / 10;
export const mmToPx = (mm, dpi) => Math.round((mm / MM) * dpi);

/** A cut-out in mm [left, top, width, height], kept on the page and at least 1 mm. */
export function clampCrop(crop, pageMm) {
  const [pw, ph] = pageMm;
  const left = Math.min(Math.max(0, Number(crop[0]) || 0), pw - 1);
  const top = Math.min(Math.max(0, Number(crop[1]) || 0), ph - 1);
  const width = Math.min(Math.max(1, Number(crop[2]) || 1), pw - left);
  const height = Math.min(Math.max(1, Number(crop[3]) || 1), ph - top);
  const r = (v) => Math.round(v * 10) / 10;
  return [r(left), r(top), r(width), r(height)];
}
