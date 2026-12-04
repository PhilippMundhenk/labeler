#!/bin/sh
# What the setup assistant needs to know about a computer, as key=value lines; changes nothing
# and needs no root. Run by the interface over SSH: sh -s < probe.sh
#   os, arch, php, sudo (yes: without a password), agent_version, agent_driver, interface_version,
#   ptouch_print, service (agent service state), usb (one per Brother device:
#   vendor:product:name:serial), lp (USB printer devices)
SYS=${LABELER_SYSFS:-/sys}
val() { printf '%s=%s\n' "$1" "$(printf '%s' "$2" | tr '\n=' ' :')"; }

. /etc/os-release 2>/dev/null || true
val os "${PRETTY_NAME:-unknown}"
val arch "$(dpkg --print-architecture 2>/dev/null || uname -m)"
val php "$(php -r 'echo PHP_VERSION;' 2>/dev/null)"
if sudo -n true 2>/dev/null; then val sudo yes; else val sudo password; fi
version_of() { sed -n "s/.*VERSION = '\([^']*\)'.*/\1/p" "$1/src/Config.php" 2>/dev/null; }
val agent_version "$(version_of /opt/labeler-agent)"
# install.sh writes the drivers into printer-driver; config.php itself is not readable for us
driver=$(cat /opt/labeler-agent/printer-driver 2>/dev/null) || driver=
[ -n "$driver" ] || driver=$(sed -n "s/.*'printer_driver' *=> *'\([a-z,]*\)'.*/\1/p" /opt/labeler-agent/config.php 2>/dev/null | head -n 1)
val agent_driver "$driver"
val interface_version "$(version_of /opt/labeler)"
val ptouch_print "$(ptouch-print --version 2>/dev/null | head -n 1)"
state=$(systemctl is-active labeler-agent 2>/dev/null) || true
val service "${state:-unknown}"
for dev in "$SYS"/bus/usb/devices/*; do
  [ "$(cat "$dev/idVendor" 2>/dev/null)" = 04f9 ] || continue
  val usb "04f9:$(cat "$dev/idProduct" 2>/dev/null):$(cat "$dev/product" 2>/dev/null):$(cat "$dev/serial" 2>/dev/null)"
done
for lp in /dev/usb/lp*; do
  [ -e "$lp" ] && val lp "$lp"
done
val done 1
