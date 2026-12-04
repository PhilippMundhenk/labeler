# 0011. The interface sets up printer computers itself, over SSH

Date: 2026-12-04 · Status: accepted

## Context

Setting up a printer meant SSH into the computer, running install.sh with the right options and
copying the agent's token into the interface; a second printer, an update or a stopped service
meant doing it again. People want to open the interface and have it done
([ADR 0006](0006-printer-agent.md) made the agent; [ADR 0009](0009-several-printers.md) lets the
interface use several).

## Decision

The interface does what a person would do over SSH, with OpenSSH's programs (`ssh`,
`ssh-keygen`, `ssh-keyscan`), argument lists and fixed remote commands:

- trust: the host key fingerprint is confirmed by the user once, then checked strictly; the
  interface makes its own ed25519 key and installs it with the user's password, which is used
  for that one call (SSH_ASKPASS) and not stored; sudo's password, when needed, goes to sudo on
  standard input in the job's process only;
- look: `deploy/probe.sh` reports OS, PHP, agent and its drivers, ptouch-print, the Brother USB
  devices and the service; `Setup::plan()` turns that into what to do (target: an agent in the
  interface's version serving the drivers set up plus those of the printers plugged in);
- do: the agent's files are sent from the interface (a tar in memory), and install.sh, which is
  already idempotent, installs or updates them with `--agent --driver …`; its token is read and
  the computer's printers go into `settings.json` in the data folder, which Config reads after
  config.php (both config.php and the environment win). The job runs in its own process
  (`setsid`), the browser follows its log.

It only works with a password for the interface, because it can run commands as root elsewhere.

## Consequences

- No SSH by hand for the usual cases; the agent always matches the interface's version.
- The interface needs openssh-client and network access to the computer's SSH and agent ports.
- Interface settings now come from three places (config.php, environment, settings.json); the
  documentation says which wins.
- install.sh stays the one place that knows how to install, used by people and the assistant.
- Tests: a simulator for the SSH programs (unit and browser tests) and a CI job against a real
  SSH server in a Debian container with systemd.
