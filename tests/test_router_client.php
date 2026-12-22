<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

// Request and response contract of ChannelRouterClient against a loopback mock. No real endpoint is called.
require_once dirname(__DIR__) . '/app/lib/ChannelConfig.php';
require_once dirname(__DIR__) . '/app/lib/ChannelRouterClient.php';

use Onitok\Channel\ChannelConfig;
use Onitok\Channel\ChannelRouterClient;

function check(bool $ok, string $what): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL {$what}\n");
        exit(1);
    }
}

function lookupError(array $cfg, string $nip = '5252344078'): array
{
    try {
        ChannelRouterClient::lookupCompany($cfg, $nip, ' pl ');
    } catch (\RuntimeException $e) {
        return [$e->getCode(), $e->getMessage()];
    }
    return [0, ''];
}

const SECRET = 'test-secret';
$tmp = sys_get_temp_dir() . '/pay-router-client-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700);
file_put_contents($tmp . '/api.php', <<<'PHP'
<?php
$dir = __DIR__;
$raw = (string)file_get_contents('php://input');
file_put_contents($dir . '/request.json', json_encode([
    'method' => $_SERVER['REQUEST_METHOD'], 'query' => $_SERVER['QUERY_STRING'], 'body' => $raw,
    'content_type' => $_SERVER['CONTENT_TYPE'] ?? '', 'accept' => $_SERVER['HTTP_ACCEPT'] ?? '',
    'channel' => $_SERVER['HTTP_X_CHANNEL_ID'] ?? '', 'ts' => $_SERVER['HTTP_X_ROUTER_TIMESTAMP'] ?? '',
    'signature' => $_SERVER['HTTP_X_ROUTER_SIGNATURE'] ?? '',
]));
$reply = json_decode((string)file_get_contents($dir . '/reply.json'), true);
http_response_code($reply['code']);
echo $reply['body'];
PHP
);
$reply = static fn(int $code, string $body) => file_put_contents($tmp . '/reply.json', json_encode(['code' => $code, 'body' => $body]));
$request = static fn(): array => json_decode((string)file_get_contents($tmp . '/request.json'), true);
$signed = static fn(array $r): bool => hash_equals(hash_hmac('sha256', $r['ts'] . '.' . $r['body'], SECRET), $r['signature']);
$reply(200, '{}');

$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)strrchr((string)stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
$server = proc_open(['php', '-S', "127.0.0.1:{$port}", '-t', $tmp], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
try {
    for ($i = 0, $ready = false; $i < 60 && !$ready; $i++) {
        usleep(50000);
        $ready = is_string(@file_get_contents("http://127.0.0.1:{$port}/api.php"));
    }
    check($ready, 'mock router started');
    $cfg = ['router_api_url' => "http://127.0.0.1:{$port}/", 'channel_secret' => SECRET, 'channel_id' => 'kanał test'];
    $payload = ['mode' => 'subscription', 'currency' => 'eur', 'gross_minor' => 12345, 'buyer_country' => 'de', 'buyer_vat_id' => 'DE 123-456-789', 'name' => 'Żółw / Sp.'];

    // resolveAndCreateIntent
    $reply(201, '{"ok":true,"route":{"region":"EU"},"intent":{"id":"in_1"}}');
    $routed = ChannelRouterClient::resolveAndCreateIntent($cfg, $payload);
    check($routed === ['routing_source' => 'api.prototypowanie.pl', 'route' => ['region' => 'EU'], 'intent' => ['id' => 'in_1']], 'intent accepted');
    $sent = $request();
    check($sent['method'] === 'POST' && $sent['query'] === 'op=intents/create' && $signed($sent), 'intent request is a signed POST');
    check($sent['body'] === json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'intent payload is sent unchanged');
    check($sent['content_type'] === 'application/json; charset=utf-8' && $sent['accept'] === '*/*' && $sent['channel'] === 'kanał test', 'intent headers');
    $fallback = ['routing_source' => 'local-geo-fallback', 'route' => ChannelRouterClient::localGeoFallback('de', 'subscription', 'eur', 'DE 123-456-789'), 'intent' => null];
    foreach ([[422, '{"ok":false,"error":"x"}'], [500, '{"ok":true}'], [200, '{"ok":false}'], [200, 'not json'], [200, '"text"'], [200, '']] as [$code, $body]) {
        $reply($code, $body);
        check(ChannelRouterClient::resolveAndCreateIntent($cfg, $payload) === $fallback, "intent fallback for {$code} {$body}");
    }
    @unlink($tmp . '/request.json');
    foreach ([['router_api_url' => ''], ['channel_secret' => ''], ['router_api_url' => 'http://router.invalid']] as $change) {
        check(ChannelRouterClient::resolveAndCreateIntent($change + $cfg, $payload) === $fallback, 'intent fallback without a usable router');
    }
    check(!file_exists($tmp . '/request.json'), 'no request without a usable router');

    // lookupCompany
    $reply(200, '{"ok":true,"company":{"name":"Firma"}}');
    check(ChannelRouterClient::lookupCompany($cfg, ' 5252344078 ', ' pl ') === ['ok' => true, 'company' => ['name' => 'Firma']], 'company found');
    $sent = $request();
    check($sent['query'] === 'op=company/lookup' && $sent['body'] === '{"nip":"5252344078","country":"PL"}' && $signed($sent), 'lookup request is normalized and signed');
    check($sent['accept'] === 'application/json', 'lookup accepts JSON');
    foreach ([
        [422, '{"ok":false,"error":"Zły NIP"}', [422, 'Zły NIP']],
        [200, '{"ok":false,"error":"Odmowa"}', [502, 'Odmowa']],
        [200, 'not json', [502, 'Błąd wyszukiwania danych firmy (HTTP 200).']],
        [503, '', [503, 'Błąd wyszukiwania danych firmy (HTTP 503).']],
    ] as [$code, $body, $expected]) {
        $reply($code, $body);
        check(lookupError($cfg) === $expected, "lookup error for {$code} {$body}");
    }
    $missing = [503, 'Brak skonfigurowanego połączenia z centralnym routerem api.prototypowanie.pl.'];
    check(lookupError(['router_api_url' => ''] + $cfg) === $missing && lookupError(['channel_secret' => ''] + $cfg) === $missing, 'lookup requires configuration');
    check(lookupError(['router_api_url' => 'http://router.invalid'] + $cfg) === [503, 'Wymagany adres HTTPS routera firm.'], 'lookup requires HTTPS');

    // fetchLivePlans
    $plans = [['id' => 'p', 'net_minor' => 100]];
    $reply(200, json_encode(['ok' => true, 'channel' => ['plans' => $plans, 'plans_sha256' => 'sha']]));
    check(ChannelRouterClient::fetchLivePlans($cfg) === ['source' => 'api.prototypowanie.pl', 'plans' => $plans, 'plans_sha256' => 'sha'], 'live plans');
    $sent = $request();
    check($sent['method'] === 'GET' && $sent['query'] === 'op=offers/channel&channel=kana%C5%82%20test' && $sent['signature'] === '' && $sent['accept'] === 'application/json', 'plans request is an unsigned GET');
    $reply(200, json_encode(['ok' => true, 'channel' => ['plans' => $plans]]));
    check(ChannelRouterClient::fetchLivePlans($cfg)['plans_sha256'] === hash('sha256', '[{"id":"p","net_minor":100}]'), 'missing digest is computed');
    $local = ['source' => 'local-fallback', 'plans' => ChannelConfig::plans(), 'plans_sha256' => hash('sha256', json_encode(ChannelConfig::plans(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))];
    foreach ([[201, '{"ok":true,"channel":{"plans":[{"id":"p"}]}}'], [200, '{"ok":true,"channel":{"plans":[]}}'], [200, '{"ok":false,"channel":{"plans":[{"id":"p"}]}}'], [200, '{"ok":true,"channel":"x"}'], [200, '"text"'], [500, '']] as [$code, $body]) {
        $reply($code, $body);
        check(ChannelRouterClient::fetchLivePlans($cfg) === $local, "local plans for {$code} {$body}");
    }
    check(ChannelRouterClient::fetchLivePlans(['router_api_url' => ''] + $cfg) === $local, 'local plans without a router');
    check(ChannelRouterClient::fetchLivePlans(['router_api_url' => 'http://router.invalid'] + $cfg) === $local, 'local plans without HTTPS');
    echo "PASS ChannelRouterClient request and response contract\n";
} finally {
    proc_terminate($server);
    proc_close($server);
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
}
