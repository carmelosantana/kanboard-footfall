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
                if (is_int($value)) {
                    $records[] = $value;
                    continue;
                }
                $record = is_string($value) ? ['country' => ['iso_code' => $value]] : $value;
                $encoded = self::encode($record, $data, $offsets, $shareRecords);
                $records[] = $nodeCount + 16 + strlen($data);
                $data .= $encoded;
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
        $encoded = self::header(7, count($entries));
        foreach ($entries as $key => $value) {
            $encoded .= self::string($key).$value;
        }
        return $encoded;
    }

    public static function string(string $value): string
    {
        return self::header(2, strlen($value)).$value;
    }

    public static function pointer(int $offset): string
    {
        return "\x38".pack('N', $offset);
    }

    public static function epoch(int $value): string
    {
        return "\x08\x02".pack('J', $value);
    }

    private static function encode(mixed $value, string &$data, array &$offsets, bool $share): string
    {
        if (is_array($value)) {
            $encoded = self::header(7, count($value));
            foreach ($value as $key => $entry) {
                $encoded .= self::encode((string) $key, $data, $offsets, $share);
                $encoded .= self::encode($entry, $data, $offsets, $share);
            }
        } elseif (is_int($value)) {
            return "\xC4".pack('N', $value);
        } elseif (is_bool($value)) {
            return chr((int) $value)."\x07";
        } else {
            $encoded = self::string($value);
        }

        if (!$share) {
            return $encoded;
        }
        if (!isset($offsets[$encoded])) {
            $offsets[$encoded] = strlen($data);
            $data .= $encoded;
        }
        return self::pointer($offsets[$encoded]);
    }

    private static function header(int $type, int $size): string
    {
        $type <<= 5;
        return match (true) {
            $size < 29 => chr($type | $size),
            $size < 285 => chr($type | 29).chr($size - 29),
            $size < 65821 => chr($type | 30).pack('n', $size - 285),
            default => chr($type | 31).substr(pack('N', $size - 65821), 1),
        };
    }

    private static function bit(string $address, int $position): int
    {
        return (ord($address[intdiv($position, 8)]) >> (7 - $position % 8)) & 1;
    }
}
