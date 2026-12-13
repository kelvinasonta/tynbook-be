<?php

namespace Modules\Shared\Support;

use InvalidArgumentException;

class SecurityHelpers
{
    public static function resolveTrustedFrontendUrl(?string $requestedUrl = null): string
    {
        $configured = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
        $raw = trim((string) $requestedUrl);

        if ($raw === '') {
            return $configured;
        }

        $parsedRequested = parse_url($raw);
        $parsedConfigured = parse_url($configured);

        if (! is_array($parsedRequested) || empty($parsedRequested['scheme']) || empty($parsedRequested['host'])) {
            return $configured;
        }

        $scheme = strtolower((string) $parsedRequested['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            return $configured;
        }

        $reqHost = strtolower((string) $parsedRequested['host']);
        $cfgHost = strtolower((string) ($parsedConfigured['host'] ?? 'localhost'));

        $allowedHosts = array_filter(
            app()->environment(['local', 'testing'])
                ? [$cfgHost, 'localhost', '127.0.0.1']
                : [$cfgHost]
        );
        if (! in_array($reqHost, $allowedHosts, true)) {
            return $configured;
        }

        $port = isset($parsedRequested['port']) ? ':'.$parsedRequested['port'] : '';

        return "{$scheme}://{$reqHost}{$port}";
    }

    public static function assertSafeOutboundUrl(string $url): string
    {
        $trimmed = trim($url);
        $parsed = parse_url($trimmed);
        if (! is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
            throw new InvalidArgumentException('E-invoice endpoint URL is invalid.');
        }

        $scheme = strtolower((string) $parsed['scheme']);
        if ($scheme !== 'https') {
            throw new InvalidArgumentException('E-invoice endpoint URL must use HTTPS.');
        }

        $host = strtolower(trim((string) $parsed['host'], '[]'));
        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new InvalidArgumentException('Private or internal e-invoice endpoint hosts are not permitted.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $public = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            if ($public === false) {
                throw new InvalidArgumentException('Private or loopback IP endpoints are not permitted.');
            }
        } else {
            $ips = @gethostbynamel($host);
            if (is_array($ips)) {
                foreach ($ips as $ip) {
                    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                        throw new InvalidArgumentException('Endpoint resolves to a private or reserved network address.');
                    }
                }
            }

            if (function_exists('dns_get_record')) {
                $aaaaRecords = @dns_get_record($host, DNS_AAAA);
                if (is_array($aaaaRecords)) {
                    foreach ($aaaaRecords as $record) {
                        $ipv6 = (string) ($record['ipv6'] ?? '');
                        if ($ipv6 !== '' && filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                            throw new InvalidArgumentException('Endpoint resolves to a private or reserved IPv6 network address.');
                        }
                    }
                }
            }
        }

        return $trimmed;
    }

    /**
     * @param  list<string|null>  $secrets
     */
    public static function redactSecrets(string $message, array $secrets): string
    {
        $sanitized = $message;
        foreach ($secrets as $secret) {
            $val = trim((string) $secret);
            if ($val !== '' && strlen($val) >= 4) {
                $sanitized = str_replace($val, '[REDACTED]', $sanitized);
            }
        }

        return $sanitized;
    }

    public static function sanitizeCsvCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$str;
        }

        return $str;
    }

    public static function escapeLike(string $term, string $escapeChar = '\\'): string
    {
        if ($escapeChar === '!') {
            return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
        }

        return addcslashes($term, '%_\\');
    }
}
