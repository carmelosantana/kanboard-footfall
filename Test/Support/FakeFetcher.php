<?php

namespace Kanboard\Plugin\Footfall\Test\Support;

use Kanboard\Plugin\Footfall\Model\Geo\Fetcher;

final class FakeFetcher implements Fetcher
{
    public array $files = [];
    public array $statuses = [];
    public array $calls = [];
    public ?int $cut = null;
    public ?int $cutStatus = null;
    public bool $timeout = false;
    public bool $aborted = false;
    public ?int $wrongStart = null;
    public ?\Closure $afterDownload = null;

    public function available(): bool
    {
        return true;
    }

    public function head(string $url, int $seconds): array
    {
        $this->calls[] = ['method' => 'head', 'url' => $url, 'offset' => 0];
        $file = $this->files[$url] ?? [];
        return [
            'status' => $this->status('head', $url),
            'length' => strlen($file['body'] ?? ''),
            'etag' => $file['etag'] ?? '',
            'modified' => $file['modified'] ?? '',
        ];
    }

    public function download(string $url, string $toFile, int $offset, string $ifRange, int $seconds, int $maxBytes): array
    {
        $this->calls[] = ['method' => 'download', 'url' => $url, 'offset' => $offset];
        $file = $this->files[$url] ?? [];
        $status = $this->status('download', $url);
        $start = -1;
        $bytes = 0;
        $total = 0;
        if ($status === 200 || $status === 206) {
            $validator = $file['etag'] ?: $file['modified'];
            $status = $offset > 0 && ($ifRange === '' || $ifRange === $validator) ? 206 : 200;
            $start = $status === 206 ? ($this->wrongStart ?? $offset) : 0;
            $total = strlen($file['body']);
            $body = substr($file['body'], $start, $this->cut ?? $total);
            $bytes = strlen($body);
            if ($bytes > 0 || ($status === 200 && !$this->timeout)) {
                file_put_contents($toFile, $body, $status === 206 ? FILE_APPEND : 0);
            }
            if ($this->cut !== null && $this->cutStatus !== null) {
                $status = $this->cutStatus;
            } elseif ($this->cut === 0) {
                $status = 0;
            }
        }
        if ($this->afterDownload !== null) {
            ($this->afterDownload)($seconds);
        }
        return [
            'status' => $status, 'bytes' => $bytes, 'start' => $start, 'total' => $total,
            'timeout' => $this->timeout, 'aborted' => $this->aborted,
        ];
    }

    public function get(string $url, int $seconds, int $maxBytes): array
    {
        $this->calls[] = ['method' => 'get', 'url' => $url, 'offset' => 0];
        return ['status' => $this->status('get', $url), 'body' => $this->files[$url]['body'] ?? ''];
    }

    private function status(string $method, string $url): int
    {
        return $this->statuses[$method][$url] ?? (isset($this->files[$url]) ? 200 : 404);
    }
}
