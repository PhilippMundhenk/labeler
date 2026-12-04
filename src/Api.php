<?php

declare(strict_types=1);

namespace Labeler;

use InvalidArgumentException;

/**
 * JSON API behind public/api.php. Independent of PHP's request globals so it can be tested.
 */
final class Api
{
    private const FONT_TYPES = [
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
    ];

    private Config $config;
    /** @var list<Target> */
    private array $targets;
    private Target $target;
    private Driver $printer;
    private Log $log;
    private ?Remote $remote;
    private Session $session;
    private string $serial = '';
    /** Delay after a wrong password, against guessing; tests set it to 0. */
    public static int $loginDelayMs = 1000;

    public function __construct(Config $config, ?Driver $printer = null, ?Log $log = null)
    {
        $this->config = $config;
        $this->log = $log ?? new Log((string) $config->get('data_dir'), (int) $config->get('log_entries'));
        $this->targets = $printer !== null
            ? [new Target($printer->name(), $printer->name(), $printer)]
            : Targets::fromConfig($config);
        $this->select($this->targets[0]);
        $this->session = new Session((string) $config->get('password'), (string) $config->get('data_dir'));
    }

    private function select(Target $target): void
    {
        $this->target = $target;
        $this->remote = $target->remote;
        // an agent's own driver is unknown here: the configured one (the first) stands in for
        // answers without the agent
        $first = trim(explode(',', (string) $this->config->get('printer_driver'))[0]);
        $this->printer = $target->driver ?? Drivers::create($this->config->with(['printer_driver' => $first]));
    }

    /**
     * @param array<string, string> $query
     * @param string $authorization value of the Authorization header
     * @param array<string, string> $cookies
     * @param bool $secure the request came in over HTTPS
     * @return Response
     */
    public function handle(string $method, array $query, string $body, string $contentType, string $authorization = '', array $cookies = [], bool $secure = false, string $host = ''): Response
    {
        $action = $query['action'] ?? '';
        $routes = [
            'health' => ['GET', 'health'],
            'status' => ['GET', 'status'],
            'print' => ['POST', 'print'],
            'fonts' => ['GET', 'fonts'],
            'font' => ['GET', 'font'],
            'log' => ['GET', 'log'],
            'printers' => ['GET', 'printers'],
            'overview' => ['GET', 'overview'],
            'login' => ['POST', 'login'],
            'labels' => ['GET', 'labels'],
            'label-save' => ['POST', 'labelSave'],
            'label-delete' => ['POST', 'labelDelete'],
            'logout' => ['POST', 'logout'],
            'setup' => ['GET', 'setup'],
            'setup-password' => ['POST', 'setupPassword'],
            'setup-scan' => ['POST', 'setupScan'],
            'setup-probe' => ['POST', 'setupProbe'],
            'setup-apply' => ['POST', 'setupApply'],
            'setup-job' => ['GET', 'setupJob'],
            'setup-forget' => ['POST', 'setupForget'],
        ];
        if (!isset($routes[$action])) {
            return Response::json(404, ['error' => 'unknown action']);
        }
        [$allowed, $handler] = $routes[$action];
        if ($method !== $allowed && !($method === 'HEAD' && $allowed === 'GET')) {
            return Response::json(405, ['error' => "use $allowed"], ['Allow' => $allowed]);
        }
        $token = (string) $this->config->get('token');
        if ($action !== 'health' && $token === '' && !$this->session->enabled() && !$this->hostAllowed($host)) {
            // DNS rebinding: a foreign web page whose name points here must not use the API
            return Response::json(403, ['error' => "the host name $host is not allowed: add it to allowed_hosts, or set a password"]);
        }
        $given = preg_match('/^Bearer\s+(\S+)$/i', trim($authorization), $m) ? $m[1] : '';
        $tokenOk = $token !== '' && hash_equals($token, $given);
        if (!in_array($action, ['health', 'login', 'logout'], true)) {
            if ($this->session->enabled()) {
                if (!$tokenOk && !$this->session->valid($cookies[Session::COOKIE] ?? null, time())) {
                    return Response::json(401, ['error' => 'please log in', 'login' => true]);
                }
            } elseif ($token !== '' && !$tokenOk) {
                return Response::json(401, ['error' => 'access token missing or wrong'], ['WWW-Authenticate' => 'Bearer']);
            }
        }
        if ($handler === 'login') {
            return $this->login($body, $secure);
        }
        if (strpos($action, 'setup') === 0) {
            return $this->setupAction($action, $handler, $query, $body, $contentType, $secure);
        }
        if ($handler === 'logout') {
            return Response::json(200, ['ok' => true], ['Set-Cookie' => Session::cookie('', $secure, 0)]);
        }
        $wanted = (string) ($query['printer'] ?? '');
        if ($wanted !== '') {
            $found = null;
            foreach ($this->targets as $target) {
                if ($target->id === $wanted) {
                    $found = $target;
                }
            }
            if ($found === null) {
                return Response::json(400, ['error' => "there is no printer \"" . substr($wanted, 0, 40) . "\""]);
            }
            $this->select($found);
        }
        $serial = (string) ($query['serial'] ?? '');
        if ($serial !== '' && !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $serial)) {
            return Response::json(400, ['error' => 'invalid printer serial number']);
        }
        if ($serial !== '') {
            $this->serial = $serial;
            $this->printer = $this->printer->withSerial($serial);
        }
        if ($handler === 'print') {
            return $this->print($body, $contentType);
        }
        if ($handler === 'labelSave' || $handler === 'labelDelete') {
            return $this->changeLabels($handler, $body, $contentType);
        }
        if ($handler === 'font') {
            return $this->font($query['file'] ?? '');
        }
        return $this->$handler();
    }

    /** Where the simulated ssh is for the tests; empty: OpenSSH from PATH. */
    public static string $sshBin = '';

    /** @param array<string, string> $query */
    private function setupAction(string $action, string $handler, array $query, string $body, string $contentType, bool $secure): Response
    {
        if (!$this->config->get('setup_assistant')) {
            return Response::json(403, ['error' => 'the setup assistant is switched off (setup_assistant)']);
        }
        $root = dirname(__DIR__);
        if ($handler === 'setup') {
            $setup = new Setup($this->config, $root, new Ssh((string) $this->config->get('data_dir'), $root, self::$sshBin));
            return Response::json(200, [
                'password' => $this->session->enabled(),
                'writable' => (new Settings((string) $this->config->get('data_dir')))->enabled(),
                'version' => Config::VERSION,
                'hosts' => $this->session->enabled() ? array_values($setup->hosts()) : [],
            ]);
        }
        $request = [];
        if ($handler !== 'setupJob') {
            if (stripos($contentType, 'application/json') !== 0) {
                return Response::json(415, ['error' => 'send application/json']);
            }
            $request = json_decode($body, true);
            if (!is_array($request)) {
                return Response::json(400, ['error' => 'expected a JSON object']);
            }
        }
        if ($handler === 'setupPassword') {
            return $this->setupPassword($request, $secure);
        }
        if (!$this->session->enabled()) {
            // it can run commands as root on other computers: never on an interface without a password
            return Response::json(403, ['error' => 'set a password for Labeler first', 'password_needed' => true]);
        }
        $setup = new Setup($this->config, $root, new Ssh((string) $this->config->get('data_dir'), $root, self::$sshBin));
        try {
            return $this->$handler($setup, $request, $query);
        } catch (InvalidArgumentException $e) {
            return Response::json(422, ['error' => $e->getMessage()]);
        }
    }

    /** @param array<string, mixed> $request */
    private function setupPassword(array $request, bool $secure): Response
    {
        if ($this->session->enabled()) {
            return Response::json(409, ['error' => 'Labeler has a password already']);
        }
        $password = is_string($request['password'] ?? null) ? $request['password'] : '';
        if (strlen($password) < 8) {
            return Response::json(422, ['error' => 'the password needs at least 8 characters']);
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $settings = new Settings((string) $this->config->get('data_dir'));
        if (!$settings->update(static function (array $s) use ($hash): array {
            $s['password'] = $hash;
            return $s;
        })) {
            return Response::json(500, ['error' => 'the data folder is not writable']);
        }
        $session = new Session($hash, (string) $this->config->get('data_dir'));
        return Response::json(200, ['ok' => true], ['Set-Cookie' => Session::cookie($session->issue(time()), $secure, Session::LIFETIME)]);
    }

    /**
     * @param array<string, mixed> $r
     * @return array{0: string, 1: int, 2: string}
     */
    private static function target(array $r): array
    {
        $host = trim((string) ($r['host'] ?? ''));
        $port = (int) ($r['port'] ?? 22);
        $user = trim((string) ($r['user'] ?? ''));
        Ssh::check($host, $port, $user === '' ? 'x' : $user);
        return [$host, $port, $user];
    }

    /** @param array<string, mixed> $r */
    private function setupScan(Setup $setup, array $r): Response
    {
        [$host, $port] = self::target($r);
        $scan = $setup->ssh()->scan($host, $port);
        return Response::json(200, ['fingerprint' => $scan['fingerprint'], 'known' => $setup->ssh()->known($host, $port)]);
    }

    /**
     * Trusts the host key the user confirmed (scanned again here: the browser's copy is not
     * trusted), installs this interface's key with the password, looks at the computer.
     *
     * @param array<string, mixed> $r
     */
    private function setupProbe(Setup $setup, array $r): Response
    {
        [$host, $port, $user] = self::target($r);
        $fingerprint = (string) ($r['fingerprint'] ?? '');
        if ($fingerprint !== '') {
            $scan = $setup->ssh()->scan($host, $port);
            if ($scan['fingerprint'] !== $fingerprint) {
                return Response::json(409, ['error' => 'the SSH host key changed while you looked at it: start again']);
            }
            $setup->ssh()->trust($host, $port, $scan['keys']);
        } elseif (!$setup->ssh()->known($host, $port)) {
            return Response::json(409, ['error' => 'confirm the SSH host key first']);
        }
        $password = (string) ($r['password'] ?? '');
        if ($password !== '') {
            $key = $setup->ssh()->installKey($host, $port, $user, $password);
            if ($key['code'] !== 0) {
                return Response::json(422, ['error' => Setup::sshProblem($key['output'])]);
            }
        }
        $probe = $setup->probe($host, $port, $user);
        $drivers = isset($r['drivers']) && is_array($r['drivers']) ? array_map('strval', $r['drivers']) : null;
        return Response::json(200, [
            'host_id' => Setup::hostId($host, $port),
            'probe' => $probe,
            'plan' => Setup::plan($probe, Config::VERSION, $drivers),
            'known' => isset($setup->hosts()[Setup::hostId($host, $port)]),
        ]);
    }

    /** @param array<string, mixed> $r */
    private function setupApply(Setup $setup, array $r): Response
    {
        [$host, $port, $user] = self::target($r);
        $drivers = array_values(array_intersect(['ptouch', 'ql'], array_map('strval', (array) ($r['drivers'] ?? []))));
        if ($drivers === []) {
            return Response::json(422, ['error' => 'choose at least one kind of printer']);
        }
        $id = $setup->createJob(['host' => $host, 'port' => $port, 'user' => $user, 'drivers' => $drivers]);
        $setup->start($id, (string) ($r['sudo_password'] ?? ''), self::$sshBin);
        return Response::json(202, ['job' => $id]);
    }

    /**
     * @param array<string, mixed> $r
     * @param array<string, string> $query
     */
    private function setupJob(Setup $setup, array $r, array $query): Response
    {
        $job = $setup->job((string) ($query['job'] ?? ''));
        return $job === null ? Response::json(404, ['error' => 'no such job']) : Response::json(200, $job);
    }

    /** @param array<string, mixed> $r */
    private function setupForget(Setup $setup, array $r): Response
    {
        $setup->forget((string) ($r['host_id'] ?? ''));
        return Response::json(200, ['ok' => true]);
    }

    private function labels(): Response
    {
        $labels = new Labels((string) $this->config->get('data_dir'));
        return Response::json(200, ['enabled' => $labels->enabled(), 'labels' => (object) $labels->all()]);
    }

    private function changeLabels(string $handler, string $body, string $contentType): Response
    {
        if (stripos($contentType, 'application/json') !== 0) {
            return Response::json(415, ['error' => 'send application/json']);
        }
        $request = json_decode($body, true);
        if (!is_array($request) || !is_string($request['name'] ?? null)) {
            return Response::json(400, ['error' => 'expected {"name": "..."}']);
        }
        $labels = new Labels((string) $this->config->get('data_dir'));
        try {
            if ($handler === 'labelSave') {
                $labels->save($request['name'], $request['label'] ?? null);
            } else {
                $labels->delete($request['name']);
            }
        } catch (InvalidArgumentException $e) {
            return Response::json(422, ['error' => $e->getMessage()]);
        }
        return Response::json(200, ['ok' => true]);
    }

    private function login(string $body, bool $secure): Response
    {
        if (!$this->session->enabled()) {
            return Response::json(400, ['error' => 'no password is set']);
        }
        $request = json_decode($body, true);
        $password = is_array($request) && is_string($request['password'] ?? null) ? $request['password'] : '';
        if (!$this->session->verify($password)) {
            usleep(self::$loginDelayMs * 1000);
            return Response::json(401, ['error' => 'wrong password', 'login' => true]);
        }
        return Response::json(200, ['ok' => true], [
            'Set-Cookie' => Session::cookie($this->session->issue(time()), $secure, Session::LIFETIME),
        ]);
    }

    /**
     * Host names an open API (no password, no token) answers for: IP addresses, localhost, local
     * names and the names in allowed_hosts. An empty host (not from a browser) is fine.
     */
    public function hostAllowed(string $host): bool
    {
        $name = strtolower(trim($host));
        if (preg_match('/^\[[0-9a-f:.]+\](:\d+)?$/', $name)) {
            return true; // IPv6 literal
        }
        $name = preg_replace('/:\d+$/', '', $name) ?? $name;
        if ($name === '' || $name === 'localhost' || filter_var($name, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        if (strpos($name, '.') === false || preg_match('/\.(local|lan|home\.arpa|internal|localhost)\.?$/', $name)) {
            return true;
        }
        foreach (explode(',', strtolower((string) $this->config->get('allowed_hosts'))) as $allowed) {
            $allowed = trim($allowed);
            if ($allowed === '*' || ($allowed !== '' && $allowed === $name)) {
                return true;
            }
        }
        return false;
    }

    private function health(): Response
    {
        return Response::json(200, ['ok' => true, 'version' => Config::VERSION]);
    }

    private function status(): Response
    {
        $data = $this->statusData();
        $data['printer_id'] = $this->target->id;
        $data['printer_name'] = $this->target->name;
        $data['printers'] = array_map(static function (Target $t): array {
            return ['id' => $t->id, 'name' => $t->name, 'kind' => $t->kind()];
        }, $this->targets);
        return Response::json(200, $data);
    }

    /**
     * The state of every printer at once, for the printer picker. Asks each printer in turn.
     */
    private function overview(): Response
    {
        $printers = [];
        foreach ($this->targets as $target) {
            $this->select($target);
            $this->serial = '';
            $data = $this->statusData();
            $printers[] = [
                'id' => $target->id,
                'name' => $target->name,
                'driver' => $data['driver'],
                'agent' => $data['agent'] !== null,
                'printer' => $data['printer'],
            ];
        }
        return Response::json(200, ['printers' => $printers]);
    }

    /** @return array<string, mixed> */
    private function statusData(): array
    {
        if ($this->remote !== null) {
            return $this->remoteStatus($this->remote);
        }
        $version = $this->printer->version();
        $info = $this->printer->info();
        return [
            'app_version' => Config::VERSION,
            'driver' => $this->printer->name(),
            'ptouch_version' => $this->printer->name() === 'ptouch' ? $version : null,
            'driver_version' => $version,
            'features' => $this->printer->features(),
            'max_copies' => (int) $this->config->get('max_copies'),
            'icon_api' => (string) $this->config->get('icon_api'),
            'password' => $this->session->enabled(),
            'shared_labels' => (new Labels((string) $this->config->get('data_dir')))->enabled(),
            'printer' => $info,
            'agent' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function remoteStatus(Remote $remote): array
    {
        $result = $remote->call('GET', 'status', '', $this->serial, $this->target->remotePrinter);
        $data = $result['data'] ?? [];
        if ($result['status'] === 200 && isset($data['printer']) && is_array($data['printer'])) {
            $printer = $data['printer'];
            // agents before 1.1 do not name their driver: they only know ptouch-print
            $driver = is_string($data['driver'] ?? null) ? $data['driver'] : 'ptouch';
            $version = $data['ptouch_version'] ?? null;
            $driverVersion = $data['driver_version'] ?? $version;
            $features = $data['features'] ?? [];
            $maxCopies = min((int) $this->config->get('max_copies'), (int) ($data['max_copies'] ?? PHP_INT_MAX));
        } else {
            $printer = $this->printer->offline($this->remoteProblem($remote, $result));
            $driver = $this->printer->name();
            $version = null;
            $driverVersion = null;
            $features = $this->printer->offlineFeatures();
            $maxCopies = (int) $this->config->get('max_copies');
        }
        return [
            'app_version' => Config::VERSION,
            'driver' => $driver,
            'ptouch_version' => $version,
            'driver_version' => $driverVersion,
            'features' => $features,
            'max_copies' => $maxCopies,
            'icon_api' => (string) $this->config->get('icon_api'),
            'password' => $this->session->enabled(),
            'shared_labels' => (new Labels((string) $this->config->get('data_dir')))->enabled(),
            'printer' => $printer,
            'agent' => ['url' => $remote->url(), 'version' => $data['app_version'] ?? null, 'reachable' => $result['status'] !== 0],
        ];
    }

    /** @param array{status: int, data: array<string, mixed>|null, error: string} $result */
    private function remoteProblem(Remote $remote, array $result): string
    {
        if ($result['status'] === 0) {
            return "The printer agent at {$remote->url()} cannot be reached: {$result['error']}.";
        }
        if ($result['status'] === 401) {
            return 'The printer agent refused the access token. Set printer_token to the token of the agent.';
        }
        $error = is_array($result['data']) && isset($result['data']['error']) ? (string) $result['data']['error'] : $result['error'];
        return "The printer agent answered HTTP {$result['status']}: {$error}.";
    }

    private function forward(string $method, string $action, string $body = ''): Response
    {
        $remote = $this->remote;
        assert($remote !== null);
        $result = $remote->call($method, $action, $body, $this->serial, $this->target->remotePrinter);
        if ($result['status'] === 0 || $result['status'] === 401 || $result['data'] === null) {
            return Response::json(502, ['ok' => false, 'error' => $this->remoteProblem($remote, $result), 'output' => '']);
        }
        return Response::json($result['status'], $result['data']);
    }

    private function print(string $body, string $contentType): Response
    {
        // A JSON content type cannot be sent cross-site without a CORS preflight,
        // which this API never answers: other web pages cannot print.
        if (stripos($contentType, 'application/json') !== 0) {
            return Response::json(415, ['error' => 'send application/json']);
        }
        $maxBytes = (int) $this->config->get('max_upload_bytes');
        if (strlen($body) > $maxBytes * 4 / 3 + 1000) {
            return Response::json(413, ['error' => 'the label is too large']);
        }
        $request = json_decode($body, true);
        if (!is_array($request) || !isset($request['png']) || !is_string($request['png'])) {
            return Response::json(400, ['error' => 'expected {"png": "<base64>"}']);
        }
        if ($this->remote !== null) {
            return $this->forward('POST', 'print', $body);
        }
        $png = base64_decode(preg_replace('/^data:image\/png;base64,/', '', $request['png']), true);
        if ($png === false || $png === '') {
            return Response::json(400, ['error' => 'png is not valid base64']);
        }
        if (strlen($png) > $maxBytes) {
            return Response::json(413, ['error' => 'the label is too large']);
        }
        $copies = (int) ($request['copies'] ?? 1);
        $maxCopies = max(1, (int) $this->config->get('max_copies'));
        if ($copies < 1 || $copies > $maxCopies) {
            return Response::json(400, ['error' => "copies must be between 1 and $maxCopies"]);
        }
        $extra = ['halfcut' => !empty($request['halfcut']), 'hires' => !empty($request['hires'])];
        foreach (['feed' => [0, 1000], 'cut_every' => [1, 99]] as $key => [$min, $max]) {
            if (!isset($request[$key]) || $request[$key] === '') {
                continue;
            }
            if (!is_int($request[$key]) || $request[$key] < $min || $request[$key] > $max) {
                return Response::json(400, ['error' => "$key must be a whole number between $min and $max"]);
            }
            $extra[$key] = $request[$key];
        }

        $info = $this->printer->info();
        if (!$info['ready']) {
            return Response::json(503, ['error' => $info['message'], 'printer' => $info]);
        }
        try {
            $size = Png::inspect($png, (int) $info['tape_px']);
        } catch (InvalidArgumentException $e) {
            return Response::json(422, ['error' => $e->getMessage()]);
        }

        $base = tempnam(sys_get_temp_dir(), 'labeler');
        $file = $base === false ? false : $base . '.png';
        if ($file === false || !rename($base, $file) || file_put_contents($file, $png) === false) {
            return Response::json(500, ['error' => 'cannot write a temporary file']);
        }
        try {
            $result = $this->printer->printImage(
                $file,
                $copies,
                !empty($request['chain']),
                !empty($request['precut']),
                $extra
            );
        } finally {
            @unlink($file);
        }
        // ptouch-print does not notice errors during printing (exit code 0 after a cutter jam
        // or an opened cover), so ask the printer once more
        if ($result['ok']) {
            $after = $this->printer->info();
            if (!$after['ready']) {
                $result['ok'] = false;
                $result['output'] = trim($result['output'] . "
" . $after['message']);
                $result['problem'] = 'After printing, the printer reports: ' . $after['message'];
            }
        }
        // in high resolution a pixel column is half as long along the tape
        $dpiAlong = max(1, (int) $info['dpi']) * ($extra['hires'] && $this->printer->supports('hires') ? 2 : 1);
        $lengthMm = round($size['width'] / $dpiAlong * 25.4, 1);
        return Response::json($result['ok'] ? 200 : 502, [
            'ok' => $result['ok'],
            'error' => $result['ok'] ? null : ($result['problem'] ?? 'ptouch-print reported a problem'),
            'output' => $result['output'],
            'notes' => $result['notes'],
            'width_px' => $size['width'],
            'height_px' => $size['height'],
            'length_mm' => $lengthMm,
            'copies' => $copies,
        ]);
    }

    /** @return list<array{name: string, file: string}> */
    public function fontList(): array
    {
        $dir = (string) $this->config->get('fonts_dir');
        if ($dir === '' || !is_dir($dir)) {
            return [];
        }
        $fonts = [];
        foreach ((array) scandir($dir) as $file) {
            $file = (string) $file;
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if ($file[0] === '.' || !isset(self::FONT_TYPES[$ext])) {
                continue;
            }
            $name = trim((string) preg_replace('/[-_]+/', ' ', pathinfo($file, PATHINFO_FILENAME)));
            $fonts[] = ['name' => $name, 'file' => $file];
        }
        usort($fonts, static function (array $a, array $b): int {
            return strcasecmp($a['name'], $b['name']);
        });
        return $fonts;
    }

    private function fonts(): Response
    {
        return Response::json(200, ['fonts' => $this->fontList()]);
    }

    private function font(string $file): Response
    {
        foreach ($this->fontList() as $font) {
            if ($font['file'] === $file) {
                $path = rtrim((string) $this->config->get('fonts_dir'), '/\\') . '/' . $file;
                $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                return new Response(200, (string) file_get_contents($path), [
                    'Content-Type' => self::FONT_TYPES[$ext],
                    'Cache-Control' => 'public, max-age=86400',
                ]);
            }
        }
        return Response::json(404, ['error' => 'no such font']);
    }

    private function printers(): Response
    {
        if ($this->remote !== null) {
            return $this->forward('GET', 'printers');
        }
        $printers = $this->printer->connected();
        return Response::json(200, ['supported' => $printers !== null, 'printers' => $printers ?? []]);
    }

    private function log(): Response
    {
        if ($this->remote !== null) {
            return $this->forward('GET', 'log');
        }
        return Response::json(200, ['enabled' => $this->log->enabled(), 'entries' => $this->log->entries()]);
    }
}
