// Renders a label into a black and white bitmap of the tape's printable height.
import { Bitmap, luminance, threshold, dither } from './bitmap.js';
import { qrMatrix } from './qr.js';
import { buildQrContent } from './qrcontent.js';
import { encodeBarcode } from './barcodes.js';
import { layout, ptToPx, mmToPx, pxToMm, cssFont, lineScales, fitScaledFontSize, flagGap } from './label.js';
import { overflowMessage } from './media.js';

const MEASURE = 'ÁHgjy|';
const images = new Map();

function context(w, h) {
  const canvas = document.createElement('canvas');
  canvas.width = Math.max(1, w);
  canvas.height = Math.max(1, h);
  const ctx = canvas.getContext('2d', { willReadFrequently: true });
  ctx.fillStyle = '#fff';
  ctx.fillRect(0, 0, canvas.width, canvas.height);
  ctx.fillStyle = '#000';
  return ctx;
}

function toBitmap(ctx, w, h, mode = 'threshold', level = 128) {
  const { data } = ctx.getImageData(0, 0, w, h);
  const gray = luminance(data, w, h);
  return mode === 'dither' ? dither(gray, w, h, level) : threshold(gray, w, h, level);
}

async function fontMetrics(block) {
  await document.fonts.load(cssFont(block, 100), MEASURE).catch(() => {});
  const ctx = context(1, 1);
  ctx.font = cssFont(block, 100);
  const m = ctx.measureText(MEASURE);
  const ascent = m.actualBoundingBoxAscent || 80;
  const descent = m.actualBoundingBoxDescent || 20;
  return { ascent: ascent / 100, descent: descent / 100, ratio: (ascent + descent) / 100 };
}

async function renderText(b, H, dpi) {
  const lines = b.text.replace(/\s+$/, '').split('\n');
  if (!lines.join('').trim()) return new Bitmap(0, H);
  const metrics = await fontMetrics(b);
  const vpad = b.invert ? Math.round(H * 0.08) : 0;
  const scales = lineScales(b.lineSizes, lines.length);
  const base = b.size > 0 ? ptToPx(b.size, dpi) : fitScaledFontSize(scales, H - 2 * vpad, metrics.ratio);
  const sizes = scales.map((s) => Math.max(4, Math.round(base * s)));
  await document.fonts.load(cssFont(b, base), b.text).catch(() => {});
  const style = (ctx, size) => {
    ctx.font = cssFont(b, size);
    // letter spacing in percent of the font size (canvas letterSpacing; ignored where unsupported)
    if ('letterSpacing' in ctx) ctx.letterSpacing = `${Math.round((b.spacing / 100) * size)}px`;
  };
  const probe = context(1, 1);
  const widths = lines.map((l, i) => {
    style(probe, sizes[i]);
    return probe.measureText(l).width;
  });
  const heights = sizes.map((s) => metrics.ratio * s);
  const gaps = heights.map((h) => h * 0.15);
  const hpad = b.invert ? Math.round(heights[0] * 0.3) : 0;
  const W = Math.max(1, Math.ceil(Math.max(...widths)) + 2 * hpad);
  const ctx = context(W, H);
  ctx.textBaseline = 'alphabetic';
  ctx.textAlign = b.align;
  const x = b.align === 'left' ? hpad : b.align === 'right' ? W - hpad : W / 2;
  const total = heights.reduce((s, h) => s + h, 0) + gaps.slice(0, -1).reduce((s, g) => s + g, 0);
  let y = (H - total) / 2;
  lines.forEach((line, i) => {
    style(ctx, sizes[i]);
    const baseline = y + metrics.ascent * sizes[i];
    ctx.fillText(line, x, baseline);
    if (b.underline && line.trim()) {
      const thick = Math.max(1, Math.round(sizes[i] * 0.06));
      const left = b.align === 'left' ? x : b.align === 'right' ? x - widths[i] : x - widths[i] / 2;
      ctx.fillRect(Math.round(left), Math.round(baseline + sizes[i] * 0.08), Math.ceil(widths[i]), thick);
    }
    y += heights[i] + gaps[i];
  });
  const bm = toBitmap(ctx, W, H);
  return b.invert ? bm.invert() : bm;
}

function renderQr(b, H) {
  const qr = qrMatrix(buildQrContent(b), b.level);
  const n = qr.size + 2 * b.quiet;
  const module = Math.floor((H * b.scale) / 100 / n);
  if (module < 1) throw new Error(`the QR code needs ${n} px, the tape has ${H} px: shorten the content or lower the error correction`);
  const side = n * module;
  const bm = new Bitmap(side, H);
  const y0 = Math.floor((H - side) / 2);
  for (let r = 0; r < qr.size; r++) {
    for (let c = 0; c < qr.size; c++) {
      if (qr.dark(r, c)) bm.fillRect((c + b.quiet) * module, y0 + (r + b.quiet) * module, module, module);
    }
  }
  return bm;
}

function renderBarcode(b, H) {
  const code = encodeBarcode(b.format, b.content);
  const mods = code.modules;
  const W = mods.length * b.bar;
  const avail = Math.floor((H * b.scale) / 100);
  const textH = b.text ? Math.round(avail * 0.24) : 0;
  const barH = avail - textH;
  const y0 = Math.floor((H - avail) / 2);
  const bm = new Bitmap(W, H);
  // EAN/UPC guard bars reach into the text line
  const guard = (i) => code.guards.some(([from, to]) => i >= from && i < to);
  mods.forEach((bar, i) => {
    if (bar) bm.fillRect(i * b.bar, y0, b.bar, barH + (textH && guard(i) ? Math.round(textH / 2) : 0));
  });
  if (textH >= 6) {
    const ctx = context(W, textH);
    ctx.font = `${Math.round(textH * 0.95)}px monospace`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'bottom';
    ctx.fillText(code.text, W / 2, textH);
    bm.blit(toBitmap(ctx, W, textH), 0, y0 + barH);
  }
  return bm;
}

export function loadImage(src) {
  if (!images.has(src)) {
    images.set(src, new Promise((resolve, reject) => {
      const img = new Image();
      img.onload = () => resolve(img);
      img.onerror = () => reject(new Error('the image cannot be read'));
      img.src = src;
    }));
  }
  return images.get(src);
}

/** Cut-outs of PDFs at their size on the page: as many dots as millimetres need. */
const trueSize = (b) => Boolean(b.pdf && b.pdf.trueSize);

async function renderImage(b, H, dpi) {
  if (!b.src) throw new Error(b.type === 'icon' ? 'search for an icon and choose one' : 'choose an image file');
  const img = await loadImage(b.src);
  let h = Math.max(1, Math.floor((H * b.scale) / 100));
  let w = Math.max(1, Math.min(4000, Math.round(((img.naturalWidth || h) * h) / (img.naturalHeight || h))));
  if (trueSize(b)) {
    w = Math.max(1, Math.round(((img.naturalWidth || 1) * dpi) / b.pdf.dpi));
    h = Math.max(1, Math.round(((img.naturalHeight || 1) * dpi) / b.pdf.dpi));
    if (h > H && !b.turning) {
      throw new Error(`At original size the cut-out is ${pxToMm(h, dpi)} mm high, the tape takes ${pxToMm(H, dpi)} mm: turn it, use wider tape or labels, or switch off Original size`);
    }
  }
  const ctx = context(w, h);
  ctx.drawImage(img, 0, 0, w, h);
  const part = toBitmap(ctx, w, h, b.mode, b.level);
  if (b.invert) part.invert();
  if (b.turning) return part; // turned by renderTurned, which checks the size
  const bm = new Bitmap(w, H);
  bm.blit(part, 0, Math.floor((H - h) / 2));
  return bm;
}

/**
 * Turned blocks: 180 degrees is the bitmap turned around; for 90 and 270 degrees the content
 * runs across the tape, so it is rendered at the height that makes its length fit the tape.
 */
async function renderTurned(b, H, dpi) {
  const angle = b.rotate || 0;
  if (angle === 0 || b.type === 'spacer') return renderBlock(b, H, dpi);
  if (angle === 180) return (await renderBlock(b, H, dpi)).rotate180();
  if (trueSize(b)) {
    // its size is fixed: turned, its width runs across the tape
    let turned = (await renderImage({ ...b, turning: true }, H, dpi)).rotate90();
    if (angle === 270) turned = turned.rotate180();
    if (turned.height > H) {
      throw new Error(`At original size the cut-out is ${pxToMm(turned.height, dpi)} mm wide, the tape takes ${pxToMm(H, dpi)} mm: use wider tape or labels, or switch off Original size`);
    }
    const out = new Bitmap(turned.width, H);
    out.blit(turned, 0, Math.floor((H - turned.height) / 2));
    return out;
  }
  let part = await renderBlock(b, H, dpi);
  if (!part.width) return part;
  part = await renderBlock(b, Math.max(8, Math.floor((H * H) / part.width)), dpi);
  if (part.width > H) throw new Error('too long to run across the tape: shorten it or choose a smaller size');
  let turned = part.rotate90();
  if (angle === 270) turned = turned.rotate180();
  const out = new Bitmap(turned.width, H);
  out.blit(turned, 0, Math.floor((H - turned.height) / 2));
  return out;
}

async function renderBlock(b, H, dpi) {
  switch (b.type) {
    case 'text': return renderText(b, H, dpi);
    case 'qr': return renderQr(b, H);
    case 'barcode': return renderBarcode(b, H);
    case 'image': return renderImage(b, H, dpi);
    case 'icon': return renderImage({ ...b, mode: 'threshold', level: 128 }, H, dpi);
    default: return new Bitmap(mmToPx(b.width, dpi), H);
  }
}

/**
 * @returns {Promise<{bitmap: Bitmap, errors: Object<string, string>}>}
 */
export async function renderLabel(label, tape) {
  const H = tape.px;
  const errors = {};
  const parts = [];
  for (const block of label.blocks) {
    try {
      parts.push(await renderTurned(block, H, tape.dpi));
    } catch (e) {
      errors[block.id] = e.message || String(e);
      parts.push(new Bitmap(0, H));
    }
  }
  // die-cut labels have a fixed length, continuous DK media a shortest one (media.js)
  const minPx = tape.kind === 'die-cut' ? tape.lengthPx : (tape.minPx || 0);
  const { width, xs } = layout(parts.map((p) => p.width), label, tape.dpi, label.flag ? 0 : minPx);
  let bitmap = new Bitmap(width, H);
  parts.forEach((p, i) => bitmap.blit(p, xs[i], 0));
  if (label.frame) bitmap.frame(label.frameWidth);
  if (label.flag) {
    // cable flag: the content twice, the second turned, with the cable's circumference between;
    // folded around the cable, both sides read upright
    const gap = flagGap(label.flagDiameter, tape.dpi);
    const flag = new Bitmap(2 * width + gap, H);
    flag.blit(bitmap, 0, 0);
    flag.blit(bitmap.cropColumns(0, width).rotate180(), width + gap, 0);
    bitmap = flag;
  }
  if (bitmap.width < minPx) {
    const longer = new Bitmap(minPx, H);
    longer.blit(bitmap, Math.floor((minPx - bitmap.width) / 2), 0);
    bitmap = longer;
  }
  if (label.cutMarks) bitmap.dashedColumn(0).dashedColumn(bitmap.width - 1);
  if (label.mirror) bitmap.mirror();
  const over = overflowMessage(bitmap.width, tape);
  if (over) errors.label = over;
  return { bitmap, errors };
}

/**
 * The label for high-resolution printing (ptouch-print --hires): twice the dots along the tape.
 * Drawn at twice the resolution in both directions, then every two rows across the tape are
 * merged, so the label has the same size but finer detail along its length.
 */
export async function renderHires(label, tape) {
  const doubled = { ...label, frameWidth: (label.frameWidth || 0) * 2 };
  const { bitmap, errors } = await renderLabel(doubled, { ...tape, px: tape.px * 2, dpi: tape.dpi * 2 });
  return { bitmap: bitmap.halveRows(), errors };
}

/**
 * Draws the bitmap as it will look on the tape: tape and ink colour, the tape's full
 * width with the printable band in the middle.
 */
export function drawPreview(canvas, bitmap, tape, colors, maxScale = 6) {
  const tapeH = Math.max(bitmap.height, Math.round(((tape.mm || 12) / 25.4) * tape.dpi));
  const avail = canvas.parentElement.clientWidth;
  // the preview stays on screen while editing, so it may take at most ~28 % of the window height
  const maxHeight = Math.max(90, window.innerHeight * 0.28);
  const scale = Math.max(0.25, Math.min(maxScale, (avail - 2) / Math.max(1, bitmap.width), maxHeight / tapeH));
  canvas.width = Math.max(1, Math.round(bitmap.width * scale));
  canvas.height = Math.max(1, Math.round(tapeH * scale));
  canvas.style.aspectRatio = `${canvas.width} / ${canvas.height}`;
  const ctx = canvas.getContext('2d');
  ctx.imageSmoothingEnabled = false;
  ctx.fillStyle = colors.tape;
  ctx.fillRect(0, 0, canvas.width, canvas.height);
  const off = document.createElement('canvas');
  off.width = Math.max(1, bitmap.width);
  off.height = Math.max(1, bitmap.height);
  const octx = off.getContext('2d');
  const img = octx.createImageData(off.width, off.height);
  const ink = hex(colors.ink);
  for (let i = 0; i < bitmap.data.length; i++) {
    if (bitmap.data[i]) {
      img.data.set([...ink, 255], i * 4);
    }
  }
  octx.putImageData(img, 0, 0);
  const y = Math.round(((tapeH - bitmap.height) / 2) * scale);
  ctx.drawImage(off, 0, y, canvas.width, Math.round(bitmap.height * scale));
  if (tape.kind === 'die-cut') {
    // the label's outline; what does not fit is shaded
    const w = Math.round(tape.lengthPx * scale);
    ctx.strokeStyle = 'rgba(0, 0, 0, 0.35)';
    ctx.lineWidth = 1;
    ctx.beginPath();
    if (tape.round) ctx.ellipse(w / 2, canvas.height / 2, w / 2 - 0.5, canvas.height / 2 - 0.5, 0, 0, 2 * Math.PI);
    else ctx.rect(0.5, 0.5, Math.min(w, canvas.width) - 1, canvas.height - 1);
    ctx.stroke();
    if (canvas.width > w) {
      ctx.fillStyle = 'rgba(198, 40, 40, 0.3)';
      ctx.fillRect(w, 0, canvas.width - w, canvas.height);
    }
  }
}

/** A small PNG data URL of the bitmap, for lists. */
export function thumbnail(bitmap, height = 36) {
  const scale = Math.min(1, height / Math.max(1, bitmap.height));
  const canvas = document.createElement('canvas');
  canvas.width = Math.max(1, Math.round(bitmap.width * scale));
  canvas.height = Math.max(1, Math.round(bitmap.height * scale));
  const full = document.createElement('canvas');
  full.width = Math.max(1, bitmap.width);
  full.height = Math.max(1, bitmap.height);
  const fctx = full.getContext('2d');
  const img = fctx.createImageData(full.width, full.height);
  for (let i = 0; i < bitmap.data.length; i++) {
    const v = bitmap.data[i] ? 0 : 255;
    img.data.set([v, v, v, 255], i * 4);
  }
  fctx.putImageData(img, 0, 0);
  const ctx = canvas.getContext('2d');
  ctx.drawImage(full, 0, 0, canvas.width, canvas.height);
  return canvas.toDataURL('image/png');
}

function hex(color) {
  const m = /^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(color) || [0, '00', '00', '00'];
  return [1, 2, 3].map((i) => parseInt(m[i], 16));
}
