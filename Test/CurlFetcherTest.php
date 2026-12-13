<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Geo\CurlFetcher;

final class CurlFetcherTest extends FootfallTestCase
{
    private const URL = 'https://github.com/sapics/ip-location-db/releases/download/latest/user-country.mmdb';
    private const ASSET = 'https://release-assets.githubusercontent.com/x?sig=1';

    public function testTransportUsesHttpsAndRejectsOtherUrlsAndRedirects(): void
    {
        $calls = [];
        $status = 200;
        $headers = ['content-length' => '42', 'etag' => '"a"'];
        $fetcher = new CurlFetcher(static function (array $options) use (&$calls, &$status, &$headers): array {
            $calls[] = $options;
            return ['status' => $status, 'headers' => $headers, 'body_written' => 0, 'timeout' => false];
        });
        $this->assertSame(['status' => 200, 'length' => 42, 'etag' => '"a"', 'modified' => ''], $fetcher->head(self::URL, 5));
        $this->assertCount(1, $calls);
        $options = $calls[0];
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_REDIR_PROTOCOLS]);
        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertSame(5, $options[CURLOPT_TIMEOUT]);

        $calls = [];
        $this->assertSame(0, $fetcher->head('https://evil.test/x', 5)['status']);
        $this->assertSame([], $calls);
        $status = 302;
        $headers = ['location' => 'https://evil.test/x'];
        $this->assertSame(0, $fetcher->head(self::URL, 5)['status']);
        $this->assertCount(1, $calls);

        $calls = [];
        $headers = ['location' => self::ASSET];
        $this->assertSame(0, $fetcher->head(self::URL, 5)['status']);
        // The allowlist stops the chain at its second hop, before reaching the hop cap.
        $this->assertSame([self::URL, self::ASSET], array_column($calls, CURLOPT_URL));
    }

    public function testTimeoutDoesNotReturnAnIncompleteChecksumOrHead(): void
    {
        $fetcher = new CurlFetcher(static function (array $options): array {
            $options[CURLOPT_HEADERFUNCTION](null, "HTTP/2 200\r\n");
            $options[CURLOPT_HEADERFUNCTION](null, "Content-Length: 100\r\n");
            if (!$options[CURLOPT_NOBODY]) {
                $options[CURLOPT_WRITEFUNCTION](null, str_repeat('a', 64));
            }
            return ['status' => 0, 'headers' => [], 'body_written' => 0, 'timeout' => true];
        });
        $this->assertSame(0, $fetcher->head(self::URL, 5)['status']);
        $this->assertSame(['status' => 0, 'body' => ''], $fetcher->get(self::URL, 5, 1024));

        $file = $this->geoFixtureDir().'/part';
        $this->assertSame(
            ['status' => 200, 'bytes' => 64, 'start' => 0, 'total' => 100, 'timeout' => true, 'aborted' => false],
            $fetcher->download(self::URL, $file, 0, '', 8, 100)
        );
        $this->assertSame(str_repeat('a', 64), file_get_contents($file));
    }

    public function testDownloadRefusesSymlinkedDestinations(): void
    {
        $dir = $this->geoFixtureDir();
        $target = $dir.'/target';
        $file = $dir.'/part';
        file_put_contents($target, 'abc');
        $this->assertTrue(symlink($target, $file));

        foreach ([0, 3] as $offset) {
            $fetcher = new CurlFetcher(static function (array $options) use ($offset): array {
                $status = $offset === 0 ? 200 : 206;
                $headers = $offset === 0 ? ['content-length' => '3'] : ['content-range' => 'bytes 3-5/6'];
                $header = $options[CURLOPT_HEADERFUNCTION];
                $header(null, "HTTP/1.1 $status Response\r\n");
                foreach ($headers as $name => $value) {
                    $header(null, "$name: $value\r\n");
                }
                $written = $options[CURLOPT_WRITEFUNCTION](null, 'def');
                return ['status' => $written === 3 ? $status : 0, 'headers' => $headers, 'body_written' => $written, 'timeout' => false];
            });
            $this->assertSame(0, $fetcher->download(self::URL, $file, $offset, '"a"', 8, 6)['status']);
            $this->assertSame('abc', file_get_contents($target));
            $this->assertTrue(is_link($file));
        }
    }

    public function testResumeRestartAndSizeLimit(): void
    {
        $file = $this->geoFixtureDir().'/part';
        file_put_contents($file, 'abc');
        $calls = [];
        $status = 206;
        $headers = ['content-range' => 'bytes 3-5/6'];
        $body = 'def';
        $fetcher = new CurlFetcher(static function (array $options) use (&$calls, &$status, &$headers, &$body): array {
            $calls[] = $options;
            $header = $options[CURLOPT_HEADERFUNCTION];
            $header(null, "HTTP/1.1 $status Response\r\n");
            foreach ($headers as $name => $value) {
                $header(null, "$name: $value\r\n");
            }
            $header(null, "\r\n");
            $written = $options[CURLOPT_WRITEFUNCTION](null, $body);
            return ['status' => $written === strlen($body) ? $status : 0, 'headers' => $headers, 'body_written' => $written, 'timeout' => false];
        });
        $this->assertSame(
            ['status' => 206, 'bytes' => 3, 'start' => 3, 'total' => 6, 'timeout' => false, 'aborted' => false],
            $fetcher->download(self::URL, $file, 3, '"a"', 8, 6)
        );
        $this->assertSame(['Range: bytes=3-', 'If-Range: "a"'], $calls[0][CURLOPT_HTTPHEADER]);
        $this->assertSame('abcdef', file_get_contents($file));

        $status = 200;
        $headers = ['content-length' => '2'];
        $body = 'xy';
        $this->assertSame(200, $fetcher->download(self::URL, $file, 6, '"a"', 8, 6)['status']);
        $this->assertSame('xy', file_get_contents($file));

        $headers = ['content-length' => '7'];
        $body = '1234567';
        $aborted = $fetcher->download(self::URL, $file, 2, '"a"', 8, 6);
        $this->assertSame(0, $aborted['status']);
        $this->assertTrue($aborted['aborted']);
        $this->assertSame('xy', file_get_contents($file));

        $headers = ['content-length' => '2'];
        $body = 'xyz';
        $invalid = $fetcher->download(self::URL, $file, 2, '"a"', 8, 6);
        $this->assertSame(0, $invalid['status']);
        $this->assertFalse($invalid['aborted']);
        $this->assertSame('xy', file_get_contents($file));
    }
}
