<?php

namespace Kanboard\Plugin\Footfall\Model\Geo;

use Kanboard\Plugin\Footfall\Model\Limits;
use RuntimeException;
use Throwable;

final class MmdbReader
{
    private const MARKER = "\xAB\xCD\xEFMaxMind.com";
    private const SEPARATOR = "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0";
    private const RECORD_SCAN_MAX = 512;
    private const METADATA_MAX = 128 * 1024;

    /** @var resource|null */
    private $stream = null;
    private array $metadata;
    private int $nodeBytes;
    private int $treeEnd;
    private int $dataStart;
    private int $dataEnd;

    public function __construct(string $file)
    {
        if (!is_file($file) || ($stream = @fopen($file, 'rb')) === false) {
            throw new RuntimeException('Cannot open MaxMind DB file');
        }
        $this->stream = $stream;

        try {
            $size = @fstat($stream)['size'] ?? 0;
            $tailStart = max(0, $size - self::METADATA_MAX);
            $tail = $this->read($tailStart, $size - $tailStart, $size);
            $marker = strrpos($tail, self::MARKER);
            if ($marker === false) {
                throw new RuntimeException('MaxMind DB metadata marker is missing');
            }

            $this->dataEnd = $tailStart + $marker;
            $metadataStart = $this->dataEnd + strlen(self::MARKER);
            $offset = $metadataStart;
            $remaining = self::METADATA_MAX;
            $metadata = $this->decode($offset, $metadataStart, $size, $remaining);
            $this->loadMetadata($metadata);
        } catch (Throwable $exception) {
            $this->close();
            throw $exception;
        }
    }

    public function metadata(): array
    {
        return $this->metadata;
    }

    public function country(string $ip): string
    {
        $address = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);
        if ($address === false) {
            return '';
        }

        $ipv4 = strlen($address) === 4;
        if ($this->metadata['ip_version'] === 4 && !$ipv4) {
            return '';
        }
        if ($this->metadata['ip_version'] === 6 && $ipv4) {
            $address = str_repeat("\0", 12).$address;
        }

        $nodeCount = $this->metadata['node_count'];
        $record = 0;
        $bits = strlen($address) * 8;
        for ($position = 0; $position < $bits && $record < $nodeCount; ++$position) {
            $bit = (ord($address[intdiv($position, 8)]) >> (7 - $position % 8)) & 1;
            $record = $this->branch($record, $bit);
        }
        if ($record <= $nodeCount) {
            return '';
        }

        $offset = $this->dataStart + $record - $nodeCount - strlen(self::SEPARATOR);
        $this->checkPointer($offset, $this->dataStart, $this->dataEnd);
        // Finding selected fields can also require traversing unrelated inline values.
        $remaining = self::RECORD_SCAN_MAX;
        $decodeBudget = Limits::READER_VALUES_MAX;
        $data = $this->decode($offset, $this->dataStart, $this->dataEnd, $remaining, select: [
            'country' => ['iso_code' => true],
            'registered_country' => ['iso_code' => true],
            'country_code' => true,
        ], decodeBudget: $decodeBudget);

        foreach ([$data['country']['iso_code'] ?? null, $data['registered_country']['iso_code'] ?? null, $data['country_code'] ?? null] as $code) {
            if (is_string($code)) {
                $code = strtoupper($code);
                if (preg_match('/\A[A-Z]{2}\z/', $code)) {
                    return $code;
                }
            }
        }
        return '';
    }

    public function close(): void
    {
        if ($this->stream !== null) {
            fclose($this->stream);
            $this->stream = null;
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    private function loadMetadata(mixed $metadata): void
    {
        if (!is_array($metadata)) {
            throw new RuntimeException('Invalid MaxMind DB metadata');
        }
        foreach (['node_count', 'record_size', 'ip_version', 'build_epoch'] as $key) {
            if (!is_int($metadata[$key] ?? null)) {
                throw new RuntimeException('Invalid MaxMind DB metadata integer');
            }
        }
        $recordSize = $metadata['record_size'];
        if (!is_string($metadata['database_type'] ?? null)
            || !in_array($recordSize, [24, 28, 32], true)
            || !in_array($metadata['ip_version'], [4, 6], true)
            || $metadata['node_count'] < 1) {
            throw new RuntimeException('Invalid MaxMind DB metadata');
        }

        $this->nodeBytes = intdiv($recordSize, 4);
        $separatorSize = strlen(self::SEPARATOR);
        if ($metadata['node_count'] > intdiv($this->dataEnd - $separatorSize, $this->nodeBytes)) {
            throw new RuntimeException('MaxMind DB search tree exceeds the file bounds');
        }
        $this->treeEnd = $metadata['node_count'] * $this->nodeBytes;
        $this->dataStart = $this->treeEnd + $separatorSize;
        if ($this->read($this->treeEnd, $separatorSize, $this->dataEnd) !== self::SEPARATOR) {
            throw new RuntimeException('MaxMind DB data separator is invalid');
        }
        $this->metadata = array_intersect_key($metadata, array_flip([
            'database_type', 'build_epoch', 'ip_version', 'record_size', 'node_count',
        ]));
    }

    private function branch(int $record, int $bit): int
    {
        $node = $this->read($record * $this->nodeBytes, $this->nodeBytes, $this->treeEnd);
        if ($this->nodeBytes === 7) {
            $middle = ord($node[3]);
            $highBits = $bit === 0 ? $middle >> 4 : $middle & 0x0F;
            return $this->unsigned(chr($highBits).substr($node, $bit * 4, 3));
        }
        $recordBytes = intdiv($this->nodeBytes, 2);
        return $this->unsigned(substr($node, $bit * $recordBytes, $recordBytes));
    }

    /**
     * Select a map's fields recursively, read a string (true), skip a value (false),
     * or decode the full value for metadata (null).
     */
    private function decode(
        int &$offset,
        int $start,
        int $end,
        int &$remaining,
        int $depth = 0,
        int $pointerDepth = 0,
        array|bool|null $select = null,
        ?int &$decodeBudget = null
    ): mixed {
        if (--$remaining < 0 || ($select !== false && $decodeBudget !== null && --$decodeBudget < 0)) {
            throw new RuntimeException('MaxMind DB value limit exceeded');
        }

        $control = ord($this->take($offset, 1, $end));
        $type = $control >> 5;
        $size = $control & 31;
        if ($type === 1) {
            if ($pointerDepth >= 8) {
                throw new RuntimeException('MaxMind DB pointer chain is too deep');
            }
            $width = ($size >> 3) + 1;
            $bytes = $this->take($offset, $width, $end);
            $relative = match ($width) {
                1 => $this->unsigned(chr($size & 7).$bytes),
                2 => 2048 + $this->unsigned(chr($size & 7).$bytes),
                3 => 526336 + $this->unsigned(chr($size & 7).$bytes),
                4 => $this->unsigned($bytes),
            };
            $target = $start + $relative;
            $this->checkPointer($target, $start, $end);
            if ($select === false) {
                return null;
            }
            return $this->decode($target, $start, $end, $remaining, $depth, $pointerDepth + 1, $select, $decodeBudget);
        }
        if ($type === 0) {
            $type = 7 + ord($this->take($offset, 1, $end));
            if ($type < 8) {
                throw new RuntimeException('Invalid MaxMind DB extended type');
            }
        }
        $size = match ($size) {
            29 => 29 + $this->unsigned($this->take($offset, 1, $end)),
            30 => 285 + $this->unsigned($this->take($offset, 2, $end)),
            31 => 65821 + $this->unsigned($this->take($offset, 3, $end)),
            default => $size,
        };

        if ((is_array($select) && $type !== 7) || ($select === true && $type !== 2)) {
            $select = false;
        }
        if ($type === 7 || $type === 11) {
            if ($depth >= 16) {
                throw new RuntimeException('MaxMind DB container nesting is too deep');
            }
            $map = $type === 7;
            $items = $map ? $size * 2 : $size;
            if ($items > $remaining || $items > $end - $offset) {
                throw new RuntimeException('MaxMind DB container exceeds its value or section bounds');
            }
            if ($select === false) {
                for ($index = 0; $index < $items; ++$index) {
                    $this->decode($offset, $start, $end, $remaining, $depth + 1, select: false);
                }
                return null;
            }
            return $this->decodeContainer($offset, $start, $end, $remaining, $depth + 1, $size, $map, $select, $decodeBudget);
        }

        return $this->scalar($type, $size, $offset, $end, $select === false);
    }

    private function decodeContainer(
        int &$offset,
        int $start,
        int $end,
        int &$remaining,
        int $depth,
        int $size,
        bool $map,
        ?array $fields,
        ?int &$decodeBudget
    ): array {
        $values = [];
        for ($index = 0; $index < $size; ++$index) {
            if (!$map) {
                $values[] = $this->decode($offset, $start, $end, $remaining, $depth, decodeBudget: $decodeBudget);
                continue;
            }
            if ($fields === []) {
                $this->decode($offset, $start, $end, $remaining, $depth, select: false);
                $this->decode($offset, $start, $end, $remaining, $depth, select: false);
                continue;
            }

            $key = $this->decode($offset, $start, $end, $remaining, $depth, select: $fields === null ? null : true, decodeBudget: $decodeBudget);
            if (!is_string($key) || ($fields === null && array_key_exists($key, $values))) {
                throw new RuntimeException('Invalid or duplicate MaxMind DB map key');
            }
            $select = $fields === null ? null : ($fields[$key] ?? false);
            $value = $this->decode($offset, $start, $end, $remaining, $depth, select: $select, decodeBudget: $decodeBudget);
            if ($fields === null || $value !== null) {
                $values[$key] = $value;
                unset($fields[$key]);
            }
        }
        return $values;
    }

    private function scalar(int $type, int $size, int &$offset, int $end, bool $skip): mixed
    {
        switch ($type) {
            case 2: // UTF-8 string
                if ($skip) {
                    break;
                }
                $string = $this->take($offset, $size, $end);
                if (!mb_check_encoding($string, 'UTF-8')) {
                    throw new RuntimeException('Invalid MaxMind DB UTF-8 string');
                }
                return $string;
            case 5: // uint16
            case 6: // uint32
            case 9: // uint64
                $width = [5 => 2, 6 => 4, 9 => 8][$type];
                if ($size > $width) {
                    throw new RuntimeException('Invalid MaxMind DB integer width');
                }
                if ($skip) {
                    break;
                }
                return $this->unsigned($this->take($offset, $size, $end));
            case 14: // boolean size carries the value
                if ($size > 1) {
                    throw new RuntimeException('Invalid MaxMind DB boolean');
                }
                return $skip ? null : $size === 1;
            case 3: // double
            case 4: // bytes
            case 8: // int32
            case 10: // uint128
            case 15: // float
                break;
            default:
                throw new RuntimeException('Unsupported MaxMind DB value type');
        }
        $this->checkRead($offset, $size, $end);
        $offset += $size;
        return null;
    }

    private function unsigned(string $bytes): int
    {
        $value = 0;
        $length = strlen($bytes);
        for ($index = 0; $index < $length; ++$index) {
            $byte = ord($bytes[$index]);
            if ($value > (PHP_INT_MAX >> 8)) {
                throw new RuntimeException('MaxMind DB integer exceeds PHP_INT_MAX');
            }
            $value = ($value << 8) | $byte;
        }
        return $value;
    }

    private function checkPointer(int $offset, int $start, int $end): void
    {
        if ($offset < $start || $offset >= $end) {
            throw new RuntimeException('MaxMind DB pointer is outside its section');
        }
    }

    private function checkRead(int $offset, int $length, int $end): void
    {
        if ($offset < 0 || $offset > $end || $length > $end - $offset) {
            throw new RuntimeException('MaxMind DB read is outside its section');
        }
    }

    private function take(int &$offset, int $length, int $end): string
    {
        $bytes = $this->read($offset, $length, $end);
        $offset += $length;
        return $bytes;
    }

    private function read(int $offset, int $length, int $end): string
    {
        $this->checkRead($offset, $length, $end);
        if ($length === 0) {
            return '';
        }
        if ($this->stream === null || @fseek($this->stream, $offset) !== 0) {
            throw new RuntimeException('Cannot seek in MaxMind DB file');
        }
        $bytes = @fread($this->stream, $length);
        if ($bytes === false || strlen($bytes) !== $length) {
            throw new RuntimeException('Truncated MaxMind DB file');
        }
        return $bytes;
    }
}
