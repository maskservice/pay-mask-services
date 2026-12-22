<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Channel;

/**
 * Client forwarding geo-routing and payment/subscription intents to api.prototypowanie.pl.
 */
final class ChannelRouterClient
{
    private const EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR',
        'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL',
        'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
    ];

    public static function sign(string $ts, string $raw, string $secret): string
    {
        return hash_hmac('sha256', $ts . '.' . $raw, $secret);
    }

    public static function localGeoFallback(string $country, string $mode, string $currency, string $vatId): array
    {
        $cc = strtoupper(trim($country)) ?: 'PL';
        $normMode = $mode === 'subscription' ? 'subscription' : 'payment';
        $cleanVat = strtoupper((string)preg_replace('/[\s-]+/', '', trim($vatId)));
        if ($cc === 'PL') {
            $region = 'PL';
            $vatBps = 2300;
            $vatRule = 'PL VAT 23%';
            $order = $normMode === 'subscription'
                ? ['stripe', 'przelewy24', 'tpay', 'payu', 'bank_transfer', 'sandbox']
                : ['przelewy24', 'tpay', 'payu', 'stripe', 'bank_transfer', 'sandbox'];
        } elseif (in_array($cc, self::EU_COUNTRIES, true)) {
            $region = 'EU';
            $hasVat = preg_match('/^[A-Z]{2}[A-Z0-9]{6,14}$/', $cleanVat) === 1;
            $vatBps = $hasVat ? 0 : 2300;
            $vatRule = $hasVat ? 'EU Reverse Charge 0% (VAT-UE)' : 'EU bez aktywnego VAT-UE (23%)';
            $order = ['stripe', 'paypal', 'bank_transfer', 'sandbox'];
        } else {
            $region = 'GLOBAL';
            $vatBps = 0;
            $vatRule = 'Eksport usług poza UE (0%)';
            $order = ['stripe', 'paypal', 'bank_transfer', 'sandbox'];
        }
        return [
            'routing_version' => 'prototypowanie.pay-router/local-fallback',
            'routing_source' => 'local-geo-fallback',
            'country' => $cc,
            'region' => $region,
            'mode' => $normMode,
            'billing_entity' => [
                'id' => $region === 'PL' ? 'prototypowanie-pl' : ($region === 'EU' ? 'prototypowanie-pl-eu' : 'prototypowanie-pl-global'),
                'legal_name' => 'prototypowanie.pl',
                'country' => 'PL',
            ],
            'currency' => strtoupper($currency ?: 'PLN'),
            'vat_bps' => $vatBps,
            'vat_rule' => $vatRule,
            'provider_order' => $order,
            'selected_provider' => 'bank_transfer',
        ];
    }

    public static function resolveAndCreateIntent(array $cfg, array $payload): array
    {
        $routed = self::routedIntent($cfg, $payload);
        if ($routed !== null) {
            return $routed;
        }
        return [
            'routing_source' => 'local-geo-fallback',
            'route' => self::localGeoFallback(
                (string)($payload['buyer_country'] ?? 'PL'),
                (string)($payload['mode'] ?? 'payment'),
                (string)($payload['currency'] ?? 'PLN'),
                (string)($payload['buyer_vat_id'] ?? '')
            ),
            'intent' => null,
        ];
    }

    public static function lookupCompany(array $cfg, string $nip, string $country = 'PL'): array
    {
        if (!self::canSign($cfg)) {
            throw new \RuntimeException('Brak skonfigurowanego połączenia z centralnym routerem api.prototypowanie.pl.', 503);
        }
        $url = self::routerUrl($cfg) . '/api.php?op=company/lookup';
        if (!self::isAllowedTarget($url)) {
            throw new \RuntimeException('Wymagany adres HTTPS routera firm.', 503);
        }
        $raw = self::encode(['nip' => trim($nip), 'country' => strtoupper(trim($country)) ?: 'PL'], '{}');
        $response = self::send($url, self::signedPost($cfg, $raw, 7, ['Accept: application/json']));
        if ($response === null) {
            throw new \RuntimeException('Nie można zainicjalizować zapytania cURL.', 503);
        }
        [$code, $decoded] = $response;
        if (self::isAccepted($code, $decoded)) {
            return $decoded;
        }
        $err = (is_array($decoded) && !empty($decoded['error']))
            ? (string)$decoded['error']
            : ('Błąd wyszukiwania danych firmy (HTTP ' . $code . ').');
        throw new \RuntimeException($err, ($code >= 400 && $code < 600) ? $code : 502);
    }

    public static function fetchLivePlans(array $cfg): array
    {
        $live = self::livePlans($cfg);
        if ($live !== null) {
            return $live;
        }
        $fallback = ChannelConfig::plans();
        return ['source' => 'local-fallback', 'plans' => $fallback, 'plans_sha256' => hash('sha256', self::encode($fallback, '[]'))];
    }

    /** Null means that the router did not accept the intent and the caller must use the local route. */
    private static function routedIntent(array $cfg, array $payload): ?array
    {
        $url = self::routerUrl($cfg) . '/api.php?op=intents/create';
        if (!self::canSign($cfg) || !self::isAllowedTarget($url)) {
            return null;
        }
        [$code, $decoded] = self::send($url, self::signedPost($cfg, self::encode($payload, '{}'), 6)) ?? [0, null];
        if (!self::isAccepted($code, $decoded)) {
            return null;
        }
        return [
            'routing_source' => 'api.prototypowanie.pl',
            'route' => (array)$decoded['route'],
            'intent' => (array)$decoded['intent'],
        ];
    }

    /** Null means that central offers are unavailable and the caller must use the local plans. */
    private static function livePlans(array $cfg): ?array
    {
        if (self::routerUrl($cfg) === '' || !extension_loaded('curl')) {
            return null;
        }
        $url = self::routerUrl($cfg) . '/api.php?op=offers/channel&channel=' . rawurlencode((string)$cfg['channel_id']);
        if (!self::isAllowedTarget($url)) {
            return null;
        }
        [$code, $decoded] = self::send($url, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]) ?? [0, null];
        $plans = is_array($decoded['channel']['plans'] ?? null) ? $decoded['channel']['plans'] : [];
        if ($code !== 200 || empty($decoded['ok']) || $plans === []) {
            return null;
        }
        $sha = (string)($decoded['channel']['plans_sha256'] ?? hash('sha256', self::encode($plans, '[]')));
        return ['source' => 'api.prototypowanie.pl', 'plans' => $plans, 'plans_sha256' => $sha];
    }

    private static function routerUrl(array $cfg): string
    {
        return rtrim((string)($cfg['router_api_url'] ?? ''), '/');
    }

    private static function canSign(array $cfg): bool
    {
        return self::routerUrl($cfg) !== '' && (string)($cfg['channel_secret'] ?? '') !== '' && extension_loaded('curl');
    }

    private static function isLoopback(string $url): bool
    {
        return in_array(strtolower((string)parse_url($url, PHP_URL_HOST)), ['127.0.0.1', 'localhost', '::1'], true);
    }

    /** Plain HTTP is allowed only towards the loopback host. */
    private static function isAllowedTarget(string $url): bool
    {
        return self::isLoopback($url) || parse_url($url, PHP_URL_SCHEME) === 'https';
    }

    private static function isAccepted(int $code, mixed $decoded): bool
    {
        return $code >= 200 && $code < 300 && is_array($decoded) && !empty($decoded['ok']);
    }

    private static function encode(array $value, string $empty): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: $empty;
    }

    private static function signedPost(array $cfg, string $raw, int $timeout, array $headers = []): array
    {
        $ts = (string)time();
        return [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $raw,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json; charset=utf-8',
                ...$headers,
                'X-Channel-Id: ' . (string)$cfg['channel_id'],
                'X-Router-Timestamp: ' . $ts,
                'X-Router-Signature: ' . self::sign($ts, $raw, (string)$cfg['channel_secret']),
            ],
        ];
    }

    /** @return array{0: int, 1: mixed}|null HTTP status with the decoded body, or null when cURL cannot start. */
    private static function send(string $url, array $options): ?array
    {
        $isLoop = self::isLoopback($url);
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, $options + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoop,
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$code, is_string($resp) ? json_decode($resp, true) : null];
    }
}
