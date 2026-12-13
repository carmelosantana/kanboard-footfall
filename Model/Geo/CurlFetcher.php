<?php

namespace Kanboard\Plugin\Footfall\Model\Geo;

use Closure;
use Kanboard\Plugin\Footfall\Model\Limits;

final class CurlFetcher implements Fetcher
{
    private const FAILURE = ['status' => 0, 'headers' => [], 'body_written' => 0, 'timeout' => false];

    private readonly Closure $transport;

    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport === null ? self::curl(...) : Closure::fromCallable($transport);
    }

    public static function available(): bool
    {
        return function_exists('curl_init');
    }

    public function head(string $url, int $seconds): array
    {
        $result = $this->request($url, $seconds, true, [], static fn (): int => 0);
        $headers = $result['headers'];
        return [
            'status' => $result['status'],
            'length' => self::length($headers),
            'etag' => $headers['etag'] ?? '',
            'modified' => $headers['last-modified'] ?? '',
        ];
    }

    public function get(string $url, int $seconds, int $maxBytes): array
    {
        $body = '';
        $write = static function (int $status, array $headers, string $chunk) use (&$body, $maxBytes): int {
            $size = strlen($chunk);
            if ($status === 200) {
                if ($size > $maxBytes - strlen($body)) {
                    return 0;
                }
                $body .= $chunk;
            }
            return $size;
        };
        $result = $this->request($url, $seconds, false, [], $write);
        return ['status' => $result['status'], 'body' => $result['status'] === 200 ? $body : ''];
    }

    public function download(string $url, string $toFile, int $offset, string $ifRange, int $seconds, int $maxBytes): array
    {
        $requestHeaders = [];
        if ($offset > 0) {
            $requestHeaders[] = 'Range: bytes='.$offset.'-';
            if ($ifRange !== '' && !preg_match('/[\x00-\x1f\x7f]/', $ifRange)) {
                $requestHeaders[] = 'If-Range: '.$ifRange;
            }
        }

        $file = null;
        $written = 0;
        $aborted = false;
        $write = static function (int $status, array $headers, string $chunk) use (&$file, &$written, &$aborted, $toFile, $offset, $maxBytes): int {
            $size = strlen($chunk);
            if ($status !== 200 && $status !== 206) {
                return $size;
            }

            [$start, $end] = self::range($status, $headers);
            // Drain invalid ranges without ever appending them to the part.
            if ($status === 206 && $start !== $offset) {
                return $size;
            }
            $base = $status === 206 ? $offset : 0;
            if ($size > $maxBytes - $base - $written) {
                $aborted = true;
                return 0;
            }
            if ($size > $end - $base - $written) {
                return 0;
            }

            if ($file === null) {
                $file = $base > 0 ? Paths::openPartForResume($toFile, $base) : Paths::openNewFile($toFile);
            }
            if ($file === false) {
                return 0;
            }
            $count = @fwrite($file, $chunk);
            $written += $count === false ? 0 : $count;
            return $count === false ? 0 : $count;
        };

        try {
            $result = $this->request($url, $seconds, false, $requestHeaders, $write, acceptPartial: true);
            if ($result['status'] === 200 && !$result['timeout'] && $file === null) {
                $file = Paths::openNewFile($toFile);
                if ($file === false) {
                    $result['status'] = 0;
                }
            }
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }

        $status = $result['status'];
        [$start, , $total] = self::range($status ?: ($result['response_status'] ?? 0), $result['headers']);
        return [
            'status' => $status,
            'bytes' => $written,
            'start' => $start,
            'total' => $total,
            'timeout' => $result['timeout'],
            'aborted' => $aborted,
        ];
    }

    private function request(
        string $url,
        int $seconds,
        bool $head,
        array $requestHeaders,
        callable $write,
        bool $acceptPartial = false
    ): array {
        if (!defined('CURLOPT_URL') || !Sources::allowed($url) || $seconds <= 0) {
            return self::FAILURE;
        }

        $started = hrtime(true);
        for ($hop = 0; $hop <= Limits::GEO_REDIRECTS; ++$hop) {
            $remaining = $seconds * 1000 - intdiv(hrtime(true) - $started, 1000000);
            if ($remaining <= 0) {
                return self::FAILURE;
            }

            $status = 0;
            $headers = [];
            $readHeader = static function ($handle, string $line) use (&$status, &$headers): int {
                if (preg_match('~\AHTTP/\S+ ([0-9]{3})\b~', $line, $matches)) {
                    $status = (int) $matches[1];
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower($name)] = trim($value);
                }
                return strlen($line);
            };
            $writeBody = static function ($handle, string $chunk) use (&$status, &$headers, $write): int {
                return $write($status, $headers, $chunk);
            };

            $result = ($this->transport)([
                CURLOPT_URL => $url,
                CURLOPT_NOBODY => $head,
                CURLOPT_HTTPHEADER => $requestHeaders,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => $seconds,
                CURLOPT_TIMEOUT_MS => $remaining,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_HEADERFUNCTION => $readHeader,
                CURLOPT_WRITEFUNCTION => $writeBody,
            ]);

            if ($acceptPartial && $result['status'] === 0 && $result['timeout'] && ($status === 200 || $status === 206)) {
                $result['status'] = $status;
            }
            $result['response_status'] = $status;
            $result['headers'] += $headers;
            if (!in_array($result['status'], [301, 302, 303, 307, 308], true)) {
                return $result;
            }

            $next = $result['headers']['location'] ?? '';
            if (!Sources::redirectAllowed($url, $next)) {
                return self::FAILURE;
            }
            $url = $next;
        }

        return self::FAILURE;
    }

    private static function curl(array $options): array
    {
        if (!self::available() || ($handle = curl_init()) === false) {
            return self::FAILURE;
        }

        try {
            if (!curl_setopt_array($handle, $options)) {
                return self::FAILURE;
            }
            $success = curl_exec($handle) !== false;
            return [
                'status' => $success ? (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE) : 0,
                'headers' => [],
                'body_written' => 0,
                'timeout' => !$success && curl_errno($handle) === CURLE_OPERATION_TIMEDOUT,
            ];
        } finally {
            unset($handle);
        }
    }

    private static function length(array $headers): int
    {
        $length = $headers['content-length'] ?? '';
        return ctype_digit($length) ? (int) $length : 0;
    }

    /** Returns the start, exclusive end, and complete length. */
    private static function range(int $status, array $headers): array
    {
        if ($status === 200) {
            $length = self::length($headers);
            return [0, $length ?: PHP_INT_MAX, $length];
        }
        if ($status === 206 && preg_match('~\Abytes ([0-9]+)-([0-9]+)/(\*|[0-9]+)\z~i', $headers['content-range'] ?? '', $matches)) {
            $start = (int) $matches[1];
            $last = (int) $matches[2];
            $total = $matches[3] === '*' ? 0 : (int) $matches[3];
            if ($start <= $last && $last < PHP_INT_MAX && ($matches[3] === '*' || $last < $total)) {
                return [$start, $last + 1, $total];
            }
        }

        return [-1, 0, 0];
    }
}
