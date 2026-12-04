# <img src="public/icon.svg" alt="" width="48" height="48" align="absmiddle"> Labeler

Design and print labels on a Brother P-touch or QL printer from any browser on your network: text in
any font, thousands of icons, QR codes, barcodes and images, with a live preview that shows exactly what the printer
will print.

[![CI](https://github.com/PhilippMundhenk/labeler/actions/workflows/ci.yml/badge.svg)](https://github.com/PhilippMundhenk/labeler/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

![The editor with a label of a logo, two lines of text and a QR code](docs/screenshots/editor.png)

Labeler is a small web front end for [ptouch-print](https://git.familie-radermacher.ch/linux/ptouch-print.git)
by Dominic Radermacher, which does the actual talking to the printer over USB. It is made for a
Raspberry Pi Zero next to the printer: a few PHP files and static pages, no database, no build
step. The label is drawn in your browser, so the Pi only passes it on. The interface can also run
in Docker on a server, with only a small printer agent next to the printer.

> Labeler is an independent open-source project. It has no relation to Brother Industries and is
> neither endorsed nor supported by them. "Brother" and "P-touch" only say which printers it
> works with.

**Works with:** the P-touch printers ptouch-print supports (`ptouch-print --list-supported`), for
example PT-P700, PT-P750W, PT-H500, PT-D600, PT-P300BT and PT-P900W, with ptouch-print 1.5 or
newer. Tape from 3.5 to 36 mm, 180 and 360 dpi.

**Brother QL printers** (DK labels) work without ptouch-print: Labeler speaks their raster
protocol itself, in PHP, through the USB printer device (`printer_driver` `ql`, chosen by the
install script when a QL printer is plugged in). Continuous DK rolls of 12, 29, 38, 50, 54 and 62
mm, die-cut DK labels (17 × 54, 17 × 87, 23 × 23, 29 × 42, 29 × 90, 38 × 90, 39 × 48, 52 × 29,
54 × 29, 60 × 86, 62 × 29, 62 × 100 mm) and round ones (12, 24, 58 mm), 300 dpi; 102 mm media on
the wide models. Expected to work: QL-500, 550, 560, 570, 580N, 600, 650TD, 700, 710W, 720NW, 800,
810W, 820NWB, 1050, 1060N, 1100, 1110NWB and 1115NWB over USB (black only; the network and
two-colour printing are not supported). The print jobs are checked byte for byte against
[brother_ql](https://github.com/LunarEclipse363/brother_ql_next) in CI; **tested on a printer:
none yet** — the QL-570 is the test device; please report how yours does.

![A shipping label on a 62 × 100 mm DK label, with the QL-570 in the status badge](docs/screenshots/dk-labels.png)

## Features

- **Live preview** at the printer's resolution, in the colours of the inserted tape; a small
  floating copy of the label stays in view while you edit further down (can be switched off).
- **Blocks** side by side on one label: text, icon, QR code, Code 128 barcode, image, space.
  Drag them into order, duplicate and remove them; drop image files onto the page to add them.
- **Icons** with search: about 7,400 [Material Design Icons](https://pictogrammers.com/library/mdi/)
  and 3,500 brand logos from [Simple Icons](https://simpleicons.org/), loaded on demand from the
  [Iconify API](https://iconify.design/); the chosen icon is stored in the label. The search goes
  from the browser to that service; your own Iconify server or none can be set (`icon_api`).
- **Text**: one to several lines, any font (built-in list, fonts you put on the Pi, or the fonts of
  your computer in Chrome and Edge), automatic or fixed size, a size per line, bold, italic,
  underline, letter spacing, alignment, white on black.
- **QR codes** for links, text, Wi-Fi access, contacts, e-mail and phone numbers, with selectable error correction, **barcodes** (Code 128, EAN-13, UPC-A, Code 39) with or without text below.
- **Placeholders**: {date}, {time} and a counter {n} that gives every copy its own number.
- **Batch printing**: paste a list or load a CSV file and print one label per row, with {1} or
  {column name} in any block.
- **Images** (PNG, JPEG, SVG): black and white or dithered, adjustable threshold, invert.
- **Postage and parcel labels from a PDF**: drop the A4 PDF of a stamp or parcel label bought
  online; Labeler finds the part with the code (between the crop marks, or the code with its text
  or frame), cuts it out and prints it at its original size. The cut-out, the page and the next
  match on a page with several can be changed by hand. Whether a stamp or label printed this way
  is accepted is up to the carrier; original size and a 300 dpi QL printer are the safe choice.
- **Rotation** of text, barcodes, images and icons by 90, 180 or 270 degrees, e.g. for folder
  spines and shelf edges.
- **Layout**: margins, gap, minimum length with position, frame, cut marks, cable flags (content on both sides of a cable), mirrored for clear tape.
- **Printing**: copies, chain printing and auto cut where the installed ptouch-print and the
  printer support them; half cut, margin, cut after every n labels and high resolution with
  [patched ptouch-print](docs/PTOUCH-PRINT.md); download the label as PNG.
- **Several printers** on one computer (ptouch-print 1.9): pick one in the printer details.
- **Setup assistant**: *Set up printers…* asks for the computer the printer is plugged into
  (host, user, password), connects over SSH, looks at what is there (printers plugged in, agent,
  drivers) and installs or fixes what is missing: the printer agent in the interface's own
  version, ptouch-print, the QL driver, printer access, the service. Its printers appear in the
  interface. *Check again* later compares a computer with what it should have, e.g. after you
  plug in a second printer. No SSH by hand; passwords are not stored (see SECURITY.md).
- **P-touch and QL side by side**: with both kinds configured (`ptouch,ql`, or a list of printers
  and printer agents), a picker in the bar shows every printer with its state and media; the label
  follows the chosen printer's tape or DK media, and one printer prints while the other does too.
- **Printer status** with tape width and colour, clear messages for a missing printer, missing
  tape, open cover, cutter jam, overheating, weak batteries, P-Lite mode or missing USB permissions,
  a check after every print job (ptouch-print itself does not notice a jam during printing), a hint
  when the printer switched itself off, and a log of the last print jobs.
- **Templates** to start from: asset tag with numbered QR code, Wi-Fi guest access, cable label,
  folder spine, address, name tag, shelf label with barcode; for DK media an address label, a
  shipping label and a dated note.
- **DK labels** on Brother QL printers: the label takes the size of the inserted DK media; on a
  continuous roll it grows with the content, on die-cut labels it has their size, and content that
  does not fit is marked instead of cut off.
- **Undo and redo** for every change, also with Ctrl+Z and Ctrl+Shift+Z.
- **Recent prints** with a small picture of each label, to load or print again.
- **Saved labels** in the browser, or with *On the server* checked on the server, shared by phone
  and computer; the current label is kept between visits.
- **15 languages**: English, 中文, हिन्दी, Español, العربية, Français, বাংলা, Português, Русский,
  Bahasa Indonesia, اردو, Deutsch, 日本語, मराठी, తెలుగు (translated by machine,
  [corrections welcome](docs/DEVELOPMENT.md#translations)); optional password, light and dark mode,
  works on phones, can be added to the home screen.

## Try it in Docker

```sh
docker run --rm -p 8080:8080 -e LABELER_DEMO=1 ghcr.io/philippmundhenk/labeler
```

opens a demo with a simulated printer at <http://localhost:8080/>. For real use, run the interface
in Docker on your server with [`docker-compose.yml`](docker-compose.yml) and the printer on a small
computer with the printer agent (below); or pass the USB bus when the printer hangs on the Docker
host. Details: [docs/DOCKER.md](docs/DOCKER.md).

## Quick start on a Raspberry Pi

One command sets up everything (ptouch-print, PHP, Labeler, printer access, service) and updates
an existing installation when run again:

```sh
curl -fsSL https://raw.githubusercontent.com/PhilippMundhenk/labeler/main/deploy/install.sh | sudo sh
```

It only downloads what the device needs: a ready-made ptouch-print (one file, no compiler or
libraries; it is built from the sources only on other systems) and PHP. Options, such as
`--port 80`, go after `sh -s --`:
`curl ... | sudo sh -s -- --port 80`; all of them: `sh -s -- --help`.
Rather read the script first? `curl -fsSLO https://raw.githubusercontent.com/PhilippMundhenk/labeler/main/deploy/install.sh`,
`less install.sh`, `sudo sh install.sh`. In a clone of this repository, `sudo sh deploy/install.sh`
installs the clone.
With a Brother QL printer plugged in, the script picks the `ql` driver and installs no
ptouch-print at all; `--driver ql` or `--driver ptouch` chooses explicitly.
To remove it again: `... | sudo sh -s -- --uninstall` ([docs/INSTALL.md](docs/INSTALL.md#uninstalling)).

Or by hand:

1. Install PHP (`sudo apt install php-cli`) and ptouch-print: download the file for your system
   (`armv6` for 32-bit Raspberry Pi OS on any Pi, `arm64` for 64-bit) from the
   [ptouch-print builds](https://github.com/PhilippMundhenk/labeler/releases/tag/ptouch-print-v1.9)
   to `/usr/local/bin/ptouch-print` and make it executable, or build it from its sources:
   [docs/INSTALL.md](docs/INSTALL.md#1-ptouch-print).
2. Download `labeler-<version>.zip` from the [releases page](https://github.com/PhilippMundhenk/labeler/releases)
   and unpack it to `/opt/labeler`.
3. Allow the service to use the printer and start it:

   ```sh
   sudo useradd --system --groups lp labeler
   sudo cp /opt/labeler/deploy/99-labeler-ptouch.rules /etc/udev/rules.d/
   sudo udevadm control --reload-rules        # then unplug and plug in the printer
   sudo cp /opt/labeler/deploy/labeler.service /etc/systemd/system/
   sudo systemctl enable --now labeler
   ```

4. Open `http://<raspberry-pi>:8080/`. The badge in the top right corner shows the printer and the
   tape; click it for details and the print log.

### Printer on another computer

The printer can hang on a small computer anywhere in the house while the interface runs on a
server, for example in Docker. On the computer with the printer, install only the printer agent
(the API, protected by an access token it generates):

```sh
curl -fsSL https://raw.githubusercontent.com/PhilippMundhenk/labeler/main/deploy/install.sh | sudo sh -s -- --agent
```

On a Pi Zero this takes a few minutes, most of it for installing PHP; the agent needs nothing
else. By hand: steps 1 and 3 of the quick start with `labeler-agent-<version>.zip` in
`/opt/labeler-agent` and `deploy/labeler-agent.service`, and a `config.php` with
`'token' => '<a long random string>'` ([docs/INSTALL.md](docs/INSTALL.md#printer-agent-printer-and-interface-on-different-computers)).

It prints the two settings for the interface: `LABELER_PRINTER_URL=http://<pi>:8631` and
`LABELER_PRINTER_TOKEN=...`. Status, printing and the print log then go through the agent.

Already running a web server with PHP? Point it at `/opt/labeler/public` instead of step 3's
service; [docs/INSTALL.md](docs/INSTALL.md) has nginx and lighttpd examples, updates and
troubleshooting.

## Configuration

Nothing needs to be configured. To change a setting, copy `config.example.php` to `config.php`, or
set the environment variable (in `labeler.service`: `Environment=`).

| Setting | Variable | Default | Purpose |
| --- | --- | --- | --- |
| `printer_driver` | `LABELER_PRINTER_DRIVER` | `ptouch` | Printer driver: `ptouch` for P-Touch printers through ptouch-print, `ql` for Brother QL printers on DK labels, `ptouch,ql` for one of each in the same interface |
| `printers` | `LABELER_PRINTERS` (JSON) | empty | Several printers with names: each a driver with its own `ptouch_bin`, `serial`, `ql_device`, or a printer agent (`url`, `token`, `printer`); see `config.example.php` |
| `ql_device` | `LABELER_QL_DEVICE` | empty | `ql`: the printer's device, e.g. `/dev/usb/lp0`; empty: the first Brother QL found |
| `ptouch_bin` | `LABELER_PTOUCH_BIN` | `ptouch-print` | ptouch-print program, name or full path |
| `timeout` | `LABELER_TIMEOUT` | `60` | Seconds a print job may take |
| `serial` | `LABELER_SERIAL` | empty | USB serial of the printer to use when several are attached (ptouch-print 1.9) |
| `data_dir` | `LABELER_DATA_DIR` | `./data` | Writable folder for the print log; empty switches the log off |
| `fonts_dir` | `LABELER_FONTS_DIR` | `./fonts` | `.ttf`, `.otf`, `.woff`, `.woff2` files for the font list |
| `max_upload_bytes` | `LABELER_MAX_UPLOAD_BYTES` | `2000000` | Largest label image |
| `max_copies` | `LABELER_MAX_COPIES` | `50` | Most copies per print |
| `log_entries` | `LABELER_LOG_ENTRIES` | `50` | Entries kept in the print log |
| `token` | `LABELER_TOKEN` | empty | Access token for the API (`Authorization: Bearer`); set by `install.sh --agent` |
| `printer_url` | `LABELER_PRINTER_URL` | empty | Printer agent to print with, e.g. `http://printer-pi:8631`; empty prints on this computer |
| `printer_token` | `LABELER_PRINTER_TOKEN` | empty | Access token of that agent |
| `icon_api` | `LABELER_ICON_API` | `https://api.iconify.design` | Iconify API the browser searches icons with; your own Iconify server, or empty to switch icons off |
| `allowed_hosts` | `LABELER_ALLOWED_HOSTS` | empty | Without password and token the API answers only by IP address, `localhost` or a local name (`labeler`, `*.local`, `*.lan`, `*.home.arpa`, `*.internal`); further names, comma-separated, e.g. behind a reverse proxy; `*` for all |
| `password` | `LABELER_PASSWORD` | empty | Password for the interface, plain or a `password_hash()` hash; empty: no login |
| `setup_assistant` | `LABELER_SETUP_ASSISTANT` | `true` | The setup assistant that sets up printer computers over SSH; `false` switches it off |

Without a password, anyone who can open the page can print. On a home network that is usually
fine; otherwise set `password`. See [SECURITY.md](SECURITY.md).

## Screenshots

| Phone | No printer attached | Printer details and print log |
| --- | --- | --- |
| ![Phone](docs/screenshots/phone.png) | ![No printer](docs/screenshots/no-printer.png) | ![Details](docs/screenshots/details.png) |

Dark mode and more: [docs/screenshots.md](docs/screenshots.md).

## Documentation

- [docs/INSTALL.md](docs/INSTALL.md): installing ptouch-print and Labeler, the printer agent, web
  servers, updates, troubleshooting.
- [docs/DOCKER.md](docs/DOCKER.md): the container image, demo mode, printer agent or USB.
- [docs/API.md](docs/API.md): the JSON API of the interface and the printer agent, e.g. to print from scripts.
- [docs/PTOUCH-PRINT.md](docs/PTOUCH-PRINT.md): ptouch-print with Labeler's patches (half cut, margin, cut every n labels, high resolution).
- [docs/DESIGN.md](docs/DESIGN.md): how it works, ptouch-print versions, and the
  [architecture decision records](docs/adr/README.md).
- [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md): tests (simulated printer, browser tests, contract
  test against the real ptouch-print), coverage, releases.
- [docs/BRANDING.md](docs/BRANDING.md): name, colours and components.
- [CHANGELOG.md](CHANGELOG.md): what changed in each release.

Questions and problems: [GitHub issues](https://github.com/PhilippMundhenk/labeler/issues).

## License

Labeler itself: [MIT](LICENSE).

Third-party software, by how it reaches you:

| Software | License | How |
| --- | --- | --- |
| [qrcode-generator](https://github.com/kazuhikoarase/qrcode-generator) by Kazuhiko Arase | MIT ([text](public/lib/qrcode-LICENSE.txt)) | bundled as `public/lib/qrcode.mjs`; "QR Code" is a registered trademark of DENSO WAVE INCORPORATED |
| [pdf.js](https://github.com/mozilla/pdf.js) 6.5.438 by Mozilla | Apache-2.0 ([text](public/lib/pdfjs-LICENSE.txt)) | bundled as `public/lib/pdf.min.mjs` and `pdf.worker.min.mjs` (legacy build), loaded only when a PDF is opened |
| [ptouch-print](https://git.familie-radermacher.ch/linux/ptouch-print) by Dominic Radermacher | GPL-3.0 | a separate program Labeler runs; in the container image, the ready-made builds and, patched, in [the fork](https://github.com/PhilippMundhenk/ptouch-print) |
| libusb, libgd, libpng, zlib, musl | LGPL-2.1, GD, libpng, zlib, MIT | inside the ready-made ptouch-print builds ([NOTICE](tools/ptouch-build/NOTICE.md)) |
| PHP and the Debian packages of the image | their own licenses (PHP License, GPL, ...) | in the container image, from Debian; sources at [sources.debian.org](https://sources.debian.org) |
| [Material Design Icons](https://pictogrammers.com/library/mdi/) | Apache 2.0 | fetched from the Iconify API when chosen, not shipped |
| [Simple Icons](https://simpleicons.org/) | CC0 1.0; the logos are trademarks of their owners | fetched from the Iconify API when chosen, not shipped |
| [Iconify API](https://iconify.design/) | MIT (the server software) | a public service the browser asks; `icon_api` points elsewhere or switches it off |

The test and build tools in `package.json` and `composer.json` (PHPUnit, Playwright, ESLint, axe,
zxing, c8) are only used for development and are not part of the release.

ptouch-print is not part of Labeler: Labeler runs it as a separate program. It is © Dominic
Radermacher under the GPL-3.0. The ready-made ptouch-print builds and the copy in the container
image come with their license and their exact sources (next to the builds, and in
`/usr/share/doc/ptouch-print` in the image); the patches in `tools/ptouch-patches` are GPL-3.0
as well. [tools/ptouch-build/NOTICE.md](tools/ptouch-build/NOTICE.md) lists every component of
the builds and its license.
