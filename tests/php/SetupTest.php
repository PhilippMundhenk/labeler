<?php

declare(strict_types=1);

namespace Labeler\Tests;

use InvalidArgumentException;
use Labeler\Api;
use Labeler\Config;
use Labeler\Process;
use Labeler\Settings;
use Labeler\Setup;
use Labeler\Ssh;
use Labeler\Tar;

/**
 * The setup assistant (#154) against the simulated computer of tools/ssh-sim, with a Labeler
 * API on 127.0.0.1:8631 standing in for the printer agent it installs.
 */
final class SetupTest extends TestCase
{
    /** @var resource|null */
    private static $agent;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        self::$agent = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . Setup::AGENT_PORT, '-t', $root . '/public'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $root,
            ['LABELER_DATA_DIR' => '', 'PATH' => (string) getenv('PATH')]
        );
        for ($i = 0; $i < 100 && @file_get_contents('http://127.0.0.1:' . Setup::AGENT_PORT . '/api.php?action=health') === false; $i++) {
            usleep(50000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$agent)) {
            proc_terminate(self::$agent);
            proc_close(self::$agent);
        }
    }

    private static function bin(): string
    {
        return dirname(__DIR__, 2) . '/tools/ssh-sim';
    }

    private function sim(array $state = []): void
    {
        file_put_contents($this->tmp . '/sim.json', json_encode($state));
        $this->env('SSHSIM_STATE', $this->tmp . '/sim.json');
        $this->env('SSHSIM_ROOT', $this->tmp . '/pi');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->sim();
    }

    private function config(array $env = []): Config
    {
        return Config::load($this->tmp, null, $env + ['LABELER_DATA_DIR' => $this->tmp . '/data', 'LABELER_PTOUCH_BIN' => self::simBin()]);
    }

    private function assistant(array $env = []): Setup
    {
        $config = $this->config($env);
        return new Setup($config, dirname(__DIR__, 2), new Ssh((string) $config->get('data_dir'), dirname(__DIR__, 2), self::bin()));
    }

    private const PROBE = "os=Raspbian GNU/Linux 12 (bookworm)\narch=armhf\nphp=8.2.20\nsudo=yes\nagent_version=1.0.0\nagent_driver=ptouch\n"
        . "interface_version=\nptouch_print=ptouch-print v1.9\nservice=active\nusb=04f9:2061:PT-P700:A1B2\nusb=04f9:209b:QL-570:C3\n"
        . "usb=04f9:0001:Scanner:\nlp=/dev/usb/lp0\nnoise without equals\ndone=1\n";

    public function testProbeAndPlan(): void
    {
        $p = Setup::parseProbe(self::PROBE);
        $this->assertTrue($p['complete']);
        $this->assertTrue($p['sudo']);
        $this->assertSame(['ptouch'], $p['agent_drivers']);
        $this->assertSame(['ptouch', 'ql', ''], array_column($p['usb'], 'kind'));
        $this->assertSame(['/dev/usb/lp0'], $p['lp']);
        $this->assertSame(['agent_drivers' => ['ptouch']], array_intersect_key(Setup::parseProbe("agent_version=0.9\ndone=1"), ['agent_drivers' => 1]), 'old agents are ptouch');

        $plan = Setup::plan($p, '1.1.0');
        $this->assertSame(['ptouch', 'ql'], $plan['drivers'], 'what is set up plus what is plugged in');
        $this->assertSame(['update', 'driver-ql'], array_column($plan['actions'], 'id'));
        $this->assertFalse($plan['ok']);
        $this->assertTrue(Setup::plan($p, '1.0.0', ['ptouch'])['ok']);
        $this->assertSame(['driver-ql', 'remove-ptouch'], array_column(Setup::plan($p, '1.0.0', ['ql'])['actions'], 'id'));

        $fresh = Setup::parseProbe("sudo=password\nusb=04f9:2061:PT-P700:A\ndone=1");
        $plan = Setup::plan($fresh, '1.1.0');
        $this->assertSame(['install', 'php', 'driver-ptouch'], array_column($plan['actions'], 'id'));
        $this->assertStringContainsString('with ptouch-print', $plan['actions'][2]['text']);
        $this->assertSame(['ptouch'], Setup::plan(Setup::parseProbe('done=1'), '1.1.0')['drivers'], 'nothing plugged in: P-touch');
        $this->assertSame(['ql'], Setup::plan($fresh, '1.1.0', ['ql', 'laser'])['drivers']);

        $stopped = Setup::parseProbe("php=8.2\nagent_version=1.1.0\nagent_driver=ql\nservice=failed\ndone=1");
        $this->assertSame([['id' => 'service', 'text' => 'Start the printer agent (it is failed)']], Setup::plan($stopped, '1.1.0')['actions']);
        $this->assertTrue(Setup::plan(['agent_answers' => true] + $stopped, '1.1.0')['ok'], 'it answers: systemctl only could not tell');
        $this->assertFalse(Setup::plan(['agent_answers' => false, 'service' => 'active'] + $stopped, '1.1.0')['ok'], 'active, but it does not answer here');

        $this->expectException(InvalidArgumentException::class);
        Setup::plan(Setup::parseProbe('php=8.2'), '1.1.0');
    }

    public function testSmallParts(): void
    {
        $this->assertSame('ql', Setup::kind('QL-570'));
        $this->assertSame('ptouch', Setup::kind('P-touch D600'));
        $this->assertSame('', Setup::kind('MFC-L2700'));
        $this->assertSame('pi', Setup::hostId('PI', 22));
        $this->assertSame('pi-2222', Setup::hostId('pi', 2222));
        $this->assertSame('http://[fd00::1]:8631', Setup::agentUrl('fd00::1'));
        $this->assertStringContainsString('--driver ptouch,ql;', Setup::installCommand(['ptouch', 'ql', 'rm -rf /']));
        $this->assertStringContainsString('--driver ptouch;', Setup::installCommand(['$(reboot)']));
        foreach ([
            'pi@x: Permission denied (publickey).' => 'The user name or password was not accepted.',
            'Host key verification failed.' => 'different SSH host key',
            'ssh: connect to host x port 22: Connection refused' => 'cannot be reached over SSH: ssh: connect',
            "line\nsomething else" => 'SSH failed: something else',
            '' => 'SSH failed: no answer',
        ] as $output => $message) {
            $this->assertStringContainsString($message, Setup::sshProblem($output));
        }
        foreach ([['-oProxyCommand=x', 22, 'pi'], ['pi', 0, 'pi'], ['pi', 22, '-x'], ['a b', 22, 'pi']] as [$host, $port, $user]) {
            try {
                Ssh::check($host, $port, $user);
                $this->fail("accepted $host $port $user");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        Ssh::check('fd00::1', 22, 'pi');
        Ssh::check('printer-pi.lan', 65535, 'pi');
    }

    public function testTar(): void
    {
        $tar = (new Tar())->add('a/b.txt', "hello\n")->add('run', str_repeat('x', 1000), 0755)->bytes();
        $this->assertSame(0, strlen($tar) % 512);
        file_put_contents($this->tmp . '/t.tar', $tar);
        $list = Process::run(['tar', '-tvf', $this->tmp . '/t.tar'], 10);
        $this->assertSame(0, $list['code'], $list['output']);
        $this->assertMatchesRegularExpression('/-rwxr-xr-x .* 1000 .* run/', $list['output']);
        $this->assertSame("hello\n", Process::run(['tar', '-xOf', $this->tmp . '/t.tar', 'a/b.txt'], 10)['output']);
        foreach (['/etc/passwd', '../up', '', str_repeat('x', 100)] as $bad) {
            try {
                (new Tar())->add($bad, '');
                $this->fail("accepted $bad");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('unsuitable path', $e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        (new Tar())->addFile('x', $this->tmp . '/missing');
    }

    public function testSettingsAndConfig(): void
    {
        $s = new Settings($this->tmp . '/data');
        $this->assertSame([], $s->all());
        $this->assertSame('d', $s->get('x', 'd'));
        $this->assertTrue($s->update(static function (array $a): array {
            return ['printers' => [['id' => 'a', 'driver' => 'ql']], 'password' => 'hash'];
        }));
        $this->assertSame('600', substr(sprintf('%o', fileperms($this->tmp . '/data/settings.json')), -3));
        $this->assertSame([['id' => 'a', 'driver' => 'ql']], $this->config()->get('printers'));
        $this->assertSame('hash', $this->config()->get('password'));
        $this->assertSame('pw', $this->config(['LABELER_PASSWORD' => 'pw'])->get('password'), 'the environment wins');
        $this->assertSame([], $this->config(['LABELER_PRINTERS' => '[]', 'LABELER_DATA_DIR' => ''])->get('printers'));
        $this->assertFalse((new Settings(''))->enabled());
        $this->assertFalse((new Settings(''))->update(static function (array $a): array {
            return $a;
        }));
        file_put_contents($this->tmp . '/data/settings.json', 'broken');
        $this->assertSame([], $s->all());
        $this->assertFalse($this->config(['LABELER_SETUP_ASSISTANT' => 'false'])->get('setup_assistant'));
        $this->assertTrue($this->config(['LABELER_SETUP_ASSISTANT' => 'nonsense'])->get('setup_assistant'));
    }

    public function testSshAgainstTheSimulatedComputer(): void
    {
        $ssh = $this->assistant()->ssh();
        $this->assertStringStartsWith('ssh-ed25519 AAAASIMKEY', $ssh->publicKey());
        $this->assertSame($ssh->publicKey(), $ssh->publicKey(), 'made once');
        $scan = $ssh->scan('printer-pi', 22);
        $this->assertMatchesRegularExpression('/^SHA256:[A-Za-z0-9+\/]+ \(ED25519\)$/', $scan['fingerprint']);
        $this->assertFalse($ssh->known('printer-pi', 22));
        $this->assertSame(255, $ssh->run('printer-pi', 22, 'pi', 'true')['code'], 'unknown host key');
        $ssh->trust('printer-pi', 22, $scan['keys']);
        $ssh->trust('printer-pi', 22, $scan['keys']);
        $this->assertTrue($ssh->known('printer-pi', 22));
        $this->assertSame(1, substr_count((string) file_get_contents($this->tmp . '/data/ssh/known_hosts'), 'printer-pi'), 'replaced, not added twice');
        $this->assertStringContainsString('Permission denied', $ssh->run('printer-pi', 22, 'pi', 'true')['output'], 'no key there yet');
        $this->assertStringContainsString('Permission denied', $ssh->installKey('printer-pi', 22, 'pi', 'wrong')['output']);
        $this->assertSame(0, $ssh->installKey('printer-pi', 22, 'pi', 'raspberry')['code']);
        $this->assertSame(0, $ssh->installKey('printer-pi', 22, 'pi', 'raspberry')['code']);
        $this->assertSame(1, substr_count((string) file_get_contents($this->tmp . '/pi/home/.ssh/authorized_keys'), 'AAAASIMKEY'));
        $this->assertSame("ok\n", $ssh->run('printer-pi', 22, 'pi', 'echo ok')['output'], 'now with the key');

        // a server sends its keys in any order: the fingerprint is always the ED25519 one
        $this->sim(['key_types' => ['ssh-rsa', 'ssh-dss', 'ecdsa-sha2-nistp256', 'ssh-ed25519']]);
        $this->assertSame($scan['fingerprint'], $ssh->scan('printer-pi', 22)['fingerprint']);
        $this->sim(['key_types' => ['ssh-dss', 'ssh-rsa']]);
        $this->assertStringEndsWith('(RSA)', $ssh->scan('printer-pi', 22)['fingerprint']);
        $this->sim(['key_types' => ['sk-unknown-type']]);
        try {
            $ssh->scan('printer-pi', 22);
            $this->fail('read an unknown key');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('cannot read the SSH host key', $e->getMessage());
        }
        $this->sim();
        try {
            $ssh->scan('nowhere', 22);
            $this->fail('scanned nowhere');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no SSH server answers at nowhere', $e->getMessage());
        }
        $readOnly = new Ssh('/proc/labeler-cannot-write', dirname(__DIR__, 2), self::bin());
        $this->expectException(InvalidArgumentException::class);
        $readOnly->publicKey();
    }

    private function trusted(Setup $setup): void
    {
        $setup->ssh()->trust('127.0.0.1', 22, $setup->ssh()->scan('127.0.0.1', 22)['keys']);
        $setup->ssh()->installKey('127.0.0.1', 22, 'pi', 'raspberry');
    }

    public function testAJobSetsUpTheComputerAndRegistersItsPrinters(): void
    {
        $setup = $this->assistant(['LABELER_PRINTER_URL' => 'http://old-pi:8631', 'LABELER_PRINTER_TOKEN' => 't0']);
        $this->trusted($setup);
        $probe = $setup->probe('127.0.0.1', 22, 'pi');
        $this->assertSame(['ptouch'], array_values(array_filter(array_column($probe['usb'], 'kind'))));
        $this->assertSame('', $probe['agent_version']);

        $id = $setup->createJob(['host' => '127.0.0.1', 'port' => 22, 'user' => 'pi', 'drivers' => ['ptouch', 'ql']]);
        $this->assertSame('queued', $setup->job($id)['state']);
        $this->assertTrue($setup->run($id));
        $job = $setup->job($id);
        $this->assertSame('done', $job['state'], (string) json_encode($job));
        $this->assertStringContainsString('printer driver: ptouch,ql', implode("\n", $job['log']));
        $this->assertStringNotContainsString('TOKEN', implode("\n", $job['log']), 'the token stays out of the log');
        $printers = (new Settings($this->tmp . '/data'))->get('printers');
        $this->assertSame(['agent', '127-0-0-1-ptouch', '127-0-0-1-ql'], array_column($printers, 'id'), 'the earlier agent stays');
        $this->assertSame(['http://127.0.0.1:8631', 'ql', '127.0.0.1'], [$printers[2]['url'], $printers[2]['printer'], $printers[2]['host']]);
        $this->assertSame(48, strlen($printers[2]['token']));
        $this->assertSame(['127.0.0.1'], array_keys($setup->hosts()));
        $this->assertSame(Config::VERSION, Setup::parseProbe(Process::run([self::bin() . '/ssh', '-o', 'UserKnownHostsFile=' . $this->tmp . '/data/ssh/known_hosts', '-i', $this->tmp . '/data/ssh/id_ed25519', '-l', 'pi', '--', '127.0.0.1', 'sh -s'], 10)['output'])['agent_version']);

        // later: only the QL, and the same token again
        $again = $setup->createJob(['host' => '127.0.0.1', 'port' => 22, 'user' => 'pi', 'drivers' => ['ql']]);
        $this->assertTrue($setup->run($again));
        $after = (new Settings($this->tmp . '/data'))->get('printers');
        $this->assertSame(['agent', '127-0-0-1-ql'], array_column($after, 'id'));
        $this->assertSame($printers[2]['token'], $after[1]['token']);

        $setup->forget('127.0.0.1');
        $this->assertSame(['agent'], array_column((new Settings($this->tmp . '/data'))->get('printers'), 'id'));
        $this->assertSame([], $setup->hosts());
        $this->assertNull($setup->job('nonsense'));
        $this->assertNull($setup->job('0123456789abcdef'));
        $this->assertFalse($setup->run('0123456789abcdef'));
    }

    public function testJobsThatFail(): void
    {
        $this->sim(['sudo' => 'password']);
        $setup = $this->assistant();
        $this->trusted($setup);
        $id = $setup->createJob(['host' => '127.0.0.1', 'port' => 22, 'user' => 'pi', 'drivers' => ['ql']]);
        $this->assertFalse($setup->run($id, 'wrong'));
        $this->assertSame('sudo needs the password of that user: enter it and try again', $setup->job($id)['result']['error']);
        $id = $setup->createJob(['host' => '127.0.0.1', 'port' => 22, 'user' => 'pi', 'drivers' => ['ql']]);
        $this->assertTrue($setup->run($id, 'raspberry'), 'with the right sudo password');

        $this->sim(['fail' => 'install']);
        $id = $setup->createJob(['host' => '127.0.0.1', 'port' => 22, 'user' => 'pi', 'drivers' => ['ql']]);
        $this->assertFalse($setup->run($id));
        $this->assertSame('install.sh failed (see the log)', $setup->job($id)['result']['error']);
        $this->assertContains('E: Unable to locate package php-cli', $setup->job($id)['log']);

        // printer-pi: installed, but no agent answers there
        $this->sim();
        $setup->ssh()->trust('printer-pi', 22, $setup->ssh()->scan('printer-pi', 22)['keys']);
        $id = $setup->createJob(['host' => 'printer-pi', 'port' => 22, 'user' => 'pi', 'drivers' => ['ql']]);
        $this->assertFalse($setup->run($id, '', 30));
        $this->assertStringContainsString('cannot reach it at http://printer-pi:8631', $setup->job($id)['result']['error']);

        // the key is not there (another computer, say): the upload fails
        unlink($this->tmp . '/pi/home/.ssh/authorized_keys');
        $id = $setup->createJob(['host' => 'printer-pi', 'port' => 22, 'user' => 'pi', 'drivers' => ['ql']]);
        $this->assertFalse($setup->run($id));
        $this->assertSame('The user name or password was not accepted.', $setup->job($id)['result']['error']);
        $this->expectException(InvalidArgumentException::class);
        $setup->probe('printer-pi', 22, 'pi');
    }

    /** @return array{0: int, 1: array<string, mixed>, 2: array<string, string>} */
    private function call(Api $api, string $method, string $action, array $body = [], array $query = [], array $cookies = []): array
    {
        [$status, $headers, $raw] = $api->handle($method, ['action' => $action] + $query, $method === 'POST' ? (string) json_encode($body) : '', 'application/json', '', $cookies)->parts();
        return [$status, json_decode($raw, true), $headers];
    }

    public function testTheApi(): void
    {
        Api::$sshBin = self::bin();
        Api::$loginDelayMs = 0;
        try {
            $open = new Api($this->config());
            [$status, $body] = $this->call($open, 'GET', 'setup');
            $this->assertSame([200, false, true, []], [$status, $body['password'], $body['writable'], $body['hosts']]);
            [$status, $body] = $this->call($open, 'POST', 'setup-scan', ['host' => '127.0.0.1']);
            $this->assertSame([403, true], [$status, $body['password_needed']]);
            $this->assertSame(422, $this->call($open, 'POST', 'setup-password', ['password' => 'short'])[0]);
            [$status, , $headers] = $this->call($open, 'POST', 'setup-password', ['password' => 'a good password']);
            $this->assertSame(200, $status);
            preg_match('/labeler_session=([^;]+)/', $headers['Set-Cookie'], $m);
            $cookie = ['labeler_session' => $m[1]];

            $api = new Api($this->config());
            $this->assertSame(401, $this->call($api, 'GET', 'setup')[0], 'now it needs the login');
            $this->assertSame(409, $this->call($api, 'POST', 'setup-password', ['password' => 'another password'], [], $cookie)[0]);
            $this->assertSame(415, $api->handle('POST', ['action' => 'setup-scan'], 'x', 'text/plain', '', $cookie)->parts()[0]);
            $this->assertSame(400, $api->handle('POST', ['action' => 'setup-scan'], 'x', 'application/json', '', $cookie)->parts()[0]);
            [$status, $body] = $this->call($api, 'POST', 'setup-scan', ['host' => '-oProxyCommand=x'], [], $cookie);
            $this->assertSame([422, 'enter a host name or IP address, e.g. printer-pi or 192.168.1.20'], [$status, $body['error']]);
            [$status, $scan] = $this->call($api, 'POST', 'setup-scan', ['host' => '127.0.0.1', 'port' => 22], [], $cookie);
            $this->assertSame([200, false], [$status, $scan['known']]);
            $target = ['host' => '127.0.0.1', 'port' => 22, 'user' => 'pi'];
            $this->assertSame(409, $this->call($api, 'POST', 'setup-probe', $target, [], $cookie)[0], 'not confirmed');
            $this->assertSame(409, $this->call($api, 'POST', 'setup-probe', $target + ['fingerprint' => 'SHA256:other (ED25519)'], [], $cookie)[0]);
            [$status, $body] = $this->call($api, 'POST', 'setup-probe', $target + ['fingerprint' => $scan['fingerprint'], 'password' => 'wrong'], [], $cookie);
            $this->assertSame([422, 'The user name or password was not accepted.'], [$status, $body['error']]);
            [$status, $body] = $this->call($api, 'POST', 'setup-probe', $target + ['password' => 'raspberry'], [], $cookie);
            $this->assertSame(200, $status, (string) json_encode($body));
            $this->assertSame(['127.0.0.1', ['ptouch'], false], [$body['host_id'], $body['plan']['drivers'], $body['known']]);
            [, $body] = $this->call($api, 'POST', 'setup-probe', $target + ['drivers' => ['ql']], [], $cookie);
            $this->assertSame(['ql'], $body['plan']['drivers'], 'with the key, other drivers');

            $this->assertSame(422, $this->call($api, 'POST', 'setup-apply', $target + ['drivers' => ['laser']], [], $cookie)[0]);
            [$status, $body] = $this->call($api, 'POST', 'setup-apply', $target + ['drivers' => ['ql']], [], $cookie);
            $this->assertSame(202, $status);
            $job = null;
            for ($i = 0; $i < 200; $i++) {
                [, $job] = $this->call($api, 'GET', 'setup-job', [], ['job' => $body['job']], $cookie);
                if (in_array($job['state'], ['done', 'failed'], true)) {
                    break;
                }
                usleep(100000);
            }
            $this->assertSame('done', $job['state'], (string) json_encode($job));
            $this->assertSame([['id' => '127-0-0-1-ql', 'name' => 'Brother QL on 127.0.0.1']], $job['result']['printers'], 'no token for the browser');
            $this->assertSame(404, $this->call($api, 'GET', 'setup-job', [], ['job' => 'x'], $cookie)[0]);
            [, $body] = $this->call($api, 'GET', 'setup', [], [], $cookie);
            $this->assertSame(['127.0.0.1'], array_column($body['hosts'], 'id'));
            [, $body] = $this->call(new Api($this->config()), 'GET', 'status', [], [], $cookie);
            $this->assertSame(['127-0-0-1-ql'], array_column($body['printers'], 'id'), 'the new printer is there at once');
            $this->assertSame(200, $this->call($api, 'POST', 'setup-forget', ['host_id' => '127.0.0.1'], [], $cookie)[0]);

            [$status, $body] = $this->call(new Api($this->config(['LABELER_SETUP_ASSISTANT' => '0'])), 'GET', 'setup', [], [], $cookie);
            $this->assertSame([403, 'the setup assistant is switched off (setup_assistant)'], [$status, $body['error']]);
        } finally {
            Api::$sshBin = '';
            Api::$loginDelayMs = 1000;
        }
    }
}
