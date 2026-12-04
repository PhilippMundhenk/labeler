<?php

declare(strict_types=1);

namespace Labeler\Sim;

/**
 * A computer with a printer behind SSH, for the setup assistant's tests: ssh, ssh-keygen and
 * ssh-keyscan in this folder behave like OpenSSH's towards it. State: JSON in SSHSIM_STATE
 * (README.md); the computer's home and what was installed live in SSHSIM_ROOT.
 */
final class SshSim
{
    /** @var array<string, mixed> */
    private array $state;
    private string $root;

    public function __construct(string $stateFile, string $root)
    {
        $state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : null;
        $this->state = (is_array($state) ? $state : []) + [
            'hosts' => ['printer-pi', '127.0.0.1'],
            'host_key' => 'AAAAC3NzaC1lZDI1NTE5AAAAISIMHOSTKEY',
            // key types the server offers, in this order (like a real ssh-keyscan: any order)
            'key_types' => ['ssh-ed25519'],
            'user' => 'pi',
            'password' => 'raspberry',
            'sudo' => 'nopasswd', // nopasswd | password
            'usb' => [['04f9', '2061', 'PT-P700', 'A1B2']],
            'php' => '8.2.20',
            'fail' => '', // install: install.sh fails
        ];
        $this->root = $root;
    }

    private function home(): string
    {
        $home = $this->root . '/home';
        if (!is_dir($home)) {
            mkdir($home, 0777, true);
        }
        return $home;
    }

    public function keyscan(array $args): int
    {
        $host = (string) end($args);
        $port = '22';
        foreach ($args as $i => $a) {
            if ($a === '-p') {
                $port = (string) $args[$i + 1];
            }
        }
        if (!in_array($host, $this->state['hosts'], true)) {
            fwrite(STDERR, "$host: Name or service not known\n");
            return 1;
        }
        $name = $port === '22' ? $host : "[$host]:$port";
        echo "# $host:$port SSH-2.0-OpenSSH_9.2 simulated\n";
        foreach ($this->state['key_types'] as $type) {
            echo "$name $type {$this->key($type)}\n";
        }
        return 0;
    }

    private function key(string $type): string
    {
        return $type === 'ssh-ed25519' ? $this->state['host_key'] : 'AAAA' . substr(md5($type), 0, 16);
    }

    public function keygen(array $args): int
    {
        $opt = static function (string $flag) use ($args): ?string {
            $i = array_search($flag, $args, true);
            return $i === false ? null : (string) ($args[$i + 1] ?? '');
        };
        $file = (string) $opt('-f');
        if (in_array('-t', $args, true)) {
            file_put_contents($file, "simulated private key\n");
            file_put_contents($file . '.pub', 'ssh-ed25519 AAAASIMKEY' . substr(md5($file), 0, 8) . " labeler-setup\n");
            return 0;
        }
        if (in_array('-l', $args, true)) {
            $names = ['ssh-ed25519' => 'ED25519', 'ecdsa-sha2-nistp256' => 'ECDSA', 'ssh-rsa' => 'RSA', 'ssh-dss' => 'DSA'];
            $found = 0;
            foreach (explode("\n", trim((string) stream_get_contents(STDIN))) as $line) {
                $parts = preg_split('/\s+/', trim($line)) ?: [];
                if (count($parts) < 3 || !isset($names[$parts[1]])) {
                    continue;
                }
                $found++;
                echo '256 SHA256:' . rtrim(base64_encode(hash('sha256', $parts[2], true)), '=') . " {$parts[0]} ({$names[$parts[1]]})\n";
            }
            if (!$found) {
                echo "(stdin) is not a public key file.\n";
            }
            return $found ? 0 : 1;
        }
        $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) ?: [] : [];
        if (($name = $opt('-F')) !== null) {
            $hits = array_filter($lines, static function (string $l) use ($name): bool {
                return strpos($l, $name . ' ') === 0;
            });
            echo implode("\n", $hits) . ($hits ? "\n" : '');
            return $hits ? 0 : 1;
        }
        if (($name = $opt('-R')) !== null) {
            file_put_contents($file, implode('', array_map(static function (string $l): string {
                return $l . "\n";
            }, array_filter($lines, static function (string $l) use ($name): bool {
                return strpos($l, $name . ' ') !== 0;
            }))));
            return 0;
        }
        return 2;
    }

    public function ssh(array $args): int
    {
        $o = ['port' => '22', 'user' => '', 'options' => []];
        $i = 0;
        while ($i < count($args) && $args[$i] !== '--') {
            $a = $args[$i];
            if ($a === '-p') {
                $o['port'] = $args[++$i];
            } elseif ($a === '-l') {
                $o['user'] = $args[++$i];
            } elseif ($a === '-o') {
                [$k, $v] = explode('=', $args[++$i], 2);
                $o['options'][$k] = $v;
            } elseif (in_array($a, ['-F', '-i'], true)) {
                $o[$a] = $args[++$i];
            }
            $i++;
        }
        $host = (string) ($args[$i + 1] ?? '');
        $command = (string) ($args[$i + 2] ?? '');
        if (!in_array($host, $this->state['hosts'], true)) {
            fwrite(STDERR, "ssh: Could not resolve hostname $host: Name or service not known\n");
            return 255;
        }
        $name = $o['port'] === '22' ? $host : "[$host]:{$o['port']}";
        $known = (string) @file_get_contents($o['options']['UserKnownHostsFile'] ?? '');
        if (strpos($known, "$name ssh-ed25519 {$this->state['host_key']}") === false) {
            fwrite(STDERR, "Host key verification failed.\n");
            return 255;
        }
        if (!$this->authenticated($o)) {
            fwrite(STDERR, "{$o['user']}@$host: Permission denied (publickey,password).\n");
            return 255;
        }
        return $this->remote($command);
    }

    /** @param array<string, mixed> $o */
    private function authenticated(array $o): bool
    {
        if ($o['user'] !== $this->state['user']) {
            return false;
        }
        $pub = trim((string) @file_get_contents(($o['-i'] ?? '') . '.pub'));
        if ($pub !== '' && strpos((string) @file_get_contents($this->home() . '/.ssh/authorized_keys'), $pub) !== false) {
            return true;
        }
        if (($o['options']['BatchMode'] ?? 'yes') === 'yes') {
            return false;
        }
        $askpass = (string) getenv('SSH_ASKPASS');
        $password = $askpass === '' ? '' : rtrim((string) shell_exec(escapeshellarg($askpass)), "\n");
        return $password === $this->state['password'];
    }

    private function remote(string $command): int
    {
        $input = (string) stream_get_contents(STDIN);
        if ($command === 'sh -s') {
            echo $this->probe();
            return 0;
        }
        if (strpos($command, 'sudo -S -p "" sh ~/.labeler-setup/deploy/install.sh') === 0) {
            return $this->install($command, $input);
        }
        // anything else (installing the key, unpacking the upload) runs as it is, in the home
        $proc = proc_open(['sh', '-c', $command], [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, $this->home(), ['HOME' => $this->home(), 'PATH' => (string) getenv('PATH')]);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        return proc_close($proc);
    }

    private function installed(): array
    {
        $data = json_decode((string) @file_get_contents($this->root . '/installed.json'), true);
        return is_array($data) ? $data : [];
    }

    private function probe(): string
    {
        $i = $this->installed();
        $lines = [
            'os=Debian GNU/Linux 12 (bookworm), simulated',
            'arch=armhf',
            'php=' . ($i ? $this->state['php'] : (string) $this->state['php']),
            'sudo=' . ($this->state['sudo'] === 'nopasswd' ? 'yes' : 'password'),
            'agent_version=' . ($i['version'] ?? ''),
            'agent_driver=' . ($i['driver'] ?? ''),
            'interface_version=',
            'ptouch_print=' . (in_array('ptouch', explode(',', $i['driver'] ?? ''), true) ? 'ptouch-print v1.9' : ''),
            'service=' . ($i ? 'active' : 'unknown'),
        ];
        foreach ($this->state['usb'] as $u) {
            $lines[] = 'usb=' . implode(':', $u);
        }
        $lines[] = 'done=1';
        return implode("\n", $lines) . "\n";
    }

    private function install(string $command, string $input): int
    {
        if ($this->state['sudo'] === 'password' && strtok($input, "\n") !== $this->state['password']) {
            echo "sudo: 1 incorrect password attempt\n";
            return 1;
        }
        $config = (string) @file_get_contents($this->home() . '/.labeler-setup/src/Config.php');
        if (!preg_match("/VERSION = '([^']*)'/", $config, $m) || !is_file($this->home() . '/.labeler-setup/deploy/install.sh')) {
            echo "sh: 0: cannot open /home/pi/.labeler-setup/deploy/install.sh: No such file\n";
            return 2;
        }
        exec('rm -rf ' . escapeshellarg($this->home() . '/.labeler-setup'));
        if ($this->state['fail'] === 'install') {
            echo "==> Installing packages: php-cli\nE: Unable to locate package php-cli\n";
            return 100;
        }
        preg_match('/--driver ([a-z,]+)/', $command, $d);
        $previous = $this->installed();
        $token = $previous['token'] ?? bin2hex(random_bytes(24));
        file_put_contents($this->root . '/installed.json', (string) json_encode(['version' => $m[1], 'driver' => $d[1] ?? 'ptouch', 'token' => $token]));
        echo "==> Installing labeler-agent to /opt/labeler-agent\nprinter driver: {$d[1]}\n==> Printer agent ready. Give these two settings to the interface (Docker):\n"
            . "  LABELER_PRINTER_URL=http://192.0.2.10:8631\n  LABELER_PRINTER_TOKEN=$token\n";
        return 0;
    }
}
