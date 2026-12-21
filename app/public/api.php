<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('PAY_CHANNEL_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/pay-mask-services-app/lib')
    ? dirname(__DIR__) . '/pay-mask-services-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/ChannelConfig.php';
require_once $libDir . '/ChannelAuth.php';
require_once $libDir . '/ChannelRouterClient.php';
require_once $libDir . '/ChannelStore.php';

use Onitok\Channel\ChannelAuth;
use Onitok\Channel\ChannelConfig;
use Onitok\Channel\ChannelRouterClient;
use Onitok\Channel\ChannelStore;

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$sendJson = static function (int $status, array $payload): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

try {
    $op = (string)($_GET['op'] ?? '');
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $cfg = ChannelConfig::load();

    if ($op === 'healthz' && $method === 'GET') {
        $sendJson(200, [
            'ok' => true,
            'service' => $cfg['channel_id'],
            'domain' => $cfg['domain'],
            'auth_required' => true,
            'router_api_url' => $cfg['router_api_url'],
        ]);
    }
    if ($op === 'catalog' && $method === 'GET') {
        $live = ChannelRouterClient::fetchLivePlans($cfg);
        $sendJson(200, [
            'ok' => true,
            'channel_id' => $cfg['channel_id'],
            'domain' => $cfg['domain'],
            'source' => $live['source'],
            'plans_sha256' => $live['plans_sha256'],
            'plans' => $live['plans'],
        ]);
    }
    if ($op === 'auth/login' && $method === 'GET') {
        ChannelAuth::beginLogin($cfg, (string)($_GET['plan'] ?? ''));
    }
    if ($op === 'auth/callback' && $method === 'GET') {
        ChannelAuth::handleCallback($cfg, $_GET);
        header('Location: /', true, 302);
        exit;
    }
    if ($op === 'session' && $method === 'GET') {
        $actor = ChannelAuth::actor($cfg);
        $sendJson(200, ['ok' => true, 'authenticated' => $actor !== null, 'email' => $actor['email'] ?? null, 'csrf' => ChannelAuth::csrfToken()]);
    }
    if ($op === 'auth/logout' && $method === 'POST') {
        ChannelAuth::requireCsrf();
        ChannelAuth::logout();
        $sendJson(200, ['ok' => true]);
    }

    $actor = ChannelAuth::requireUser($cfg);

    if ($op === 'plans' && $method === 'GET') {
        $live = ChannelRouterClient::fetchLivePlans($cfg);
        $sendJson(200, ['ok' => true, 'source' => $live['source'], 'plans' => $live['plans']]);
    }
    if ($op === 'company/lookup') {
        $body = [];
        if ($method === 'POST') {
            $raw = (string)file_get_contents('php://input', false, null, 0, 8192);
            $decoded = json_decode($raw, true);
            $body = is_array($decoded) ? $decoded : [];
        } elseif ($method !== 'GET') {
            $sendJson(405, ['ok' => false, 'error' => 'Wymagana metoda GET lub POST.']);
        }
        $nip = trim((string)($body['nip'] ?? $body['vat'] ?? $_GET['nip'] ?? $_GET['vat'] ?? ''));
        $cc = trim((string)($body['country'] ?? $_GET['country'] ?? 'PL'));
        $sendJson(200, ChannelRouterClient::lookupCompany($cfg, $nip, $cc));
    }
    if ($op === 'route') {
        $raw = $method === 'POST' ? (string)file_get_contents('php://input', false, null, 0, 16384) : '';
        $body = $method === 'POST' ? (json_decode($raw, true) ?: []) : $_GET;
        $route = ChannelRouterClient::localGeoFallback(
            (string)($body['country'] ?? 'PL'),
            (string)($body['mode'] ?? 'subscription'),
            (string)($body['currency'] ?? 'PLN'),
            (string)($body['vat_id'] ?? '')
        );
        $sendJson(200, ['ok' => true, 'route' => $route]);
    }

    $store = new ChannelStore((string)$cfg['db_path']);

    if ($op === 'orders' && $method === 'GET') {
        $sendJson(200, ['ok' => true, 'items' => $store->listByCustomer((string)$actor['email'])]);
    }
    if ($op === 'orders/create' && $method === 'POST') {
        ChannelAuth::requireCsrf();
        $raw = (string)file_get_contents('php://input', false, null, 0, 32768);
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            $sendJson(400, ['ok' => false, 'error' => 'Wymagane poprawne ciało JSON.']);
        }
        $planId = trim((string)($body['plan_id'] ?? ''));
        $live = ChannelRouterClient::fetchLivePlans($cfg);
        $selected = null;
        foreach ($live['plans'] as $p) {
            if ($p['id'] === $planId) {
                $selected = $p;
                break;
            }
        }
        if ($selected === null) {
            $sendJson(422, ['ok' => false, 'error' => 'Nieznany plan.']);
        }
        $extId = 'ch_' . bin2hex(random_bytes(10));
        $cc = strtoupper(trim((string)($body['buyer_country'] ?? 'PL'))) ?: 'PL';
        $vatId = trim((string)($body['buyer_vat_id'] ?? ''));
        $buyerStreet = trim((string)($body['buyer_street'] ?? ''));
        $buyerLine2 = trim((string)($body['buyer_address_line2'] ?? ''));
        $buyerPostal = trim((string)($body['buyer_postal_code'] ?? ''));
        $buyerCity = trim((string)($body['buyer_city'] ?? ''));
        $line1 = trim($buyerStreet . ($buyerLine2 !== '' ? ' ' . $buyerLine2 : ''));
        $line2 = trim($buyerPostal . ($buyerCity !== '' ? ' ' . $buyerCity : ''));
        $composedAddress = implode(', ', array_values(array_filter([$line1, $line2], static fn(string $v): bool => $v !== '')));
        $buyerAddress = $composedAddress !== '' ? $composedAddress : trim((string)($body['buyer_address'] ?? ''));
        $previewRoute = ChannelRouterClient::localGeoFallback($cc, (string)$selected['mode'], (string)$selected['currency'], $vatId);
        $net = (int)$selected['net_minor'];
        $vat = (int)round($net * (((int)$previewRoute['vat_bps']) / 10000));
        $routed = ChannelRouterClient::resolveAndCreateIntent($cfg, [
            'external_order_id' => $extId,
            'mode' => $selected['mode'],
            'billing_interval' => $selected['interval'],
            'plan_id' => $selected['id'],
            'plan_name' => $selected['name'],
            'currency' => $selected['currency'],
            'amount_minor' => $net,
            'vat_minor' => $vat,
            'gross_minor' => $net + $vat,
            'buyer_email' => $actor['email'],
            'buyer_country' => $cc,
            'buyer_vat_id' => $vatId,
            'buyer_name' => trim((string)($body['buyer_name'] ?? '')),
            'buyer_street' => $buyerStreet,
            'buyer_address_line2' => $buyerLine2,
            'buyer_postal_code' => $buyerPostal,
            'buyer_city' => $buyerCity,
            'buyer_address' => $buyerAddress,
            'return_url' => rtrim((string)$cfg['base_url'], '/') . '/?paid=1&order=' . rawurlencode($extId),
            'cancel_url' => rtrim((string)$cfg['base_url'], '/') . '/?cancelled=1&order=' . rawurlencode($extId),
        ]);
        $order = $store->createOrder($actor, $selected, $body + ['external_order_id' => $extId, 'buyer_address' => $buyerAddress], $routed);
        $checkoutUrl = trim((string)($routed['intent']['checkout_url'] ?? $routed['checkout_url'] ?? ''));
        $sendJson(200, [
            'ok' => true,
            'checkout_url' => ($checkoutUrl !== '' ? $checkoutUrl : null),
            'order' => $order,
            'routing' => $routed,
        ]);
    }

    $sendJson(404, ['ok' => false, 'error' => 'Nieznana operacja API kanału.']);
} catch (\Throwable $e) {
    $code = $e->getCode();
    $status = (is_int($code) && $code >= 400 && $code < 600) ? $code : 500;
    $sendJson($status, ['ok' => false, 'error' => $e->getMessage()]);
}
