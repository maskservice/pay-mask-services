<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Channel;

/**
 * Configuration loader for payment channel pay.mask.services.
 */
final class ChannelConfig
{
    public const CHANNEL_ID = 'pay-mask-services';
    public const DOMAIN = 'pay.mask.services';
    public const PARENT_DOMAIN = 'mask.services';
    public const BRAND = 'MaskService';
    public const DEFAULT_CONFIG_FILE = '/var/www/vhosts/mask.services/pay-mask-services-private/channel.config.php';
    public const DEFAULT_DB_FILE = '/var/www/vhosts/mask.services/pay-mask-services-private/channel.sqlite';

    public static function load(): array
    {
        $envCfg = getenv('PAY_CHANNEL_CONFIG');
        $file = (is_string($envCfg) && $envCfg !== '') ? $envCfg : self::DEFAULT_CONFIG_FILE;
        $loaded = is_file($file) ? (require $file) : [];
        if (!is_array($loaded)) {
            $loaded = [];
        }
        $envDb = getenv('PAY_CHANNEL_DB');
        $dbPath = (is_string($envDb) && $envDb !== '') ? $envDb : (string)($loaded['db_path'] ?? self::DEFAULT_DB_FILE);
        $envRouter = getenv('PAY_ROUTER_API_URL');
        $routerUrl = (is_string($envRouter) && $envRouter !== '')
            ? $envRouter
            : (string)($loaded['router_api_url'] ?? 'https://api.prototypowanie.pl');

        return [
            'channel_id' => self::CHANNEL_ID,
            'domain' => self::DOMAIN,
            'parent_domain' => self::PARENT_DOMAIN,
            'brand' => self::BRAND,
            'base_url' => rtrim((string)($loaded['base_url'] ?? ('https://' . self::DOMAIN)), '/'),
            'router_api_url' => rtrim($routerUrl, '/'),
            'channel_secret' => (string)($loaded['channel_secret'] ?? (string)(getenv('PAY_CHANNEL_SECRET') ?: '')),
            'db_path' => $dbPath,
            'personauth_issuer' => rtrim((string)($loaded['personauth_issuer'] ?? 'https://personauth.com'), '/'),
            'personauth_client_id' => (string)($loaded['personauth_client_id'] ?? 'pay-mask-services'),
            'personauth_redirect_uri' => (string)($loaded['personauth_redirect_uri'] ?? ('https://' . self::DOMAIN . '/auth-callback.php')),
            'allow_loopback' => (bool)($loaded['allow_loopback'] ?? (getenv('PAY_CHANNEL_ALLOW_LOOPBACK') === '1')),
        ];
    }

    public static function plans(): array
    {
        $json = <<<'JSON'
[
  {
    "id": "mask-fleet",
    "name": "MaskService Fleet",
    "mode": "subscription",
    "interval": "month",
    "net_minor": 29900,
    "currency": "PLN"
  },
  {
    "id": "mask-enterprise",
    "name": "MaskService Enterprise",
    "mode": "subscription",
    "interval": "year",
    "net_minor": 299000,
    "currency": "PLN"
  }
]
JSON;
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }
}
