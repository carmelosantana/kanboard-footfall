<?php

namespace Kanboard\Plugin\Footfall\Model;

/**
 * The same cleaning as Assets/js/footfall-recorder.js, repeated when a recording is read: the browser's copy keeps
 * personal data from being sent, this one keeps a changed or hostile sender's data from being shown. One instance
 * reads one recording in order, because it remembers which nodes hold style text.
 */
final class ReplayScrub
{
    private const ATTRIBUTES = '/\A(?:id|class|style|type|media|width|height|colspan|rowspan|dir|disabled|checked|selected|hidden|open|role|_cssText|rr_(?:width|height|left|top|scrollLeft|scrollTop))\z/';
    private const STATES = '/\A(?:aria-(?:expanded|hidden|selected|checked|current|pressed|disabled)|data-(?:state|theme|open))\z/';
    /** Pointer, scroll, viewport, touch, drag and selection events: numbers only. */
    private const NUMERIC = [1, 2, 3, 4, 6, 12, 14];
    /** Style rule, style declaration and adopted style sheet changes. */
    private const STYLES = [8, 13, 15];

    /** @var array<int, true> */
    private array $styleElements = [];
    /** @var array<int, true> */
    private array $styleText = [];

    /** The event without URLs, text or unlisted attributes; null for a kind the player does not need. */
    public function event(array $event): ?array
    {
        $type = $event['type'] ?? null;
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        if ($type === 4) {
            $data = self::numbers($data) + (is_string($data['href'] ?? null) ? ['href' => substr($data['href'], 0, strcspn($data['href'], '?#'))] : []);
        } elseif ($type === 2) {
            $data = (is_array($data['node'] ?? null) ? ['node' => $this->node($data['node'], false)] : []) + self::numbers(array_diff_key($data, ['node' => true]));
        } elseif ($type === 3) {
            $data = $this->change($data);
        } elseif ($type === 0 || $type === 1) {
            $data = [];
        } else {
            return null;
        }
        $timestamp = $event['timestamp'] ?? null;
        return $data === null || (!is_int($timestamp) && !is_float($timestamp)) ? null : ['type' => $type, 'timestamp' => $timestamp, 'data' => $data];
    }

    private function change(array $data): ?array
    {
        $source = $data['source'] ?? null;
        if (in_array($source, self::NUMERIC, true)) {
            return self::numbers($data);
        }
        if (in_array($source, self::STYLES, true)) {
            return self::styles($data);
        }
        if ($source === 5) {
            return self::numbers($data) + ['text' => self::mask($data['text'] ?? '')];
        }
        if ($source !== 0) {
            return null;
        }
        $list = static fn (string $key): array => array_values(array_filter(is_array($data[$key] ?? null) ? $data[$key] : [], 'is_array'));
        $adds = [];
        foreach ($list('adds') as $add) {
            if (is_array($add['node'] ?? null)) {
                $inStyle = isset($this->styleElements[self::id($add['parentId'] ?? null)]);
                $adds[] = ['node' => $this->node($add['node'], $inStyle)] + self::numbers(array_diff_key($add, ['node' => true]), true);
            }
        }
        return [
            'source' => 0,
            'texts' => array_map(fn (array $t): array => self::numbers($t) + [
                'value' => isset($this->styleText[self::id($t['id'] ?? null)]) ? self::css($t['value'] ?? '') : self::mask($t['value'] ?? ''),
            ], $list('texts')),
            'attributes' => array_map(static fn (array $a): array => self::numbers(array_diff_key($a, ['attributes' => true]))
                + ['attributes' => self::attributes(is_array($a['attributes'] ?? null) ? $a['attributes'] : [], '')], $list('attributes')),
            'removes' => array_map(static fn (array $r): array => self::numbers($r), $list('removes')),
            'adds' => $adds,
        ] + self::numbers($data);
    }

    private function node(array $node, bool $inStyle): array
    {
        $out = self::numbers(array_diff_key($node, ['childNodes' => true, 'attributes' => true]));
        $type = $node['type'] ?? null;
        if ($type === 2) {
            $tag = is_string($node['tagName'] ?? null) ? $node['tagName'] : 'div';
            $inStyle = strtolower($tag) === 'style';
            if ($inStyle) {
                $this->styleElements[self::id($node['id'] ?? null)] = true;
            }
            $out += ['tagName' => $tag, 'attributes' => self::attributes(is_array($node['attributes'] ?? null) ? $node['attributes'] : [], strtolower($tag))];
        } elseif ($type === 3) {
            if ($inStyle) {
                $this->styleText[self::id($node['id'] ?? null)] = true;
            }
            $out['textContent'] = $inStyle ? self::css($node['textContent'] ?? '') : self::mask($node['textContent'] ?? '');
        } elseif ($type === 4 || $type === 5) {
            $out['textContent'] = '';
        } else {
            $out += array_filter(array_intersect_key($node, ['name' => 1, 'publicId' => 1, 'systemId' => 1, 'compatMode' => 1]), 'is_string');
        }
        if (is_array($node['childNodes'] ?? null)) {
            $out['childNodes'] = [];
            foreach ($node['childNodes'] as $child) {
                if (is_array($child)) {
                    $out['childNodes'][] = $this->node($child, $inStyle);
                }
            }
        }
        return $out;
    }

    private static function attributes(array $attributes, string $tag): array
    {
        $out = [];
        foreach ($attributes as $name => $value) {
            $name = (string) $name;
            if ($name === 'href' && ($tag === 'a' || $tag === 'area')) {
                $out['href'] = '#';
            } elseif (preg_match(self::STATES, $name) === 1) {
                if (!is_string($value) || preg_match('/\A[a-z-]{0,20}\z/i', $value) === 1) {
                    $out[$name] = is_array($value) ? null : $value;
                }
            } elseif (preg_match(self::ATTRIBUTES, $name) === 1) {
                $out[$name] = match (true) {
                    $name === 'style' || $name === '_cssText' => is_array($value) ? self::styles($value) : (is_string($value) ? self::css($value) : $value),
                    is_string($value) => self::plain($value),
                    is_array($value) => null,
                    default => $value,
                };
            }
        }
        return $out;
    }

    /** Numbers, booleans and (in lists and objects) their containers; no text. */
    private static function numbers(array $value, bool $nulls = false): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            if (is_int($item) || is_float($item) || is_bool($item) || ($nulls && $item === null)) {
                $out[$key] = $item;
            } elseif (is_array($item)) {
                $out[$key] = self::numbers($item, $nulls);
            }
        }
        return $out;
    }

    private static function styles(array $value): array
    {
        return array_map(static fn (mixed $item): mixed => is_array($item) ? self::styles($item) : (is_string($item) ? self::css($item) : $item), $value);
    }

    private static function css(mixed $css): string
    {
        $css = is_string($css) ? $css : '';
        $css = (string) preg_replace('/url\(\s*(?:"[^"]*"|\'[^\']*\'|[^)]*)\s*\)/i', 'none', $css);
        $css = (string) preg_replace('/@import[^;]*;?/i', '', $css);
        return (string) preg_replace('/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/', '', $css);
    }

    private static function plain(string $value): string
    {
        return (string) preg_replace(['/[^\s@]+@[^\s@]+/', '/\d{5,}/'], ['', '#'], $value);
    }

    private static function mask(mixed $text): string
    {
        return is_string($text) ? (string) preg_replace('/\S/u', '*', $text) : '';
    }

    private static function id(mixed $id): int
    {
        return is_int($id) ? $id : -1;
    }
}
