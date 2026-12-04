<?php

declare(strict_types=1);

namespace Labeler;

use InvalidArgumentException;

/**
 * SSH to a printer computer for the setup assistant, with OpenSSH's programs and argument
 * lists (no local shell). The interface has its own key and known_hosts in data/ssh; a password
 * is only used to install that key, handed to ssh through SSH_ASKPASS (deploy/askpass) in the
 * environment of that one run, and never stored. Remote commands are fixed strings of this
 * class; what varies goes in through standard input.
 */
final class Ssh
{
    private string $dir;
    private string $askpass;
    private string $ssh;
    private string $keygen;
    private string $keyscan;

    /**
     * @param string $dataDir the data folder; keys live in its ssh/ folder
     * @param string $bin folder with ssh, ssh-keygen and ssh-keyscan (empty: LABELER_SSH_BIN,
     *        which only the tests set for their simulator, else from PATH)
     */
    public function __construct(string $dataDir, string $root, string $bin = '')
    {
        $bin = $bin !== '' ? $bin : (string) getenv('LABELER_SSH_BIN');
        $this->dir = rtrim($dataDir, '/\\') . '/ssh';
        $this->askpass = $root . '/deploy/askpass';
        $prefix = $bin === '' ? '' : rtrim($bin, '/') . '/';
        $this->ssh = $prefix . 'ssh';
        $this->keygen = $prefix . 'ssh-keygen';
        $this->keyscan = $prefix . 'ssh-keyscan';
    }

    /** Throws for a host, port or user that cannot be passed to ssh safely. */
    public static function check(string $host, int $port, string $user): void
    {
        if (!preg_match('/^(?=.{1,253}$)[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/', $host)
            && !preg_match('/^[0-9a-fA-F:]{2,39}$/', $host)) {
            throw new InvalidArgumentException('enter a host name or IP address, e.g. printer-pi or 192.168.1.20');
        }
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('the SSH port is a number from 1 to 65535');
        }
        if (!preg_match('/^[a-z_][a-z0-9_.-]{0,31}$/i', $user)) {
            throw new InvalidArgumentException('enter the user name on that computer, e.g. pi');
        }
    }

    private function knownHosts(): string
    {
        return $this->dir . '/known_hosts';
    }

    private function key(): string
    {
        return $this->dir . '/id_ed25519';
    }

    /** The interface's public key, made on first use. */
    public function publicKey(): string
    {
        if (!is_file($this->key())) {
            if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true)) {
                throw new InvalidArgumentException('the data folder is not writable: the setup assistant needs it for its SSH key');
            }
            $result = Process::run([$this->keygen, '-q', '-t', 'ed25519', '-N', '', '-C', 'labeler-setup', '-f', $this->key()], 30);
            if ($result['code'] !== 0) {
                throw new InvalidArgumentException('cannot make an SSH key: ' . trim($result['output']));
            }
        }
        return trim((string) file_get_contents($this->key() . '.pub'));
    }

    /**
     * The host keys a computer presents, and the fingerprint to show (SHA256, first key).
     *
     * @return array{keys: string, fingerprint: string}
     */
    public function scan(string $host, int $port): array
    {
        $result = Process::run([$this->keyscan, '-T', '8', '-p', (string) $port, '-t', 'ed25519,ecdsa,rsa', $host], 20);
        // only key lines: "host type key"; comments and errors are not keys
        $keys = implode("\n", array_filter(array_map('trim', explode("\n", $result['output'])), static function (string $l): bool {
            return preg_match('/^\S+ (ssh-|ecdsa-|sk-)\S+ [A-Za-z0-9+\/=]+$/', $l) === 1;
        }));
        if ($keys === '') {
            throw new InvalidArgumentException("no SSH server answers at $host port $port: check the address, and that SSH is switched on there");
        }
        // the servers sends its keys in any order: the fingerprint is the one of the best type
        $print = Process::run([$this->keygen, '-l', '-E', 'sha256', '-f', '-'], 10, $keys . "\n");
        preg_match_all('/(SHA256:[A-Za-z0-9+\/=]+).*\(([A-Z0-9-]+)\)/', $print['output'], $m, PREG_SET_ORDER);
        if ($m === []) {
            throw new InvalidArgumentException('cannot read the SSH host key: ' . trim($print['output']));
        }
        $rank = static function (array $hit): int {
            $i = array_search($hit[2], ['ED25519', 'ECDSA', 'RSA'], true);
            return $i === false ? 9 : $i;
        };
        usort($m, static function (array $a, array $b) use ($rank): int {
            return $rank($a) <=> $rank($b) ?: strcmp($a[1], $b[1]);
        });
        return ['keys' => $keys, 'fingerprint' => $m[0][1] . ' (' . $m[0][2] . ')'];
    }

    /** Whether known_hosts has a key for this computer. */
    public function known(string $host, int $port): bool
    {
        $name = $port === 22 ? $host : "[$host]:$port";
        $result = Process::run([$this->keygen, '-F', $name, '-f', $this->knownHosts()], 10);
        return $result['code'] === 0 && trim($result['output']) !== '';
    }

    /** Trusts the host keys the user confirmed, instead of what was known for that computer. */
    public function trust(string $host, int $port, string $keys): void
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0700, true);
        }
        $name = $port === 22 ? $host : "[$host]:$port";
        if (is_file($this->knownHosts())) {
            Process::run([$this->keygen, '-R', $name, '-f', $this->knownHosts()], 10);
            @unlink($this->knownHosts() . '.old');
        }
        file_put_contents($this->knownHosts(), $keys . "\n", FILE_APPEND);
        chmod($this->knownHosts(), 0600);
    }

    /**
     * Runs a remote command; with a password, also allows password login (to install the key).
     *
     * @return array{code: int, output: string, timed_out: bool, ms: int}
     */
    public function run(string $host, int $port, string $user, string $command, ?string $input = null, string $password = '', int $timeout = 60): array
    {
        self::check($host, $port, $user);
        $this->publicKey();
        $args = [
            $this->ssh, '-F', '/dev/null', '-p', (string) $port, '-i', $this->key(),
            '-o', 'IdentitiesOnly=yes',
            '-o', 'UserKnownHostsFile=' . $this->knownHosts(),
            '-o', 'GlobalKnownHostsFile=/dev/null',
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'ConnectTimeout=10',
            '-o', 'ServerAliveInterval=15',
            '-o', 'BatchMode=' . ($password === '' ? 'yes' : 'no'),
            '-o', 'PreferredAuthentications=' . ($password === '' ? 'publickey' : 'publickey,keyboard-interactive,password'),
            '-o', 'NumberOfPasswordPrompts=1',
            '-l', $user, '--', $host, $command,
        ];
        $env = null;
        if ($password !== '') {
            $env = array_filter(getenv(), 'is_string') + [];
            $env['SSH_ASKPASS'] = $this->askpass;
            $env['SSH_ASKPASS_REQUIRE'] = 'force';
            $env['DISPLAY'] = $env['DISPLAY'] ?? ':0';
            $env['LABELER_SSH_PASSWORD'] = $password;
        }
        return Process::run($args, $timeout, $input, $env);
    }

    /** Puts the interface's key into the user's authorized_keys there (once). */
    public function installKey(string $host, int $port, string $user, string $password): array
    {
        return $this->run($host, $port, $user, self::INSTALL_KEY, $this->publicKey() . "\n", $password, 30);
    }

    /** Remote command: the key from standard input into ~/.ssh/authorized_keys, not twice. */
    public const INSTALL_KEY = 'umask 077; k=$(cat); mkdir -p ~/.ssh && touch ~/.ssh/authorized_keys'
        . ' && { grep -qxF "$k" ~/.ssh/authorized_keys || printf "%s\n" "$k" >> ~/.ssh/authorized_keys; }';

    /** Remote command: a script from standard input. */
    public const SCRIPT = 'sh -s';

    /** Remote command: unpacks the files from standard input into ~/.labeler-setup. */
    public const UNPACK = 'rm -rf ~/.labeler-setup && mkdir -p ~/.labeler-setup && tar -x -C ~/.labeler-setup';
}
