// Postage and parcel labels from an A4 PDF (#152): the code part is found and cut out, it can be
// adjusted, printed at original size, and dropped onto the page. The PDF is made up (make-pdf.js).
import { writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { test, expect, settled, previewSize, qlPrinted } from './fixtures.js';
import { QL_PORT, RUN } from '../../playwright.config.js';
import { postagePdf, STAMP, PARCEL } from './make-pdf.js';

const PDF = resolve(RUN, 'postage.pdf');

test.beforeAll(() => writeFileSync(PDF, postagePdf()));

async function cutOut(page) {
  return page.evaluate(() => window.labeler.state.label.blocks.find((b) => b.type === 'image').pdf);
}

function near(crop, rect, pad, tolerance) {
  const want = [rect.x - pad, rect.y - pad, rect.w + 2 * pad, rect.h + 2 * pad];
  crop.forEach((v, i) => expect(Math.abs(v - want[i]), `cut-out ${crop} near ${want}`).toBeLessThanOrEqual(tolerance));
}

async function openPdf(page) {
  await page.locator('.block textarea').first().fill('');
  await page.locator('[data-add="image"]').click();
  await page.locator('.block[data-type="image"] input[type="file"]').setInputFiles(PDF);
  await expect(page.locator('.block[data-type="image"] .pdf-cut')).toBeVisible();
  await settled(page);
}

test.describe('on a Brother QL with 62 mm DK labels', () => {
  test.use({ baseURL: `http://127.0.0.1:${QL_PORT}` });

  test('the stamp between the crop marks is found and printed at original size', async ({ page }) => {
    await page.goto('/');
    await expect(page.locator('#status')).toHaveAttribute('data-state', 'ok');
    await openPdf(page);
    const pdf = await cutOut(page);
    expect([pdf.page, pdf.pages, pdf.trueSize, pdf.dpi]).toEqual([1, 2, true, 300]);
    expect(pdf.pageMm).toEqual([210, 297]);
    near(pdf.crop, STAMP, 0, 1.5);
    await expect(page.locator('[data-pdf-act="next"]')).toBeDisabled(); // the instructions are no match
    expect(await page.evaluate(() => window.labeler.state.errors)).toEqual({});
    const size = await previewSize(page);
    // 90 × 50 mm at 300 dpi: as long as on the page, plus 2 mm margins and the 2 mm gap after the
    // empty text block
    const extra = size.width - Math.round((pdf.crop[2] / 25.4) * 300);
    expect(extra).toBeGreaterThanOrEqual(65);
    expect(extra).toBeLessThanOrEqual(78);
    expect(size.black).toBeGreaterThan(5000);
    await page.locator('#print').click();
    await expect(page.locator('.toast.ok').last()).toContainText('printed');
    const [label] = qlPrinted();
    expect(label.black).toBe(size.black);
  });

  test('page 2: the parcel label in its frame; too big at original size; adjusting by hand', async ({ page }) => {
    await page.goto('/');
    await openPdf(page);
    await page.locator('.block[data-type="image"] select[data-pdf="page"]').selectOption('2');
    await expect.poll(async () => (await cutOut(page)).page).toBe(2);
    await settled(page);
    near((await cutOut(page)).crop, PARCEL, 2, 2);
    const error = page.locator('.block[data-type="image"] .block-error');
    await expect(error).toContainText('At original size the cut-out is');
    await page.locator('.block[data-type="image"] input[data-k="rotate"][value="90"]').check({ force: true });
    await expect(error).toContainText('mm wide, the tape takes');
    await page.locator('.block[data-type="image"] input[data-pdf="trueSize"]').uncheck();
    await settled(page);
    await expect(error).toBeEmpty();

    // by hand: 40 mm high from the top of the frame
    const height = page.locator('.block[data-type="image"] input[data-pdf-crop="3"]');
    await height.fill('40');
    await height.dispatchEvent('change');
    await expect.poll(async () => (await cutOut(page)).crop[3]).toBe(40);
    await page.locator('.block[data-type="image"] input[data-pdf-crop="0"]').fill('-10');
    await page.locator('.block[data-type="image"] input[data-pdf-crop="0"]').dispatchEvent('change');
    await expect.poll(async () => (await cutOut(page)).crop[0]).toBe(0);

    // after a reload the cut-out stays, changing it needs the PDF again
    await page.locator('[data-pdf-act="find"]').click();
    await expect.poll(async () => (await cutOut(page)).crop[3]).toBeGreaterThan(100);
    await page.reload();
    await settled(page);
    await expect(page.locator('.block[data-type="image"] .pdf-cut .hint')).toHaveText('Open the PDF again to change the cut-out.');
    await expect(page.locator('[data-pdf-act="find"]')).toBeDisabled();
    expect((await previewSize(page)).black).toBeGreaterThan(0);
  });

  test('a PDF dropped onto the page becomes a cut-out', async ({ page }) => {
    await page.goto('/');
    await settled(page);
    const bytes = [...postagePdf()];
    await page.evaluate((data) => {
      const transfer = new DataTransfer();
      transfer.items.add(new File([new Uint8Array(data)], 'postage.pdf', { type: 'application/pdf' }));
      document.dispatchEvent(new DragEvent('drop', { dataTransfer: transfer, bubbles: true, cancelable: true }));
    }, bytes);
    await expect(page.locator('.block[data-type="image"] .pdf-cut')).toBeVisible();
    near((await cutOut(page)).crop, STAMP, 0, 1.5);
    await expect(page.locator('.block[data-type="image"] .hint').first()).toHaveText('postage.pdf');
  });

  test('a file that is no PDF is reported', async ({ page }) => {
    await page.goto('/');
    await page.locator('[data-add="image"]').click();
    await page.locator('.block[data-type="image"] input[type="file"]').setInputFiles({ name: 'broken.pdf', mimeType: 'application/pdf', buffer: Buffer.from('not a pdf') });
    await expect(page.locator('.toast.bad')).toHaveText('broken.pdf: this is not a PDF that can be read');
  expect(await page.evaluate(() => window.labeler.state.label.blocks.find((b) => b.type === 'image').pdf)).toBeNull();
  });
});

test('on 12 mm tape the stamp does not fit at original size', async ({ page }) => {
  await page.goto('/');
  await expect(page.locator('#status')).toHaveAttribute('data-state', 'ok');
  await openPdf(page);
  await expect(page.locator('.block[data-type="image"] .block-error')).toContainText('the tape takes 10.7 mm');
  await page.locator('.block[data-type="image"] input[data-pdf="trueSize"]').uncheck();
  await settled(page);
  await expect(page.locator('.block[data-type="image"] .block-error')).toBeEmpty();
  const size = await previewSize(page);
  expect(size.height).toBe(76);
});
