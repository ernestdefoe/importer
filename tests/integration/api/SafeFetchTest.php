<?php

namespace ErnestDefoe\Importer\Tests\integration\api;

use ErnestDefoe\Importer\Importers\SafeFetch;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Does SafeFetch connect where it checked, and nowhere else?
 *
 * A small PHP server on 127.0.0.1 plays the old board. A public name is
 * "checked" to that address by a stand-in for the lookup, so a download that
 * reaches the server proves the checked address was the one used: without the
 * pin it would look the name up again and land somewhere else.
 */
class SafeFetchTest extends TestCase
{
    private const NAME = 'example.com';

    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    private static string $log = '';

    public static function setUpBeforeClass(): void
    {
        $dir = sys_get_temp_dir().'/importer-safefetch-'.getmypid();
        @mkdir($dir);
        self::$log = $dir.'/hits.log';
        file_put_contents(self::$log, '');

        file_put_contents($dir.'/router.php', <<<'PHP'
            <?php
            file_put_contents(getenv('HITS'), $_SERVER['REQUEST_URI']."\n", FILE_APPEND);
            $port = $_SERVER['SERVER_PORT'];
            switch (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) {
                case '/a.png':
                    header('Content-Type: image/png');
                    echo 'PNGBYTES';
                    break;
                case '/to-private':
                    header('Location: http://10.0.0.1:'.$port.'/a.png', true, 302);
                    break;
                case '/to-name':
                    header('Location: http://example.com:'.$port.'/a.png', true, 302);
                    break;
                case '/big-length':
                    header('Content-Length: 5000');
                    echo str_repeat('x', 5000);
                    break;
                case '/big-chunked':
                    // No Content-Length: the size is only known by counting.
                    for ($i = 0; $i < 200; $i++) {
                        echo str_repeat('x', 1000);
                        flush();
                    }
                    break;
                default:
                    http_response_code(404);
            }
            PHP);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
        fclose($socket);

        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.self::$port, $dir.'/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['HITS' => self::$log] + getenv(),
        );

        for ($i = 0; $i < 50 && ! @fsockopen('127.0.0.1', self::$port); $i++) {
            usleep(100_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    protected function setUp(): void
    {
        file_put_contents(self::$log, '');

        // The stand-in lookup: the public name is checked to our server; every
        // other address goes through the real check.
        SafeFetch::$vetUsing = fn (string $url, string $trusted) => parse_url($url, PHP_URL_HOST) === self::NAME
            ? ['pin' => self::NAME.':'.self::$port.':127.0.0.1']
            : SafeFetch::vet($url, $trusted);
    }

    protected function tearDown(): void
    {
        SafeFetch::$vetUsing = null;
        SafeFetch::$curlUsing = null;
    }

    private function url(string $path, string $host = self::NAME): string
    {
        return 'http://'.$host.':'.self::$port.$path;
    }

    /** @return list<string> */
    private function hits(): array
    {
        return array_values(array_filter(explode("\n", (string) file_get_contents(self::$log))));
    }

    #[Test]
    public function the_checked_address_is_the_one_connected_to(): void
    {
        $this->assertSame('PNGBYTES', SafeFetch::get($this->url('/a.png'), 1000, 5));
        $this->assertSame(['/a.png'], $this->hits());
    }

    #[Test]
    public function a_redirect_from_the_old_board_to_another_name_is_checked_and_pinned(): void
    {
        $this->assertSame('PNGBYTES', SafeFetch::get($this->url('/to-name', '127.0.0.1'), 1000, 5, '127.0.0.1'));
        $this->assertSame(['/to-name', '/a.png'], $this->hits());
    }

    #[Test]
    public function a_redirect_to_a_private_address_is_not_followed(): void
    {
        $this->assertNull(SafeFetch::get($this->url('/to-private'), 1000, 5));
        $this->assertSame(['/to-private'], $this->hits());
    }

    #[Test]
    public function a_file_larger_than_the_limit_is_refused_with_or_without_its_length(): void
    {
        $this->assertNull(SafeFetch::get($this->url('/big-length'), 1000, 5));
        $this->assertNull(SafeFetch::get($this->url('/big-chunked'), 1000, 5));
        $this->assertSame(5000, strlen((string) SafeFetch::get($this->url('/big-length'), 5000, 5)));
    }

    #[Test]
    public function without_curl_only_the_old_boards_own_host_is_fetched(): void
    {
        SafeFetch::$curlUsing = false;

        $this->assertNull(SafeFetch::get($this->url('/a.png'), 1000, 5));
        $this->assertSame([], $this->hits(), 'nothing may be fetched without the pin');

        $this->assertSame('PNGBYTES', SafeFetch::get($this->url('/a.png', '127.0.0.1'), 1000, 5, '127.0.0.1'));
        $this->assertNull(SafeFetch::get($this->url('/big-chunked', '127.0.0.1'), 1000, 5, '127.0.0.1'));
        $this->assertNull(SafeFetch::get($this->url('/to-name', '127.0.0.1'), 1000, 5, '127.0.0.1'), 'a redirect away from the old board needs the pin');
    }

    #[Test]
    public function more_addresses_that_lead_inwards_are_refused(): void
    {
        foreach (['224.0.0.1', '239.255.255.250', '168.63.129.16', '100.100.100.200', '255.255.255.255'] as $ip) {
            $this->assertFalse(SafeFetch::isPublic($ip), $ip);
        }
        foreach (['2001:0:4136:e378::1', '2002:7f00:1::1', '3fff::1', 'ff02::1', '64:ff9b::7f00:1', '::ffff:7f00:1'] as $ip) {
            $this->assertFalse(SafeFetch::isPublic($ip), $ip);
        }
        foreach (['8.8.8.8', '1.1.1.1', '2606:4700:4700::1111', '2a00:1450:4001::200e'] as $ip) {
            $this->assertTrue(SafeFetch::isPublic($ip), $ip);
        }

        // A trailing dot: older cURL may not match the name to the pin.
        $this->assertNull(SafeFetch::vet('http://example.com./a.png'));
        $this->assertNull(SafeFetch::vet('http://8.8.8.8./a.png'));
    }
}
