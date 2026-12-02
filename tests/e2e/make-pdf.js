// A made-up A4 PDF like the postage and parcel labels bought online (#152), drawn from scratch:
// no real stamp, code or address. Page 1: a stamp with a code, text and four crop marks, and a
// paragraph of instructions; page 2: a parcel label in a frame, without crop marks.

const PT = 72 / 25.4; // PDF points per mm
const PAGE = [595.28, 841.89];

/** Where things are, in mm from the top left of the page. */
export const STAMP = { x: 25, y: 35, w: 90, h: 50 }; // between the crop marks
export const PARCEL = { x: 20, y: 20, w: 100, h: 150 }; // the frame

// drawing operators, in mm from the top left
const y = (mm) => (PAGE[1] - mm * PT).toFixed(2);
const x = (mm) => (mm * PT).toFixed(2);
const rect = (l, t, w, h) => `${x(l)} ${y(t + h)} ${(w * PT).toFixed(2)} ${(h * PT).toFixed(2)} re f`;
const line = (x1, y1, x2, y2) => `${x(x1)} ${y(y1)} m ${x(x2)} ${y(y2)} l S`;
const text = (l, t, size, s) => `BT /F1 ${size} Tf ${x(l)} ${y(t)} Td (${s}) Tj ET`;

/** A Data Matrix like square of modules (only looks like one). */
function code(l, t, n, module) {
  const ops = [];
  for (let r = 0; r < n; r++) {
    for (let c = 0; c < n; c++) {
      if (c === 0 || r === n - 1 || (r === 0 && c % 2 === 0) || (c === n - 1 && r % 2 === 0) || (r * 7 + c * 3) % 5 < 2) {
        ops.push(rect(l + c * module, t + r * module, module, module));
      }
    }
  }
  return ops.join('\n');
}

function cropMark(cx, cy) {
  return [line(cx - 5, cy, cx + 5, cy), line(cx, cy - 5, cx, cy + 5)].join('\n');
}

function page1() {
  const s = STAMP;
  return [
    '0 g 0 G 0.3 w',
    cropMark(s.x, s.y), cropMark(s.x + s.w, s.y), cropMark(s.x, s.y + s.h), cropMark(s.x + s.w, s.y + s.h),
    code(40, 50, 16, 0.9),
    text(58, 53, 11, 'Example Post'),
    text(58, 59, 9, 'EX 01.01.30 1,00'),
    text(58, 64, 9, 'SAMPLE ONLY'),
    text(58, 72, 8, 'XX XXXX XXXX'),
    ...Array.from({ length: 10 }, (_, i) => text(20, 150 + i * 6, 9,
      'Instructions: stick the stamp on the top right of the envelope. This text is not part of the stamp.')),
  ].join('\n');
}

function page2() {
  const p = PARCEL;
  const bars = Array.from({ length: 30 }, (_, i) => (i % 3 === 2 ? '' : rect(30 + i * 1.6, 120, 0.8 + (i % 2) * 0.4, 18))).join('\n');
  return [
    '0 g 0 G 0.4 w',
    `${x(p.x)} ${y(p.y + p.h)} ${(p.w * PT).toFixed(2)} ${(p.h * PT).toFixed(2)} re S`,
    code(30, 30, 20, 1),
    text(60, 40, 12, 'SAMPLE PARCEL'),
    text(60, 48, 10, 'To: Example Name'),
    text(60, 54, 10, 'Example Street 1'),
    bars,
  ].join('\n');
}

/** The PDF as bytes. */
export function postagePdf() {
  const contents = [page1(), page2()];
  const objects = [
    '<< /Type /Catalog /Pages 2 0 R >>',
    `<< /Type /Pages /Kids [${contents.map((_, i) => `${4 + i * 2} 0 R`).join(' ')}] /Count ${contents.length} >>`,
    '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
  ];
  contents.forEach((c, i) => {
    objects.push(`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${PAGE.join(' ')}] /Resources << /Font << /F1 3 0 R >> >> /Contents ${5 + i * 2} 0 R >>`);
    objects.push(`<< /Length ${Buffer.byteLength(c)} >>\nstream\n${c}\nendstream`);
  });
  let pdf = '%PDF-1.4\n';
  const offsets = objects.map((o, i) => {
    const at = Buffer.byteLength(pdf);
    pdf += `${i + 1} 0 obj\n${o}\nendobj\n`;
    return at;
  });
  const xref = Buffer.byteLength(pdf);
  pdf += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n${offsets.map((o) => `${String(o).padStart(10, '0')} 00000 n \n`).join('')}`;
  pdf += `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`;
  return Buffer.from(pdf, 'latin1');
}
