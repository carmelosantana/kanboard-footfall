<?php

namespace Kanboard\Plugin\Footfall\Model\Geo;

interface Fetcher
{
    public function head(string $url, int $seconds): array;

    /** @return array{status: int, bytes: int, start: int, total: int, timeout: bool, aborted: bool} */
    public function download(string $url, string $toFile, int $offset, string $ifRange, int $seconds, int $maxBytes): array;

    public function get(string $url, int $seconds, int $maxBytes): array;
}
