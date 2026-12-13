<?php

namespace Kanboard\Plugin\Footfall\Model\Geo;

interface Fetcher
{
    public function head(string $url, int $seconds): array;

    public function download(string $url, string $toFile, int $offset, string $ifRange, int $seconds, int $maxBytes): array;

    public function get(string $url, int $seconds, int $maxBytes): array;
}
