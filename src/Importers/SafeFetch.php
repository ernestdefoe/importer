<?php

namespace ErnestDefoe\Importer\Importers;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;

/**
 * Download an image named by the OLD board's data (an avatar, a tag cover).
 *
 * 🚨 Those addresses were typed by the old board's members, not by the
 * operator, so they are not trusted: a member who set their avatar to
 * http://169.254.169.254/… or http://127.0.0.1:6379/ would otherwise have
 * this server request it during the import. Only http(s) to public
 * addresses is fetched; every redirect hop is checked again and the vetted
 * address is pinned so DNS cannot change its answer in between. The one
 * exception is the old board's own host (the operator's --assets-base),
 * which may legitimately sit on a private network during a migration.
 *
 * The pin is a cURL option, so the download goes through Guzzle's cURL
 * handler by name: left to choose, Guzzle takes PHP's own streams for a
 * streamed request, and those ignore every cURL option and look the name up
 * again. Without the cURL extension there is no pin, so only the old board's
 * own host is fetched then.
 *
 * Returns the body, or null for anything refused or failed: a picture that
 * can't be fetched is a member with no picture, never a failed import.
 */
final class SafeFetch
{
    private const MAX_REDIRECTS = 3;

    private static bool $refused = false;

    /** @internal for tests */
    public static ?\Closure $vetUsing = null;

    /** @internal for tests */
    public static ?bool $curlUsing = null;

    /** Whether the last get() was turned away by the site (a firewall such as Cloudflare), not missing. */
    public static function refused(): bool
    {
        return self::$refused;
    }

    public static function forget(): void
    {
        self::$refused = false;
    }

    public static function get(string $url, int $maxBytes, int $timeout, string $trustedHost = ''): ?string
    {
        self::$refused = false;

        try {
            return self::fetch($url, $maxBytes, $timeout, $trustedHost);
        } catch (\Exception) {
            return null; // refused, unresolvable, timed out or cut off: an old board's dead link
        }
    }

    private static function fetch(string $url, int $maxBytes, int $timeout, string $trustedHost): ?string
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = self::$vetUsing ? (self::$vetUsing)($url, $trustedHost) : self::vet($url, $trustedHost);
            if ($target === null) {
                return null;
            }

            $pinned = $target['pin'] !== null;
            if (! self::curl() && ($pinned || ! self::sameHost($url, $trustedHost))) {
                return null; // nothing to tie the connection to the checked address
            }

            $size = 0;
            $sink = Utils::streamFor('');
            $options = [
                'allow_redirects' => false,
                'http_errors' => false,
                'timeout' => $timeout,
                'connect_timeout' => 5,
                // A proxy would look the name up again, past the check.
                'proxy' => '',
                'headers' => ['User-Agent' => 'curl/8.5.0'],
                // A Content-Length over the limit is refused before the body.
                'on_headers' => function ($response) use ($maxBytes): void {
                    $length = $response->getHeaderLine('Content-Length');
                    if ($length !== '' && (int) $length > $maxBytes) {
                        throw new \RuntimeException('too large');
                    }
                },
                // Counted as it arrives: taking less than it was given makes cURL hang up.
                'sink' => FnStream::decorate($sink, [
                    'write' => function (string $part) use ($sink, &$size, $maxBytes): int {
                        $size += strlen($part);

                        return $size > $maxBytes ? 0 : $sink->write($part);
                    },
                ]),
            ];

            if (self::curl()) {
                $options['curl'] = [CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS]
                    + ($pinned ? [CURLOPT_RESOLVE => [$target['pin']]] : []);
            }

            $handler = self::curl() ? new CurlHandler() : new StreamHandler();
            $response = (new Client(['handler' => $handler]))->request('GET', $url, $options);
            $status = $response->getStatusCode();

            if ($status >= 300 && $status < 400 && $response->hasHeader('Location')) {
                $url = (string) UriResolver::resolve(new Uri($url), new Uri($response->getHeaderLine('Location')));
                continue;
            }

            if ($status !== 200) {
                self::$refused = in_array($status, [401, 403, 429, 503], true);

                return null;
            }

            // The stream handler's sink isn't cut off mid-body; the count still decides.
            return $size > $maxBytes ? null : (string) $sink;
        }

        return null;
    }

    /**
     * Whether a URL may be fetched, and the curl "host:port:ip" pin to use.
     *
     * @return array{pin: string|null}|null
     */
    public static function vet(string $url, string $trustedHost = ''): ?array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        if ($trustedHost !== '' && $host === strtolower($trustedHost)) {
            return ['pin' => null];
        }

        // "example.com." is the same site, but older cURL versions match it to
        // the pin differently and look the name up again. No real avatar is
        // written that way.
        if (str_ends_with($host, '.')) {
            return null;
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isPublic($host) ? ['pin' => null] : null;
        }

        // A host spelled only as numbers must be a plain dotted quad: 0177.0.0.1
        // is 127.0.0.1 to curl (octal) but a public address to some resolvers.
        if (preg_match('/^(0x[0-9a-f]*|[0-9]+)(\.(0x[0-9a-f]*|[0-9]+))*\.?$/i', $host)) {
            return null;
        }

        $ips = @gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (! empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        if ($ips === []) {
            return null;
        }

        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                return null;
            }
        }

        $pin = str_contains($ips[0], ':') ? '['.$ips[0].']' : $ips[0];

        return ['pin' => $host.':'.$port.':'.$pin];
    }

    private static function curl(): bool
    {
        return self::$curlUsing ?? (extension_loaded('curl') && defined('CURLOPT_RESOLVE'));
    }

    private static function sameHost(string $url, string $trustedHost): bool
    {
        return $trustedHost !== '' && strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]')) === strtolower($trustedHost);
    }

    public static function isPublic(string $ip): bool
    {
        // Neither private, loopback, link-local (cloud metadata), shared nor reserved.
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        $bytes = (string) inet_pton($ip);

        if (strlen($bytes) === 4) {
            // Carrier-grade NAT (100.64.0.0/10) is private in practice; multicast
            // and above lead nowhere public; Azure's internal service has a
            // public-looking address.
            $long = (int) ip2long($ip);

            return ! ($long >= ip2long('100.64.0.0') && $long <= ip2long('100.127.255.255'))
                && ord($bytes[0]) < 224
                && $ip !== '168.63.129.16';
        }

        // Of IPv6, the public space only (2000::/3), without the parts that
        // carry an IPv4 address inside (Teredo, 6to4) and might lead inwards,
        // and the one for examples (3fff::/20). Mapped, NAT64, unique-local and
        // link-local addresses all fall outside 2000::/3.
        return (ord($bytes[0]) & 0xE0) === 0x20
            && ! str_starts_with($bytes, "\x20\x01\x00\x00")
            && ! str_starts_with($bytes, "\x20\x02")
            && ! (str_starts_with($bytes, "\x3F\xFF") && ord($bytes[2]) < 0x10);
    }
}
