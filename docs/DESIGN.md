# Design

Status date: 2026-11-09

## Goal

Print labels on a P-touch printer from a phone or computer in the house, with a preview that is
exactly the printout, without installing anything on the client and with as little as possible on
the small computer the printer hangs on.

## How it works

```
 Browser                                            Raspberry Pi
 ───────────────────────────────────────────        ──────────────────────────────────────────
 editor (main.js) ── label model (label.js)          public/api.php ── src/Api.php
        │                                                │  status:  ptouch-print --version
        ▼                                                │           ptouch-print --info
 render.js: one canvas per block at the tape's           │  print:   checks the PNG (Png.php),
 pixel height and dpi ─▶ black/white bitmap              │           writes a temporary file,
 (bitmap.js; qr.js, code128.js draw directly)            │           ptouch-print [--copies n]
        │                                                │           [--chain] [--precut]
        ▼                                                │           --image label.png
 png.js: 1-bit palette PNG ── POST JSON ───────────────▶ │  (proc_open with an argument list,
                                                         │   no shell; output in the print log)
 preview canvas (tape colour from --info) ◀── status ─── │
```

What the label is printed on comes from `media.js`: P-Touch tape (height from the tape width,
length from the content) or Brother DK media with the `ql` driver: a continuous roll behaves like
tape with a shortest label, a die-cut label has a fixed length, and content longer than that is
flagged instead of cut off. Without a printer, the same list lets the user design for any tape or
DK media.

PDFs (postage, parcel labels) are drawn in the browser too, with pdf.js (`public/lib`, loaded
only when a PDF is opened, [ADR 0010](adr/0010-pdf-in-the-browser.md)): `pdf.js` renders a page
at 300 dpi, `crop.js` finds the part with a code on it, and the image block keeps that cut-out
as its picture, with the page and the cut-out in mm so it can print at its original size.

Icons are searched and downloaded by the browser from an Iconify API (`icon_api`); the SVG of
the chosen icon is stored in the label and rendered like an image, so neither the Pi nor printing
depend on that service.

Server side, `src/`:

| File | Does |
| --- | --- |
| `bootstrap.php` | loads the classes and `Config` for `public/api.php` |
| `Api.php` | the JSON API ([API.md](API.md)): routing, access (token, password), checks, answers |
| `Config.php` | settings: defaults, `config.php`, `LABELER_*` environment variables |
| `Driver.php` | what the API needs from a printer: version, features, printers, info, print ([ADR 0007](adr/0007-printer-drivers.md)) |
| `Drivers.php` | creates the driver named by `printer_driver` |
| `Target.php` | one printer of the interface: id, name, a driver or a printer agent |
| `Targets.php` | the printers from `printers`, `printer_url` or `printer_driver` ([ADR 0009](adr/0009-several-printers.md)) |
| `PtouchPrint.php` | the `ptouch` driver: runs ptouch-print, reads its version, `--help` and `--info`, explains printer errors |
| `QlRaster.php` | Brother's QL raster protocol: DK media and models, the print job, the status answer |
| `QlPrint.php` | the `ql` driver: finds QL printers in `/dev/usb` and sysfs, asks for the status, prints ([ADR 0008](adr/0008-ql-raster-in-php.md)) |
| `UnknownDriver.php` | stands in for a misspelt `printer_driver`: the status says so, nothing prints |
| `Process.php` | starts a program with an argument list (no shell) and a time limit |
| `Png.php` | checks an uploaded label PNG (size, height against the tape) |
| `Log.php` | the print log in the data folder |
| `Labels.php` | labels saved on the server (`labels.json`, file lock, limits) |
| `Settings.php` | settings the interface changes itself (setup assistant), `settings.json` in the data folder |
| `Ssh.php` | SSH to printer computers with OpenSSH (key, known hosts, password through SSH_ASKPASS) |
| `Setup.php` and `setup-worker.php` | the setup assistant: probe, plan, upload, install, register printers ([ADR 0011](adr/0011-setup-assistant.md)) |
| `Tar.php` | a tar archive in memory: the agent's files for the upload |
| `Session.php` | the login cookie (HMAC-signed, no server-side state) |
| `Remote.php` | HTTP client for a printer agent (`printer_url`) |
| `Response.php` | an HTTP answer (status, headers, body) |
| `StaticFiles.php` and `router.php` | caching and compression for PHP's built-in server |

The browser does all the drawing (ADR [0001](adr/0001-render-in-the-browser.md)). The server knows
nothing about fonts, QR codes or layout; it answers a few questions: what is attached (`status`,
`printers`), print this image (`print`), which fonts are in the folder (`fonts`, `font`), what
happened (`log`), and keeps saved labels (`labels`); [API.md](API.md) lists all actions.

Split setup ([ADR 0006](adr/0006-printer-agent.md)): the interface can forward `status`, `print`
and `log` to a printer agent elsewhere (`printer_url`), which is the same API without the
interface, protected by an access token. The browser still renders; the interface checks the
request; the agent checks the PNG against its tape and prints.

## ptouch-print versions

Labeler only uses options that exist in every version since 1.5 (`--info`, `--version`, `--image`)
and adds the others when `--version` says they are there.

| Version | Date | Matters for Labeler |
| --- | --- | --- |
| 1.5 | 2021-10 | `--info` without printer width; `--text a b` takes several lines. No `--copies`: Labeler runs ptouch-print once per copy. |
| 1.6 | 2024-10 | `--copies`, `--chain`, `--force-tape-width`; `--info` shows colour names (`01 (White)`). |
| 1.7 | 2025-08 | argp command line: positional arguments are rejected, so `--text "a" "b"` fails with "No arguments supported" (what broke the first version of Labeler); second line is `--newline`. `--info` adds the printer width. |
| 1.8 | 2026-03 | `--precut`, `--align`, `--timeout`; hex values with `0x`; PNG resolution 180 dpi. `--precut` sends `ESC i M 0x40`, which Brother's raster command reference defines as **auto cut**; Labeler calls it that. Without it, the printer's own cut setting applies. |
| 1.9 | 2026-09 | `printer has N dpi` line (360 dpi printers), `--serial`, `--list-connected`, serial in the USB message. |

`ptouch-print --image` prints black for palette colour 1 when it is darker than colour 0. A
true-colour PNG loads without an error but prints garbage, so the browser writes a 1-bit palette
PNG and the server refuses anything else. The image may not be higher than the tape's pixel
width (`maximum printing width for this tape`); it is centred on the print head.

The contract test ([DEVELOPMENT.md](DEVELOPMENT.md#contract-test)) builds versions 1.6 to 1.9 from
the upstream sources and checks all of this on every change; a weekly job does the same with the
upstream main branch.

## Decisions

See the [architecture decision records](adr/README.md):

1. [0001](adr/0001-render-in-the-browser.md) Labels are rendered in the browser and printed as a 1-bit PNG.
2. [0002](adr/0002-plain-php-no-build.md) Plain PHP and ES modules, no framework, no build step, no runtime dependencies.
3. [0003](adr/0003-simulated-printer.md) Tests run against a simulated ptouch-print; a contract test pins the simulator to the real tool.
4. [0004](adr/0004-php-built-in-server.md) PHP's built-in server under systemd is the default deployment.
5. [0005](adr/0005-labels-in-the-browser.md) Saved labels live in the browser's storage.
6. [0006](adr/0006-printer-agent.md) A printer agent with an access token lets the interface run elsewhere.
7. [0007](adr/0007-printer-drivers.md) Printers are drivers behind one small interface, chosen in the config.
8. [0008](adr/0008-ql-raster-in-php.md) Brother QL printers are driven in PHP through the kernel's USB printer device.
9. [0009](adr/0009-several-printers.md) One interface serves several printers of different kinds, picked per request.
10. [0010](adr/0010-pdf-in-the-browser.md) PDFs are read in the browser with a bundled pdf.js; only the cut-out is kept.
11. [0011](adr/0011-setup-assistant.md) The interface sets up printer computers itself, over SSH.

## Limits and open questions

- Tested against the simulator and real ptouch-print builds without a printer; real printers are
  the user's test.
- Text is drawn with the browser's fonts, so the same label can differ slightly between devices
  when a font is missing on one of them. Fonts in the server's `fonts/` folder avoid that.
- Anti-aliased text is cut at 50 % grey. Very small text (below about 6 pt at 180 dpi) is better
  set in bold.
- A P-touch printer cannot be switched on over USB (no such command in Brother's raster command
  reference; USB remote wakeup only goes from the device to the host). Labeler explains a printer
  that switched itself off; INSTALL.md lists what helps.
- Several printers on one computer need ptouch-print 1.9 (`--list-connected`, `--serial`); the browser picks one, the `serial` setting is the default. Printers on different computers each need a printer agent; one interface talks to one agent.
