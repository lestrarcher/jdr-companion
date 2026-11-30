<?php
declare(strict_types=1);

// Local, read-only HTTP comparison. Never expose this router under public/.
define('PERF_LIBRARY', true);
require __DIR__.'/benchmark.php';

if (PHP_SAPI === 'cli-server') {
    try {
        if (!is_file('/.dockerenv') || getenv('PERF_DASHBOARD') !== '1'
            || parse_url(getenv('DATABASE_URL'), PHP_URL_HOST) !== 'database'
            || getenv('PGOPTIONS') !== '-c default_transaction_read_only=on'
            || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
            || !preg_match('~^/sessions/\d+/characters(?:/dashboard)?$~D', $_SERVER['REQUEST_URI'] ?? '')) {
            http_response_code(403); exit;
        }
        $instrumented = getenv('PERF_MODE') === 'instrumented';
        if ($instrumented) {
            instrumentResolver();
            $source = file_get_contents(dirname(__DIR__, 2).'/src/Service/PlayerSpellDirectory.php');
            $source = preg_replace('/public function forCharacter\([^)]*\): array\s*\{/',
                '$0 \\PerfCounters::$calls["directory"] = (\\PerfCounters::$calls["directory"] ?? 0) + 1;', $source, -1, $count);
            if ($count !== 1) throw new RuntimeException('Directory signature changed');
            eval(substr($source, 5));
        }
        (new Symfony\Component\Dotenv\Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');
        $kernel = new class('prod', false) extends App\Kernel {
            use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait { configureContainer as private applicationContainer; }
            public function getProjectDir(): string { return dirname(__DIR__, 2); }
            public function getCacheDir(): string { return getenv('PERF_HTTP_CACHE').'/cache'; }
            public function getLogDir(): string { return getenv('PERF_HTTP_CACHE').'/log'; }
            protected function configureContainer(Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator $container): void
            {
                $this->applicationContainer($container);
                $container->services()->set('logger', Psr\Log\NullLogger::class);
                if (getenv('PERF_MODE') === 'instrumented') {
                    $container->services()->set('dashboard.holder', Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder::class)->public();
                    $container->services()->set('dashboard.middleware', Symfony\Bridge\Doctrine\Middleware\Debug\Middleware::class)
                        ->args([Symfony\Component\DependencyInjection\Loader\Configurator\service('dashboard.holder'), null])
                        ->tag('doctrine.middleware');
                }
            }
        };
        $kernel->boot();
        $em = $kernel->getContainer()->get('doctrine')->getManager();
        $db = $em->getConnection();
        if ($db->fetchOne('SHOW default_transaction_read_only') !== 'on') throw new RuntimeException('Read-only required');
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['PHP_SELF'] = '/index.php';
        $_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 2).'/public/index.php';
        $request = Symfony\Component\HttpFoundation\Request::createFromGlobals();
        // Pre-authenticated session, equivalent to a successful login; no password or DB write.
        // This test-only session is memory-backed and cannot authenticate against the real server.
        $userId = (int) $request->headers->get('X-Probe-User', '0');
        if ($userId > 0) {
            $user = $em->find(App\Entity\User::class, $userId);
            if (!$user) throw new RuntimeException('Missing local user');
            $session = new Symfony\Component\HttpFoundation\Session\Session(new Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage());
            $session->start();
            $session->set('_security_main', serialize(new Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken($user, 'main', $user->getRoles())));
            $request->setSession($session);
            $request->cookies->set($session->getName(), $session->getId());
        }
        $holder = $instrumented ? $kernel->getContainer()->get('dashboard.holder') : null;
        $holder?->reset(); PerfCounters::$calls = [];
        memory_reset_peak_usage(); $start = hrtime(true); $cpu = cpu();
        $response = $kernel->handle($request);
        $metrics = ['cpu_ms'=>cpu()-$cpu, 'server_ms'=>(hrtime(true)-$start)/1e6,
            'memory_peak_bytes'=>memory_get_peak_usage(true)];
        if ($holder) {
            $queries = $holder->getData()['default'] ?? [];
            $metrics += ['sql_count'=>count($queries), 'resolver_calls'=>PerfCounters::$calls['resolve'] ?? 0,
                'directory_calls'=>PerfCounters::$calls['directory'] ?? 0];
        }
        $response->headers->set('X-Probe-Metrics', base64_encode(json_encode($metrics, JSON_THROW_ON_ERROR)));
        $response->headers->set('X-Probe-Read-Only', 'on');
        $response->send(); $kernel->terminate($request, $response); $kernel->shutdown();
    } catch (Throwable $e) {
        http_response_code(500); header('X-Probe-Failure: '.get_class($e).':'.$e->getLine());
        echo '{"error":"local_probe_failed"}';
    }
    exit;
}

function dashboardFields(array $data): array
{
    foreach ($data['states'] as &$state) {
        unset($state['spells']);
        $state['character'] = array_intersect_key($state['character'], array_flip(['id','name','hitPoints','resources','progressions']));
    }
    return $data;
}

function dashboardRequest(string $address, int $session, string $suffix, int $user): array
{
    $context = stream_context_create(['http'=>['timeout'=>180, 'ignore_errors'=>true, 'follow_location'=>0,
        'header'=>"Accept: application/json\r\nConnection: close\r\nX-Probe-User: $user\r\n"]]);
    $start = hrtime(true);
    $body = @file_get_contents("http://$address/sessions/$session/characters$suffix", false, $context);
    $elapsed = (hrtime(true)-$start)/1e6;
    $headers = $http_response_header ?? [];
    preg_match('~HTTP/\S+ (\d+)~', $headers[0] ?? '', $match);
    $metrics = [];
    foreach ($headers as $header) {
        if (stripos($header, 'X-Probe-Metrics: ') === 0) $metrics = json_decode(base64_decode(substr($header, 17)), true, 512, JSON_THROW_ON_ERROR);
        if (stripos($header, 'X-Probe-Failure: ') === 0) fwrite(STDERR, $header."\n");
    }
    return [(int)($match[1] ?? 0), $body, $metrics + ['http_ms'=>$elapsed, 'json_bytes'=>strlen($body ?: '')]];
}

try {
    localOnly();
    $o = getopt('', ['output:']);
    $out = $o['output'] ?? 'var/performance/lot4-http.json';
    if (!preg_match('~\Avar/performance/[a-zA-Z0-9_.-]+\.json\z~D', $out)) throw new RuntimeException('Local output path required');
    if (file_exists($out)) throw new RuntimeException('Output exists');
    if (!is_dir(dirname($out))) mkdir(dirname($out), 0700, true);
    $report = ['method'=>'Actual loopback HTTP, prod debug=false, pre-authenticated memory session, read-only DB; kernel boot/login preparation excluded from server metrics, included in HTTP time',
        'sources'=>sourceFingerprint(), 'dataset_before'=>datasetFingerprint(), 'results'=>[]];
    $db = Doctrine\DBAL\DriverManager::getConnection((new Doctrine\DBAL\Tools\DsnParser(['postgresql'=>'pdo_pgsql']))->parse(getenv('DATABASE_URL')));
    $db->beginTransaction(); $db->executeStatement('SET TRANSACTION READ ONLY');
    $scenarios = $db->fetchAllAssociative('SELECT DISTINCT s.game_session_id AS session, c.owner_id AS owner FROM character_session_state s JOIN game_session g ON g.id=s.game_session_id JOIN campaign c ON c.id=g.campaign_id WHERE s.id IN (27,34,35) ORDER BY session');
    if (!$scenarios) throw new RuntimeException('No sessions');
    $users = $db->fetchFirstColumn('SELECT id FROM "user" ORDER BY id');
    $db->rollBack(); $db->close();
    $snapshots = []; $stable = true;
    foreach (['instrumented', 'light'] as $mode) {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false); fclose($socket);
        $env = array_merge(getenv(), ['PERF_DASHBOARD'=>'1', 'PERF_MODE'=>$mode, 'PGOPTIONS'=>'-c default_transaction_read_only=on',
            'APP_ENV'=>'prod', 'APP_DEBUG'=>'0', 'PERF_HTTP_CACHE'=>'/tmp/jdr-dashboard-'.bin2hex(random_bytes(6))]);
        unset($env['PHP_CLI_SERVER_WORKERS']);
        $server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-S', $address, __FILE__],
            [0=>['file','/dev/null','r'], 1=>['file','/dev/null','w'], 2=>['file','/dev/null','w']], $pipes, dirname(__DIR__, 2), $env);
        if (!is_resource($server)) throw new RuntimeException('Server unavailable');
        try {
            $ready = false;
            for ($i=0; $i<50; ++$i) {
                $probe = @stream_socket_client('tcp://'.$address, $errno, $error, .1);
                if ($probe) { fclose($probe); $ready=true; break; } usleep(100000);
            }
            if (!$ready) throw new RuntimeException('Server not ready');
            foreach ($scenarios as $scenario) {
                $session = (int)$scenario['session']; $owner = (int)$scenario['owner'];
                foreach (['full'=>'', 'dashboard'=>'/dashboard'] as $projection=>$suffix) {
                    fwrite(STDERR, "session=$session mode=$mode projection=$projection\n");
                    $samples = [];
                    for ($i=-1; $i<3; ++$i) {
                        [$status, $body, $metrics] = dashboardRequest($address, $session, $suffix, $owner);
                        if ($status !== 200) throw new RuntimeException('Unexpected HTTP status '.$status);
                        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
                        if ($projection === 'dashboard') foreach ($decoded['states'] as $state) {
                            if (isset($state['spells']) || count($state['character']) !== 5) throw new RuntimeException('Projection too broad');
                        }
                        $snapshot = snapshot(dashboardFields($decoded), keyMaterial());
                        $snapshots[$session] ??= $snapshot;
                        $stable = $stable && $snapshots[$session] === $snapshot;
                        $metrics['characters'] = count($decoded['states']);
                        $metrics['non_participating'] = count(array_filter($decoded['states'], fn($s)=>!$s['participating']));
                        if ($i >= 0) $samples[] = $metrics;
                    }
                    $summary = [];
                    foreach (array_keys($samples[0]) as $metric) $summary[$metric] = stats(array_column($samples, $metric));
                    $report['results'][] = compact('session', 'mode', 'projection', 'summary', 'samples');
                    file_put_contents($out, json($report));
                }
                if ($mode === 'light') {
                    $anonymous = dashboardRequest($address, $session, '/dashboard', 0)[0];
                    if (!in_array($anonymous, [401,403], true)) throw new RuntimeException('Anonymous access');
                    $foreign = null;
                    foreach ($users as $user) if ((int)$user !== $owner) {
                        $foreign = dashboardRequest($address, $session, '/dashboard', (int)$user)[0];
                        if ($foreign !== 403) throw new RuntimeException('Owner isolation');
                        break;
                    }
                    $missing = dashboardRequest($address, 2147483647, '/dashboard', $owner)[0];
                    if ($missing !== 404) throw new RuntimeException('Missing session');
                    $report['access'][$session] = compact('anonymous', 'foreign', 'missing');
                }
            }
        } finally { proc_terminate($server); proc_close($server); }
    }
    $report['dataset_after'] = datasetFingerprint();
    $report['dataset_unchanged'] = $report['dataset_before'] === $report['dataset_after'];
    $report['equivalent'] = $stable;
    $report['snapshots'] = $snapshots; // HMAC only; no tokens, names or raw profile.
    $report['complete'] = true;
    file_put_contents($out, json($report));
    echo json(['complete'=>true, 'equivalent'=>$stable, 'dataset_unchanged'=>$report['dataset_unchanged'], 'access'=>$report['access']]);
    exit($stable && $report['dataset_unchanged'] ? 0 : 2);
} catch (Throwable $e) {
    fwrite(STDERR, 'Dashboard probe failed ('.get_class($e).', line '.$e->getLine().'); no response or credentials logged.'."\n"); exit(1);
}
