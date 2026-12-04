# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Changed

- Downloads retry instead of failing on the first network hiccup: `install.sh` tries the
  ptouch-print sources five times with growing pauses and aborts stalled transfers, and retries
  its curl and apt downloads; the container images and CI do the same for git, apt, apk, curl, pip
  and npm
- When ptouch-print's upstream server cannot be reached, its release tags (1.5 to 1.9) come from
  the GitHub fork, but only as the commits pinned in `tools/ptouch-fetch.sh` (and `install.sh`);
  the weekly upstream workflow checks the pins against upstream, CI tries the way over the fork
- When the interface cannot use its server (a host name not in `allowed_hosts`, a token the
  browser cannot send, the server unreachable or failing), an overlay blocks the interface with
  the reason and a hint how to fix it, until *Try again* succeeds; the status chip names the
  problem instead of "No printer". When the server is unreachable, *Edit without the server*
  keeps the offline start working (#133)

### Added

- Setup assistant: *Set up printers…* sets up a computer with a printer from the interface over
  SSH: it confirms the host key, installs its own key with the password (not stored), looks at the
  computer (agent, drivers, ptouch-print, Brother printers plugged in, service) and installs or
  fixes what is missing with the interface's own version of the agent and install.sh, then adds
  the computer's printers; *Check again* later, e.g. after plugging in a second printer. Only with
  a password for the interface; a new installation asks for one. Settings written by the
  interface live in `settings.json` in the data folder (`config.php` and the environment win).
  New setting `setup_assistant`; the image and install.sh bring openssh-client (#154)
- Postage and parcel labels from a PDF: an A4 PDF dropped onto the editor (or chosen in an image
  block) is drawn in the browser, and the part with the code is cut out by itself: between the
  four crop marks of a stamp, inside the frame of a parcel label, or the code with the text next
  to it. Page, cut-out (mm) and the next match can be changed; *Original size* prints it as large
  as on the page and says when it does not fit the tape or label. pdf.js is bundled and loaded
  only for PDFs (#152)
- Several printers of different kinds in one interface: `printer_driver` takes `ptouch,ql`, and
  the new setting `printers` lists printers with names, their own settings and printer agents.
  A picker in the bar shows each printer with its state and media, the label follows the chosen
  printer's tape or DK media, a print job stays on the printer it was started on and the other
  printer can print meanwhile; the print log names the printer. API: `printer=<id>`, `overview`.
  `install.sh --driver ptouch,ql`, picked by itself when both kinds are plugged in (#147)
- Installing for Brother QL printers: `install.sh --driver ql` (picked by itself when a QL printer
  is plugged in, kept on updates) writes `printer_driver` to `config.php` and installs no
  ptouch-print; the udev rule covers the USB printer devices of Brother printers. README and
  docs/INSTALL.md say which QL printers and DK media are expected to work (#140)
- The editor for DK media (Brother QL printers): the label is as high as the DK media is wide, at
  300 dpi; on continuous rolls its length follows the content with a shortest label, die-cut
  labels have their fixed size, drawn in the preview, and content that does not fit is flagged and
  not printed. Without a printer, *Design for* lists P-Touch tapes, DK rolls and DK labels.
  Templates for an address label, a shipping label and a dated note; options a QL printer does
  not have (auto cut, half cut, high resolution, margin) are hidden (#139)
- Brother QL printers on DK labels: the new `ql` driver (`printer_driver = ql`) speaks Brother's
  raster protocol itself, in PHP through the USB printer device `/dev/usb/lp*`, without
  ptouch-print, Python or anything else on the Pi. It finds QL printers by their USB description,
  reads media, model and errors from the printer's status (no roll, cover open, cutter jam, ...),
  prints continuous and die-cut DK media with copies, cut every n labels and chain printing, and
  waits for the printer to confirm every page. A simulator (`tools/ql-sim`) imitates the printer;
  a contract test compares the raster jobs with brother_ql's, byte for byte (#138)
- Printer drivers: the API talks to the printer through a small driver interface, chosen with the
  new setting `printer_driver` (default and so far only driver: `ptouch`); the status answer names
  the driver (`driver`, `driver_version`), from the agent when there is one. A misspelt driver
  name is reported in the status instead of printing with something else (#137)
- The release workflow stops before publishing anything unless the tag, `package.json`,
  `package-lock.json`, `Config::VERSION`, the examples in docs/API.md and the newest changelog
  section name the same version, and checks the version inside the zips and the image (#131)

### Fixed

- The container image of a release reported its version as `vX.Y.Z` instead of `X.Y.Z`; images
  from `main` report `X.Y.Z-<commit>` instead of `main` (#131)

## [1.0.0] - 2026-11-09

The first versioned release: Labeler was rewritten from a single PHP page into a label editor.

### Added

- docs/API.md describes the JSON API, e.g. for printing from scripts; a consistency check in CI
  keeps docs and code in step (config keys, API actions, changelog) and runs before every release.
- Translations for the 15 most spoken languages: Chinese (Simplified), Hindi, Spanish, Arabic,
  French, Bengali, Portuguese, Russian, Indonesian, Urdu, Japanese, Marathi and Telugu besides
  English and German, translated by machine and open for review; each language loads only when
  chosen, Arabic and Urdu read right to left (#104).
- Floating mini preview: while the preview is scrolled out of view, a small copy of the label
  floats in the corner; *Floating preview* switches it off (on by default) (#102).
- The ptouch-print patches are also published as a fork,
  <https://github.com/PhilippMundhenk/ptouch-print>; patched sources carry `CHANGES.fork` with the
  dated list of changes (#98).
- `install.sh --uninstall` (`--agent`, `--purge`) removes Labeler or the agent again; manual steps in
  docs/INSTALL.md (#89).
- Half cut, cut after every n labels, the margin before and after a label and high resolution
  (twice the dots along the tape), with patches for ptouch-print in `tools/ptouch-patches`
  (`install.sh --ptouch-patches`); the options are greyed out with an unpatched ptouch-print.
  The contract test checks the bytes sent to the printer against a fake libusb (#52).
- One-line install: `curl -fsSL .../deploy/install.sh | sudo sh` (`sh -s -- --agent` for the
  printer agent) downloads everything it needs; before the first release it installs `main`,
  from a clone it installs the clone. It only runs `apt` for missing packages and shows its
  progress (#81).
- Ready-made static ptouch-print builds (`armv6` for every Raspberry Pi, `arm64`, `amd64`,
  about 0.5 MB without library dependencies), so the install script no longer needs a compiler
  and about 100 packages on the device (#81).
- The ptouch-print builds and the container image come with ptouch-print's license (GPL-3.0)
  and the exact sources of the binary, plus libusb and libgd sources and the license texts of
  every component (`tools/ptouch-build/NOTICE.md`) (#83).
- Labels are drawn in the browser and printed as a 1-bit PNG with `ptouch-print --image`; the
  preview is the printout and updates while typing (#3).
- Font selection (built-in list, fonts in the server's `fonts/` folder, fonts of the device),
  size, bold, italic, alignment, white on black, any number of lines (#4).
- QR codes and Code 128 barcodes (#5).
- German translation; the language follows the browser and can be switched in the footer. New
  languages need only a dictionary file (#29).
- Accessibility: axe-core checks every screen in light and dark mode, on phones and in dialogs;
  contrast of blue text and the printer badge fixed; keyboard-only walkthrough as a test (#31).
- Faster loading on small computers: PHP's built-in server now sends ETag and Last-Modified (304
  on reload) and gzip for text files; a service worker keeps the app shell for offline starts on
  HTTPS or localhost (#32).
- Saved labels are kept on the server when its data folder is writable, so every browser sees the
  same list; labels saved in a browser can be copied there (#34).
- Optional password for the interface (`password`, plain or hashed): login dialog, signed
  session cookie for 30 days, log out; printer agents keep using their token (#30).
- Several printers: with ptouch-print 1.9 the details dialog lists the attached printers and the
  choice is kept per browser; also through a printer agent (#28).
- Recent prints: the last 20 printed labels with a small picture, to load or print again (#27).
- Drag and drop: move blocks by their handle, drop image files onto the page to add them (#26).
- Cable flags: the content twice with the cable's circumference between, the second half turned
  so both sides read upright; the cable label template uses it (#20).
- Text: a size per line (e.g. a large first and a small second line), underline, letter
  spacing (#24).
- Text, barcode, image and icon blocks can be turned by 90, 180 or 270 degrees; turned blocks
  run across the tape (#23).
- Templates to start from: asset tag, Wi-Fi guest access, cable label, folder spine, address,
  name tag, shelf label with barcode (#19).
- Undo and redo for every change (buttons, Ctrl+Z, Ctrl+Shift+Z, Ctrl+Y); a typing burst is one step (#25).
- A printer that switched itself off is explained, with how to turn auto power off off; the docs
  say why a P-Touch printer cannot be switched on over USB (#49).
- Mirrored printing for clear tape read from the back (#50).
- Cut marks at both ends of a label, to cut chained labels by hand (#51).
- "Cut before the label" is called "Auto cut", which is what ptouch-print's `--precut` switches on
  (`ESC i M 0x40` in Brother's raster command reference) (#48).
- An error during printing (cutter jam, cover opened, tape ran out) is reported instead of
  "printed": ptouch-print does not notice it, so the status is checked after every job (#47).
- Printer errors are named with what to do: cover open, cutter jam, no or wrong tape, weak
  batteries, wrong adapter, overheating (#46).
- Barcode types EAN-13, UPC-A (check digit added or verified) and Code 39 (#22).
- QR helpers for Wi-Fi, contacts (vCard), e-mail and phone numbers with correct escaping (#21).
- Icon blocks with search over Material Design Icons and Simple Icons through the Iconify API,
  `icon_api` setting (#16).
- Placeholders {date}, {time}, {datetime} and a counter {n} that numbers every copy (#17).
- Batch printing: one label per row of a list, CSV file or spreadsheet paste, with {1}, {2} or
  {column name} in any block, a row preview and chained printing (#18).
- Images: PNG, JPEG, SVG, black and white or dithered, threshold, invert (#6).
- Labels made of several blocks; margins, gap, minimum length, position, frame; copies, chain
  printing, cut before the label; saved labels; download as PNG (#7).
- Responsive interface with light and dark mode, toggle chips, inline block errors, reasons
  next to a disabled Print button, printer badge, tape colours in the preview,
  details dialog with the print log, web app manifest (#8).
- JSON API (`status`, `print`, `fonts`, `font`, `log`, `health`), `config.php` and `LABELER_*`
  settings (#9).
- Simulated ptouch-print, PHP, JS and browser tests with 95 % coverage gates (#10).
- Contract test against ptouch-print 1.6 to 1.9 built from the upstream sources, weekly run
  against upstream (#11).
- CI, release zip, Dependabot, secret scanning (#12).
- Install and update script for Raspberry Pi OS and Debian, tested in CI (#33).
- Printer agent: the API alone on the computer with the printer, protected by an access token
  (`install.sh --agent`); the interface forwards to it with `printer_url` and `printer_token` (#42).
- Docker image `ghcr.io/philippmundhenk/labeler` (amd64, arm64, arm/v7) with ptouch-print, demo
  mode with the simulated printer, docker-compose example; works as interface or agent (#43).
- Documentation, release package, systemd unit, udev rule, nginx and lighttpd examples (#13, #14).

### Changed

- README lists all third-party software with its license and how it reaches you; SECURITY.md is
  exact about what goes to the icon service and about earlier versions; INSTALL.md warns that
  PHP 7.4 on Debian bullseye gets no security updates; Brother's spelling P-touch (#116).
- Wide screens (from 1400 px): the page uses up to 1600 px; Print and all print options sit in a
  column beside the preview and are always open (#86).
- Saved labels go to the browser by default; *On the server (for every browser)* next to the name
  saves them on the server. The list shows both, server labels marked (#92).
- New QR codes, also in the templates, start without a quiet zone (0 modules); the label's
  margins keep them clear of the tape edge (#88).

### Fixed

- Several image builds running at the same time on main could fail to push to the registry; a
  newer run on main now replaces an older one.
- The container image carries Labeler's license and the QR code library's full MIT license in
  `/usr/share/doc/labeler`; the QR library's license also ships next to it in `public/lib` (#115).
- The ptouch-print builds also publish their build files (`ptouch-build.Dockerfile`,
  `ptouch-patches.tar.gz`), and NOTICE.md points to the files as they are published (#114).
- Phones and narrow windows: the preview card no longer stays pinned and takes half the screen;
  it scrolls with the page and the small floating label takes over. Older browsers (Chrome before
  105) no longer depend on `:has()` for this, and the interface avoids JavaScript that older
  browsers lack (#123).
- The container image tag `latest` was set from a push to main once and then went stale;
  it is now only set by a release, and docker-compose.yml and the docs use `:main` until the
  first release (#100).
- The image's license label names ptouch-print's GPL-3.0 next to Labeler's MIT; docs/DOCKER.md
  explains every image tag and the image labels (#100).
- Icon search: the previews of the results come in one request per collection instead of one per
  icon, so they no longer stay empty after a few searches; without previews the names are shown (#87).
- A label saved right after opening the page went to the browser instead of the server (#52).
- Preview and two-line labels failed with ptouch-print 1.7 and newer; tape width shown wrong with
  1.9; preview written to a hard-coded path and cached by the browser (#1).

### Security

- A `printer_url` with `user:password@` showed the credentials in the status and in messages;
  the address is now shown without them (#113).
- `install.sh` runs only after it was downloaded completely (`curl | sh`), and checks a release
  package against the release's `SHA256SUMS` (#112).
- The login cookie is signed with a random secret in the data folder (`session.key`) instead of a
  key derived from the password alone, so a captured cookie does not help to guess the password (#111).
- PHP's built-in server answered one request at a time, so a print or a wrong password blocked
  everyone else; the services run 3 workers, the container 4 (`PHP_CLI_SERVER_WORKERS`) (#110).
- Saved labels on the server are limited to 20 MB together (every request reads them all), and
  `labels.json` is replaced in one step, so a crash while saving no longer loses it (#109).
- `install.sh` left the interface's `config.php` (password, tokens) readable for every user after
  an update; it is now `root:labeler`, mode 640, like the agent's (#108).
- DNS rebinding: without password and token the API answers only by IP address, `localhost` or a
  local name; other names go into the new setting `allowed_hosts` (#107).
- A saved label with a crafted block id could run script in the browser of everyone who loaded
  it; ids are now checked and escaped, block types looked up safely (#106).
- Label text was passed to a shell unescaped (command injection) and echoed without HTML
  escaping (#2).
