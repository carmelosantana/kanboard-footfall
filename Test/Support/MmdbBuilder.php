<?php

namespace Kanboard\Plugin\Footfall\Test\Support;

final class MmdbBuilder
{
    public const MARKER = "\xAB\xCD\xEFMaxMind.com";

    public static function write(
        string $file,
        array $cidrToCountry,
        int $ipVersion = 6,
        int $recordSize = 24,
        int $buildEpoch = 1764547200,
        string $type = 'Test-Country',
        bool $shareRecords = false
    ): void {
        $nodes = [[]];
        foreach ($cidrToCountry as $cidr => $country) {
            [$address, $prefix] = explode('/', $cidr);
            $address = inet_pton($address);
            if ($ipVersion === 6 && strlen($address) === 4) {
                $address = str_repeat("\0", 12).$address;
                $prefix += 96;
            }

            $node = 0;
            for ($position = 0; $position < $prefix - 1; ++$position) {
                $bit = self::bit($address, $position);
                if (!isset($nodes[$node][$bit])) {
                    $nodes[$node][$bit] = count($nodes);
                    $nodes[] = [];
                }
                $node = $nodes[$node][$bit];
            }
            $nodes[$node][self::bit($address, $prefix - 1)] = $country;
        }

        $tree = '';
        $data = '';
        $offsets = [];
        $nodeCount = count($nodes);
        foreach ($nodes as $node) {
            $records = [];
            foreach ([0, 1] as $bit) {
                $value = $node[$bit] ?? $nodeCount;
                if (is_string($value)) {
                    $records[] = $nodeCount + 16 + strlen($data);
                    if ($shareRecords && isset($offsets[$value])) {
                        $data .= self::pointer($offsets[$value]);
                    } else {
                        $offsets[$value] = strlen($data);
                        $data .= self::country($value);
                    }
                } else {
                    $records[] = $value;
                }
            }
            $tree .= self::node($records[0], $records[1], $recordSize);
        }

        $metadata = self::metadata($nodeCount, $recordSize, $ipVersion, self::epoch($buildEpoch), $type);
        file_put_contents($file, $tree.str_repeat("\0", 16).$data.self::MARKER.$metadata);
    }

    public static function node(int $left, int $right, int $recordSize): string
    {
        $leftBytes = pack('N', $left);
        $rightBytes = pack('N', $right);
        return match ($recordSize) {
            24 => substr($leftBytes, 1).substr($rightBytes, 1),
            28 => substr($leftBytes, 1).chr(($left >> 24) << 4 | ($right >> 24)).substr($rightBytes, 1),
            32 => $leftBytes.$rightBytes,
        };
    }

    public static function metadata(
        int $nodeCount,
        int $recordSize,
        int $ipVersion,
        string $epoch,
        string $type = 'Test-Country'
    ): string {
        return self::map([
            'node_count' => "\xC4".pack('N', $nodeCount),
            'record_size' => "\xA1".chr($recordSize),
            'ip_version' => "\xA1".chr($ipVersion),
            'build_epoch' => $epoch,
            'database_type' => self::string($type),
        ]);
    }

    public static function country(string $code): string
    {
        return self::map(['country' => self::map(['iso_code' => self::string($code)])]);
    }

    public static function map(array $entries): string
    {
        $encoded = chr(0xE0 | count($entries));
        foreach ($entries as $key => $value) {
            $encoded .= self::string($key).$value;
        }
        return $encoded;
    }

    public static function string(string $value): string
    {
        return chr(0x40 | strlen($value)).$value;
    }

    public static function pointer(int $offset): string
    {
        return "\x38".pack('N', $offset);
    }

    public static function epoch(int $value): string
    {
        return "\x08\x02".pack('J', $value);
    }

    private static function bit(string $address, int $position): int
    {
        return (ord($address[intdiv($position, 8)]) >> (7 - $position % 8)) & 1;
    }
}
