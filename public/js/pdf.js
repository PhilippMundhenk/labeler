// PDF pages as pictures, with pdf.js (public/lib, Apache-2.0). Loaded only when a PDF is used.

let lib = null;

async function pdfjs() {
  if (!lib) {
    lib = await import('../lib/pdf.min.mjs');
    lib.GlobalWorkerOptions.workerSrc = new URL('../lib/pdf.worker.min.mjs', import.meta.url).href;
  }
  return lib;
}

/** Resolution PDF pages are drawn at: enough for codes and for 300 dpi DK labels. */
export const PDF_DPI = 300;

/**
 * Opens a PDF.
 * @param {ArrayBuffer} bytes
 * @returns {Promise<{pages: number, render: (n: number) => Promise<{canvas: HTMLCanvasElement, widthMm: number, heightMm: number}>}>}
 */
export async function openPdf(bytes) {
  const { getDocument } = await pdfjs();
  let doc;
  try {
    doc = await getDocument({ data: new Uint8Array(bytes), isEvalSupported: false }).promise;
  } catch (e) {
    throw new Error(e && e.name === 'PasswordException' ? 'the PDF is protected by a password' : 'this is not a PDF that can be read', { cause: e });
  }
  const rendered = new Map();
  return {
    pages: doc.numPages,
    render(n) {
      if (!rendered.has(n)) rendered.set(n, renderPage(doc, n));
      return rendered.get(n);
    },
  };
}

async function renderPage(doc, n) {
  const page = await doc.getPage(n);
  const viewport = page.getViewport({ scale: PDF_DPI / 72 });
  const canvas = document.createElement('canvas');
  canvas.width = Math.ceil(viewport.width);
  canvas.height = Math.ceil(viewport.height);
  const ctx = canvas.getContext('2d', { willReadFrequently: true });
  ctx.fillStyle = '#fff';
  ctx.fillRect(0, 0, canvas.width, canvas.height);
  await page.render({ canvasContext: ctx, canvas, viewport }).promise;
  return { canvas, widthMm: (viewport.width / PDF_DPI) * 25.4, heightMm: (viewport.height / PDF_DPI) * 25.4 };
}

/** A cut-out [left, top, width, height] in mm of a rendered page as a PNG data URL. */
export function cutOut(page, crop) {
  const k = PDF_DPI / 25.4;
  const [x, y, w, h] = crop.map((v) => Math.round(v * k));
  const canvas = document.createElement('canvas');
  canvas.width = Math.max(1, w);
  canvas.height = Math.max(1, h);
  const ctx = canvas.getContext('2d');
  ctx.fillStyle = '#fff';
  ctx.fillRect(0, 0, canvas.width, canvas.height);
  ctx.drawImage(page.canvas, x, y, w, h, 0, 0, w, h);
  return canvas.toDataURL('image/png');
}
