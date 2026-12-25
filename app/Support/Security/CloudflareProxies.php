<?php

namespace App\Support\Security;

/**
 * Cloudflare's own addresses, as https://www.cloudflare.com/ips-v4 and
 * https://www.cloudflare.com/ips-v6 published them on 2026-12-25.
 *
 * Banij is reached through Cloudflare, so the machine that connects is
 * Cloudflare's, and the visitor is the address it forwards. Only these
 * addresses are believed when they say so: anybody reaching the server
 * directly is taken at their own address, whatever header they send.
 */
final class CloudflareProxies
{
    /** @var list<string> */
    public const RANGES = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];
}
