<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/ChannelConfig.php';
require_once dirname(__DIR__) . '/app/lib/ChannelRouterClient.php';
require_once dirname(__DIR__) . '/app/lib/ChannelStore.php';
require_once dirname(__DIR__) . '/app/lib/ChannelRenderer.php';

use Onitok\Channel\ChannelConfig;
use Onitok\Channel\ChannelRenderer;
use Onitok\Channel\ChannelRouterClient;
use Onitok\Channel\ChannelStore;

function assertCh(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$routerRepo = '/home/tom/github/prototypowanie/api-prototypowanie-pl';
$tmp = sys_get_temp_dir() . '/pay-mask-services-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);

try {
    // 1. Auth gate renderer test (XSS + PersonAuth CTA)
    $cfg = ChannelConfig::load();
    $gateHtml = ChannelRenderer::renderLoginGate($cfg);
    assertCh(str_contains($gateHtml, '/api.php?op=auth/login'), 'login gate links to PersonAuth');
    $portalHtml = ChannelRenderer::renderPortal($cfg, ['email' => 'buyer@example.pl'], ChannelConfig::plans(), [], 'csrf');
    assertCh(
        str_contains($portalHtml, 'autocomplete="address-line1"')
        && str_contains($portalHtml, 'id="toggleBillingBtn"')
        && str_contains($portalHtml, 'id="paySubmitBtn"')
        && str_contains($portalHtml, 'id="lookupVatBtn"')
        && str_contains($portalHtml, 'id="vatStatus"')
        && str_contains($portalHtml, 'id="nameIn"')
        && str_contains($portalHtml, 'id="addrIn"')
        && str_contains($portalHtml, 'IE — Irlandia'),
        'portal UI includes NIP toggle, autofill, VAT autocomplete and full EU countries'
    );

    assertCh(preg_match('#<script>(.*)</script>#s', $portalHtml, $scriptMatch) === 1, 'portal UI emits inline script');
    $portalScript = $scriptMatch[1];
    assertCh(
        str_contains($portalScript, '/\\r?\\n+/g') && !str_contains($portalScript, "\r"),
        'portal inline JS preserves newline regex escapes without raw CR/LF inside regex literal'
    );
    if (trim((string)shell_exec('command -v node 2>/dev/null')) !== '') {
        $proc = proc_open(['node', '--check'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        assertCh(is_resource($proc), 'spawn node --check for portal script');
        fwrite($pipes[0], $portalScript);
        fclose($pipes[0]);
        $nodeOut = stream_get_contents($pipes[1]);
        $nodeErr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $nodeCode = proc_close($proc);
        assertCh($nodeCode === 0, 'portal inline JS passes node --check: ' . trim($nodeErr . $nodeOut));
    }

    // 2. Geo fallback routing rules (PL / DE VAT-UE / US)
    $pl = ChannelRouterClient::localGeoFallback('PL', 'subscription', 'PLN', '5250001009');
    $de = ChannelRouterClient::localGeoFallback('DE', 'subscription', 'EUR', 'DE123456789');
    $us = ChannelRouterClient::localGeoFallback('US', 'payment', 'USD', '');
    assertCh($pl['region'] === 'PL' && $pl['vat_bps'] === 2300 && $pl['provider_order'][0] === 'stripe', 'PL sub routes via stripe/P24 with 23%');
    assertCh($de['region'] === 'EU' && $de['vat_bps'] === 0, 'DE VAT-UE 0% Reverse Charge');
    assertCh($us['region'] === 'GLOBAL' && $us['vat_bps'] === 0, 'US export 0%');

    // 3. Spin up local api.prototypowanie.pl + this channel server and verify 401 gate + live routing
    $secret = 'ch_secret_' . bin2hex(random_bytes(6));
    $routerCfgFile = $tmp . '/router.config.php';
    $routerDbFile = $tmp . '/router.sqlite';
    $chCfgFile = $tmp . '/channel.config.php';
    $chDbFile = $tmp . '/channel.sqlite';
    $routerPort = 18981;
    $chPort = 18982;

    file_put_contents($routerCfgFile, "<?php\nreturn " . var_export([
        'base_url' => "http://127.0.0.1:{$routerPort}",
        'db_path' => $routerDbFile,
        'routing_rules_file' => $routerRepo . '/config/routing.rules.json',
        'channels_registry_file' => $routerRepo . '/config/channels.registry.json',
        'company_db_path' => $tmp . '/router-company.sqlite',
        'channels' => [ChannelConfig::CHANNEL_ID => ['secret' => $secret, 'domain' => ChannelConfig::DOMAIN]],
        'providers' => ['bank_transfer' => ['enabled' => true], 'sandbox' => ['enabled' => true]],
    ], true) . ";\n");

    file_put_contents($chCfgFile, "<?php\nreturn " . var_export([
        'base_url' => "http://127.0.0.1:{$chPort}",
        'router_api_url' => "http://127.0.0.1:{$routerPort}",
        'channel_secret' => $secret,
        'db_path' => $chDbFile,
        'allow_loopback' => true,
    ], true) . ";\n");

    $pidR = (int)trim((string)shell_exec(sprintf(
        'PROTOTYPOWANIE_ROUTER_LIB_DIR=%s PROTOTYPOWANIE_PAY_API_CONFIG=%s PROTOTYPOWANIE_PAY_API_DB=%s php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg($routerRepo . '/app/lib'), escapeshellarg($routerCfgFile), escapeshellarg($routerDbFile), $routerPort, escapeshellarg($routerRepo . '/app/public')
    )));
    $pidC = (int)trim((string)shell_exec(sprintf(
        'PAY_CHANNEL_LIB_DIR=%s PAY_CHANNEL_CONFIG=%s PAY_CHANNEL_DB=%s PAY_CHANNEL_ALLOW_LOOPBACK=1 php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg(dirname(__DIR__) . '/app/lib'), escapeshellarg($chCfgFile), escapeshellarg($chDbFile), $chPort, escapeshellarg(dirname(__DIR__) . '/app/public')
    )));

    try {
        $ready = false;
        for ($i = 0; $i < 30; $i++) {
            usleep(100000);
            $hr = @file_get_contents("http://127.0.0.1:{$routerPort}/api.php?op=healthz");
            $hc = @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=healthz");
            if (is_string($hr) && str_contains($hr, 'api-prototypowanie-pl') && is_string($hc) && str_contains($hc, ChannelConfig::CHANNEL_ID)) {
                $ready = true;
                break;
            }
        }
        assertCh($ready, 'router and channel servers started');

        $ctx401 = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0]]);
        @file_get_contents("http://127.0.0.1:{$chPort}/", false, $ctx401);
        assertCh(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET / returns 401');

        $catRaw = (string)@file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=catalog", false, $ctx401);
        $catData = json_decode($catRaw, true);
        assertCh(str_contains($http_response_header[0] ?? '', '200') && ($catData['ok'] ?? false) === true && count($catData['plans'] ?? []) >= 1, 'public GET /api.php?op=catalog returns 200 with plans');

        @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=plans", false, $ctx401);
        assertCh(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET /api.php?op=plans returns 401');

        @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=company/lookup&nip=5252344078", false, $ctx401);
        assertCh(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated GET /api.php?op=company/lookup returns 401');

        @file_get_contents("http://127.0.0.1:{$chPort}/api.php?op=auth/login", false, $ctx401);
        $loc = '';
        foreach ($http_response_header ?? [] as $hdr) {
            if (stripos($hdr, 'Location:') === 0) {
                $loc = trim(substr($hdr, 9));
            }
        }
        assertCh(str_contains($loc, 'https://personauth.com/oauth/authorize') && str_contains($loc, 'client_id=' . ChannelConfig::CHANNEL_ID), 'auth/login redirects to PersonAuth with channel client_id');

        putenv("PAY_CHANNEL_CONFIG={$chCfgFile}");
        putenv("PAY_CHANNEL_DB={$chDbFile}");
        $loadedCfg = ChannelConfig::load();
        $plans = ChannelConfig::plans();
        $routed = ChannelRouterClient::resolveAndCreateIntent($loadedCfg, [
            'external_order_id' => 'ch_test_001',
            'mode' => $plans[0]['mode'],
            'billing_interval' => $plans[0]['interval'],
            'plan_id' => $plans[0]['id'],
            'plan_name' => $plans[0]['name'],
            'currency' => $plans[0]['currency'],
            'amount_minor' => (int)$plans[0]['net_minor'],
            'vat_minor' => (int)round(((int)$plans[0]['net_minor']) * 0.23),
            'gross_minor' => (int)$plans[0]['net_minor'] + (int)round(((int)$plans[0]['net_minor']) * 0.23),
            'buyer_email' => 'customer@example.pl',
            'buyer_country' => 'PL',
        ]);
        assertCh($routed['routing_source'] === 'api.prototypowanie.pl' && !empty($routed['intent']['id']), 'channel routed intent to api.prototypowanie.pl');

        $badNipErr = 0;
        try {
            ChannelRouterClient::lookupCompany($loadedCfg, '1234567890', 'PL');
        } catch (\RuntimeException $e) {
            $badNipErr = $e->getCode();
        }
        assertCh($badNipErr === 422, 'invalid NIP rejected with 422 from central router');

        $mockDir = $tmp . '/mock-offers';
        mkdir($mockDir, 0700, true);
        file_put_contents($mockDir . '/api.php', <<<'PHP'
<?php
header('Content-Type: application/json');
echo json_encode([
    'ok' => true,
    'channel' => [
        'channel_id' => $_GET['channel'] ?? 'unknown',
        'plans_sha256' => 'override_sha_123',
        'plans' => [[
            'id' => 'dynamic-plan',
            'name' => 'Dynamic Central Plan',
            'mode' => 'payment',
            'interval' => 'one_time',
            'net_minor' => 77700,
            'currency' => 'PLN',
        ]],
    ],
]);
PHP
        );
        $probeSock = @stream_socket_server('tcp://127.0.0.1:0', $probeErr, $probeErrStr);
        assertCh(is_resource($probeSock), 'picked free port for mock offers server');
        $addr = stream_socket_get_name($probeSock, false);
        fclose($probeSock);
        $mockPort = (int)substr((string)$addr, strrpos((string)$addr, ':') + 1);
        $pidM = (int)trim((string)shell_exec(sprintf('php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!', $mockPort, escapeshellarg($mockDir))));
        try {
            $mReady = false;
            for ($i = 0; $i < 25; $i++) {
                usleep(80000);
                if (is_string(@file_get_contents("http://127.0.0.1:{$mockPort}/api.php?op=offers/channel&channel=x"))) {
                    $mReady = true;
                    break;
                }
            }
            assertCh($mReady, 'mock central offers server started');
            $dyn = ChannelRouterClient::fetchLivePlans(['router_api_url' => "http://127.0.0.1:{$mockPort}", 'channel_id' => ChannelConfig::CHANNEL_ID]);
            assertCh($dyn['source'] === 'api.prototypowanie.pl' && (int)$dyn['plans'][0]['net_minor'] === 77700, 'fetchLivePlans applies live central price updates');
        } finally {
            if ($pidM > 0) shell_exec("kill {$pidM} 2>/dev/null || true");
            @unlink($mockDir . '/api.php');
            @rmdir($mockDir);
        }
    } finally {
        if ($pidC > 0) shell_exec("kill {$pidC} 2>/dev/null || true");
        if ($pidR > 0) shell_exec("kill {$pidR} 2>/dev/null || true");
    }

    echo "PASS maskservice/pay-mask-services auth-only gate, PersonAuth client, and api.prototypowanie.pl routing\n";
} finally {
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
}
