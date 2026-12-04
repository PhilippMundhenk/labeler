<?php

declare(strict_types=1);

namespace Labeler;

use InvalidArgumentException;

/**
 * The setup assistant: what a printer computer has (deploy/probe.sh), what it should have, and
 * the job that gets it there over SSH: upload the agent from this interface, run install.sh
 * with sudo, put its printers into this interface's settings.
 */
final class Setup
{
    public const AGENT_PORT = 8631;

    /** Drivers install.sh takes; a printer kind from its USB product name. */
    private const KINDS = ['ptouch', 'ql'];

    private Config $config;
    private string $root;
    private Ssh $ssh;
    private Settings $settings;

    public function __construct(Config $config, string $root, ?Ssh $ssh = null)
    {
        $this->config = $config;
        $this->root = $root;
        $this->ssh = $ssh ?? new Ssh((string) $config->get('data_dir'), $root);
        $this->settings = new Settings((string) $config->get('data_dir'));
    }

    public function ssh(): Ssh
    {
        return $this->ssh;
    }

    /** Id of a computer in the settings: its host name, port added when not 22. */
    public static function hostId(string $host, int $port): string
    {
        return strtolower($host) . ($port === 22 ? '' : '-' . $port);
    }

    /**
     * The probe's key=value lines.
     *
     * @return array{complete: bool, os: string, arch: string, php: string, sudo: bool,
     *   agent_version: string, agent_drivers: list<string>, interface_version: string,
     *   ptouch_print: string, service: string, lp: list<string>,
     *   usb: list<array{vendor: string, product: string, name: string, serial: string, kind: string}>}
     */
    public static function parseProbe(string $output): array
    {
        $probe = [
            'complete' => false, 'os' => '', 'arch' => '', 'php' => '', 'sudo' => false,
            'agent_version' => '', 'agent_drivers' => [], 'interface_version' => '', 'ptouch_print' => '',
            'service' => '', 'lp' => [], 'usb' => [],
        ];
        foreach (explode("\n", $output) as $line) {
            if (!preg_match('/^([a-z_]+)=(.*)$/', rtrim($line), $m)) {
                continue;
            }
            [, $key, $value] = $m;
            $value = trim($value);
            if ($key === 'usb') {
                $parts = array_pad(explode(':', $value, 4), 4, '');
                $probe['usb'][] = ['vendor' => $parts[0], 'product' => $parts[1], 'name' => $parts[2], 'serial' => $parts[3], 'kind' => self::kind($parts[2])];
            } elseif ($key === 'lp') {
                $probe['lp'][] = $value;
            } elseif ($key === 'agent_driver') {
                $probe['agent_drivers'] = array_values(array_intersect(self::KINDS, explode(',', $value)));
            } elseif ($key === 'sudo') {
                $probe['sudo'] = $value === 'yes';
            } elseif ($key === 'done') {
                $probe['complete'] = true;
            } elseif (array_key_exists($key, $probe) && is_string($probe[$key])) {
                $probe[$key] = $value;
            }
        }
        if ($probe['agent_version'] !== '' && $probe['agent_drivers'] === []) {
            $probe['agent_drivers'] = ['ptouch']; // an agent without printer_driver is a ptouch one
        }
        return $probe;
    }

    /** ptouch or ql for a Brother USB product name, '' for anything else. */
    public static function kind(string $name): string
    {
        if (preg_match('/^QL-/i', $name)) {
            return 'ql';
        }
        return preg_match('/^(PT-|P-touch)/i', $name) ? 'ptouch' : '';
    }

    /**
     * What to change so the computer serves its printers with this interface's version.
     *
     * @param array<string, mixed> $probe parseProbe()
     * @param list<string>|null $drivers wanted drivers; null: those set up plus those attached
     * @return array{drivers: list<string>, actions: list<array{id: string, text: string}>, ok: bool}
     */
    public static function plan(array $probe, string $version, ?array $drivers = null): array
    {
        $attached = array_values(array_unique(array_filter(array_column($probe['usb'], 'kind'))));
        $wanted = $drivers ?? array_merge($probe['agent_drivers'], $attached);
        $wanted = array_values(array_intersect(self::KINDS, $wanted));
        if ($wanted === []) {
            $wanted = ['ptouch'];
        }
        $actions = [];
        if (!$probe['complete']) {
            throw new InvalidArgumentException('the computer did not answer completely; try again');
        }
        if ($probe['agent_version'] === '') {
            $actions[] = ['id' => 'install', 'text' => "Install the printer agent $version"];
        } elseif ($probe['agent_version'] !== $version) {
            $actions[] = ['id' => 'update', 'text' => "Update the printer agent from {$probe['agent_version']} to $version"];
        }
        if ($probe['php'] === '') {
            $actions[] = ['id' => 'php', 'text' => 'Install PHP'];
        }
        foreach (array_diff($wanted, $probe['agent_version'] === '' ? [] : $probe['agent_drivers']) as $driver) {
            $actions[] = ['id' => 'driver-' . $driver, 'text' => $driver === 'ql'
                ? 'Set up Brother QL printers (DK labels)'
                : 'Set up P-touch printers' . ($probe['ptouch_print'] === '' ? ', with ptouch-print' : '')];
        }
        foreach (array_diff($probe['agent_drivers'], $wanted) as $driver) {
            $actions[] = ['id' => 'remove-' . $driver, 'text' => $driver === 'ql' ? 'Stop serving Brother QL printers' : 'Stop serving P-touch printers'];
        }
        $answers = $probe['agent_answers'] ?? $probe['service'] === 'active';
        if ($probe['agent_version'] !== '' && !$answers && $actions === []) {
            $actions[] = ['id' => 'service', 'text' => 'Start the printer agent (it is ' . ($probe['service'] ?: 'not running') . ')'];
        }
        return ['drivers' => $wanted, 'actions' => $actions, 'ok' => $actions === []];
    }

    /** The files of the printer agent, from this interface: install.sh installs them as they are. */
    public function bundle(): string
    {
        $tar = new Tar();
        foreach (glob($this->root . '/src/*.php') ?: [] as $file) {
            $tar->addFile('src/' . basename($file), $file);
        }
        $tar->addFile('public/api.php', $this->root . '/public/api.php');
        foreach (['install.sh', 'labeler-agent.service', '99-labeler-ptouch.rules'] as $name) {
            $tar->addFile('deploy/' . $name, $this->root . '/deploy/' . $name);
        }
        foreach (['config.example.php', 'LICENSE', 'README.md', 'CHANGELOG.md'] as $name) {
            if (is_file($this->root . '/' . $name)) {
                $tar->addFile($name, $this->root . '/' . $name);
            }
        }
        return $tar->bytes();
    }

    /** Remote command: install.sh from the upload, as root, with the drivers. */
    public static function installCommand(array $drivers): string
    {
        $list = implode(',', array_values(array_intersect(self::KINDS, $drivers))) ?: 'ptouch';
        return 'sudo -S -p "" sh ~/.labeler-setup/deploy/install.sh --agent --driver ' . $list
            . '; code=$?; rm -rf ~/.labeler-setup; exit $code';
    }

    /**
     * Looks at a computer with the interface's key.
     *
     * @return array<string, mixed> parseProbe()
     */
    public function probe(string $host, int $port, string $user): array
    {
        $result = $this->ssh->run($host, $port, $user, Ssh::SCRIPT, (string) file_get_contents($this->root . '/deploy/probe.sh'), '', 60);
        if ($result['code'] !== 0) {
            throw new InvalidArgumentException(self::sshProblem($result['output']));
        }
        $probe = self::parseProbe($result['output']);
        // what counts: does the agent answer this interface (systemctl may not answer a user)
        if ($probe['agent_version'] !== '') {
            $probe['agent_answers'] = (new Remote(self::agentUrl($host), '', 5))->call('GET', 'health')['status'] === 200;
        }
        return $probe;
    }

    /** What ssh's error means for the user. */
    public static function sshProblem(string $output): string
    {
        $out = trim($output);
        if (stripos($out, 'Permission denied') !== false) {
            return 'The user name or password was not accepted.';
        }
        if (stripos($out, 'Host key verification failed') !== false || stripos($out, 'REMOTE HOST IDENTIFICATION HAS CHANGED') !== false) {
            return 'The computer presents a different SSH host key than before: check it, then confirm the new fingerprint.';
        }
        if (stripos($out, 'Connection refused') !== false || stripos($out, 'timed out') !== false || stripos($out, 'No route') !== false || stripos($out, 'Could not resolve') !== false) {
            return 'The computer cannot be reached over SSH: ' . self::lastLine($out);
        }
        return 'SSH failed: ' . self::lastLine($out);
    }

    private static function lastLine(string $out): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $out)), 'strlen'));
        return $lines ? $lines[count($lines) - 1] : 'no answer';
    }

    /* ---------- jobs ---------- */

    private function jobDir(): string
    {
        return rtrim((string) $this->config->get('data_dir'), '/\\') . '/setup';
    }

    /** @return array<string, mixed>|null */
    public function job(string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $id)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($this->jobDir() . "/$id.json"), true);
        return is_array($data) ? $data : null;
    }

    /**
     * A new job; run() does it (in setup-worker.php, detached from the request).
     *
     * @param array{host: string, port: int, user: string, drivers: list<string>} $target
     */
    public function createJob(array $target): string
    {
        if (!is_dir($this->jobDir()) && !@mkdir($this->jobDir(), 0700, true)) {
            throw new InvalidArgumentException('the data folder is not writable');
        }
        foreach (glob($this->jobDir() . '/*.json') ?: [] as $old) {
            if (filemtime($old) < time() - 86400) {
                @unlink($old);
            }
        }
        $id = bin2hex(random_bytes(8));
        $this->write($id, ['id' => $id, 'state' => 'queued', 'target' => $target, 'log' => [], 'result' => null]);
        return $id;
    }

    /**
     * Starts a job in a process of its own (setsid -f returns at once), so it does not depend on
     * the web request; the sudo password goes into that process's environment only.
     */
    public function start(string $id, string $sudoPassword = '', string $sshBin = ''): void
    {
        $env = array_filter(getenv(), 'is_string');
        $env['LABELER_SUDO_PASSWORD'] = $sudoPassword;
        // the worker reads the settings again: the same data folder, wherever this one's came from
        $env['LABELER_DATA_DIR'] = (string) $this->config->get('data_dir');
        if ($sshBin !== '') {
            $env['LABELER_SSH_BIN'] = $sshBin;
        }
        $php = PHP_BINARY !== '' && strpos(basename(PHP_BINARY), 'fpm') === false ? PHP_BINARY : PHP_BINDIR . '/php';
        $proc = proc_open(
            ['setsid', '-f', $php, $this->root . '/src/setup-worker.php', $id],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $this->jobDir() . "/$id.err", 'w']],
            $pipes,
            $this->root,
            $env
        );
        if (!is_resource($proc) || proc_close($proc) !== 0) {
            throw new InvalidArgumentException('cannot start the setup job (setsid missing?)');
        }
    }

    /** @param array<string, mixed> $job */
    private function write(string $id, array $job): void
    {
        $file = $this->jobDir() . "/$id.json";
        file_put_contents($file . '.tmp', (string) json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        chmod($file . '.tmp', 0600);
        rename($file . '.tmp', $file);
    }

    /**
     * Does a job: upload, install, register its printers here, check the agent answers.
     * The sudo password comes from the caller (the worker's environment), never from the file.
     */
    public function run(string $id, string $sudoPassword = '', int $timeout = 1800): bool
    {
        $job = $this->job($id);
        if ($job === null) {
            return false;
        }
        $t = $job['target'];
        $log = function (string $line) use (&$job, $id): void {
            $job['log'][] = $line;
            $this->write($id, $job);
        };
        $job['state'] = 'running';
        try {
            $log('Sending the printer agent ' . Config::VERSION . ' to ' . $t['host']);
            $up = $this->ssh->run($t['host'], $t['port'], $t['user'], Ssh::UNPACK, $this->bundle(), '', 120);
            if ($up['code'] !== 0) {
                throw new InvalidArgumentException(self::sshProblem($up['output']));
            }
            $log('Installing (this can take a few minutes on a Raspberry Pi Zero)');
            $install = $this->ssh->run($t['host'], $t['port'], $t['user'], self::installCommand($t['drivers']), $sudoPassword . "\n", '', $timeout);
            foreach (explode("\n", trim($install['output'])) as $line) {
                if (trim($line) !== '' && strpos($line, 'TOKEN=') === false) {
                    $job['log'][] = rtrim($line);
                }
            }
            $this->write($id, $job);
            if ($install['code'] !== 0 || !preg_match('/LABELER_PRINTER_TOKEN=([0-9a-f]{16,})/', $install['output'], $m)) {
                $why = stripos($install['output'], 'incorrect password') !== false || stripos($install['output'], 'a password is required') !== false
                    ? 'sudo needs the password of that user: enter it and try again'
                    : 'install.sh failed (see the log)';
                throw new InvalidArgumentException($why);
            }
            $printers = $this->register($t, $m[1]);
            $log('Added to this interface: ' . implode(', ', array_column($printers, 'name')));
            // the service may take a few seconds to start
            $remote = new Remote(self::agentUrl($t['host']), $m[1], 10);
            for ($try = 0; $try < 10; $try++) {
                $answer = $remote->call('GET', 'health');
                if ($answer['status'] === 200) {
                    break;
                }
                sleep(1);
            }
            if ($answer['status'] !== 200) {
                throw new InvalidArgumentException('the printer agent was installed, but this interface cannot reach it at ' . self::agentUrl($t['host']) . ' (firewall?)');
            }
            $log('The printer agent answers.');
            $job['state'] = 'done';
            // the browser gets names, not the agent's token
            $job['result'] = ['printers' => array_map(static function (array $p): array {
                return ['id' => $p['id'], 'name' => $p['name']];
            }, $printers)];
        } catch (InvalidArgumentException $e) {
            $job['state'] = 'failed';
            $job['result'] = ['error' => $e->getMessage()];
        }
        $this->write($id, $job);
        return $job['state'] === 'done';
    }

    public static function agentUrl(string $host): string
    {
        return 'http://' . (strpos($host, ':') !== false ? "[$host]" : $host) . ':' . self::AGENT_PORT;
    }

    /**
     * The computer and its printers in this interface's settings, replacing earlier ones.
     *
     * @param array{host: string, port: int, user: string, drivers: list<string>} $t
     * @return list<array<string, string>> the printers added
     */
    public function register(array $t, string $token): array
    {
        $hostId = self::hostId($t['host'], $t['port']);
        $added = [];
        foreach (array_values(array_intersect(self::KINDS, $t['drivers'])) as $driver) {
            $added[] = [
                'id' => substr(preg_replace('/[^a-z0-9_-]+/', '-', $hostId) . '-' . $driver, 0, 32),
                'name' => ($driver === 'ql' ? 'Brother QL' : 'P-touch') . ' on ' . $t['host'],
                'url' => self::agentUrl($t['host']),
                'token' => $token,
                'printer' => $driver,
                'host' => $hostId,
            ];
        }
        $current = $this->currentPrinters();
        $this->settings->update(static function (array $s) use ($t, $hostId, $added, $current): array {
            $others = array_values(array_filter($s['printers'] ?? $current, static function ($p) use ($hostId): bool {
                return !is_array($p) || ($p['host'] ?? '') !== $hostId;
            }));
            $s['printers'] = array_merge($others, $added);
            $s['hosts'][$hostId] = ['id' => $hostId, 'host' => $t['host'], 'port' => $t['port'], 'user' => $t['user'], 'drivers' => $t['drivers'], 'version' => Config::VERSION, 'updated' => gmdate('c')];
            return $s;
        });
        return $added;
    }

    /**
     * The printers of this interface before the assistant had any: a list or a printer agent
     * from the config is kept when it adds the first computer. A printer on this computer itself
     * is not (it may only be the default): set it up with the assistant too (host localhost).
     *
     * @return list<array<string, mixed>>
     */
    private function currentPrinters(): array
    {
        $printers = $this->config->get('printers');
        if (is_array($printers) && $printers !== []) {
            return array_values($printers);
        }
        $url = (string) $this->config->get('printer_url');
        return $url === '' ? [] : [['id' => 'agent', 'name' => 'Printer agent', 'url' => $url, 'token' => (string) $this->config->get('printer_token')]];
    }

    /** Forgets a computer and its printers here (nothing is removed there). */
    public function forget(string $hostId): void
    {
        $this->settings->update(static function (array $s) use ($hostId): array {
            unset($s['hosts'][$hostId]);
            $s['printers'] = array_values(array_filter($s['printers'] ?? [], static function ($p) use ($hostId): bool {
                return !is_array($p) || ($p['host'] ?? '') !== $hostId;
            }));
            return $s;
        });
    }

    /** @return array<string, array<string, mixed>> */
    public function hosts(): array
    {
        $hosts = $this->settings->get('hosts', []);
        return is_array($hosts) ? $hosts : [];
    }
}
