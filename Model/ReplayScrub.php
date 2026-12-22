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

    private const TOKEN = '~/\*.*?(?:\*/|\z)|url\(\s*+(?:"(?:\\\\.|[^"\\\\\n])*+"|\'(?:\\\\.|[^\'\\\\\n])*+\'|(?:\\\\.|[^)"\'\\\\])[^)]*+)?\s*+(?:\)|\z)|"(?:\\\\.|[^"\\\\\n])*+(?:"|\z|(?=\n))|\'(?:\\\\.|[^\'\\\\\n])*+(?:\'|\z|(?=\n))~is';
    private const KEPT_ATTRIBUTE = '/\[\s*(?:id|class|type|dir|role|media|aria-(?:expanded|hidden|selected|checked|current|pressed|disabled)|data-(?:state|theme|open))\s*[~|^$*]?=\s*\z/i';
    private const WORDS = 'inherit initial unset revert none auto normal transparent currentcolor black white red green blue '
        .'gray grey yellow orange purple pink brown silver navy teal solid dashed dotted double hidden visible '
        .'scroll inset outset block inline flex grid contents row column wrap nowrap start end center left '
        .'right top bottom stretch baseline between space-between space-around bold bolder lighter italic '
        .'uppercase lowercase capitalize underline ease ease-in ease-out ease-in-out linear forwards both '
        .'infinite alternate all opacity transform color background-color min-content max-content fit-content '
        .'minmax repeat cover contain no-repeat srgb display-p3 in to from at circle ellipse deg var calc min '
        .'max clamp env rgb rgba hsl hsla hwb lab lch oklab oklch color-mix linear-gradient radial-gradient '
        .'conic-gradient cubic-bezier steps translate translatex translatey scale rotate skew blur brightness '
        .'drop-shadow serif sans-serif monospace system-ui ui-monospace ui-sans-serif light dark';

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
            $set = is_array($data['set'] ?? null) ? $data['set'] : null;
            $out = self::styles(array_diff_key($data, ['set' => true]));
            if ($set !== null && is_string($set['property'] ?? null)) {
                $out['set'] = ['property' => $set['property'], 'value' => self::declared($set['property'], $set['value'] ?? null)]
                    + (is_string($set['priority'] ?? null) ? ['priority' => self::css($set['priority'])] : []);
            }
            return $out;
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
                    $name === 'style' || $name === '_cssText' => is_array($value) ? self::declarations($value) : (is_string($value) ? self::css($value) : $value),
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

    /** @see css() in Assets/js/footfall-recorder.js; Test/Support/replay-css.json holds both to the same results. */
    private static function css(mixed $css): string
    {
        $css = is_string($css) ? $css : '';
        $css = (string) preg_replace_callback('/\\\\(?:([0-9a-f]{1,6})\s?|(.))/is', static function (array $m): string {
            $code = $m[1] !== '' ? hexdec($m[1]) & 0xffff : ord($m[2]);
            return $code < 128 && preg_match('/[a-z-]/i', chr($code)) === 1 ? chr($code) : $m[0];
        }, $css);
        $whole = $css;
        $css = (string) preg_replace_callback(self::TOKEN, static function (array $m) use ($whole): string {
            [$token, $at] = $m[0];
            if (str_starts_with($token, '/*')) {
                return $token === '/* rr_split */' ? $token : '';
            }
            if (stripos($token, 'url') === 0) {
                return 'none';
            }
            return preg_match('/\A(["\'])[\w -]{0,40}\1\z/', $token) === 1 && preg_match('/\d{5}/', $token) !== 1
                && preg_match(self::KEPT_ATTRIBUTE, substr($whole, max(0, $at - 60), min(60, $at))) === 1 ? $token : '""';
        }, $css, flags: PREG_OFFSET_CAPTURE);
        $css = (string) preg_replace(['/@import[^;]*;?/i', '/@font-face\s*\{[^}]*\}?/i'], '', $css);
        $css = (string) preg_replace_callback('/\[\s*([\w-]+)\s*([~|^$*]?=)\s*([^\]"\'\s][^\]"\']*)/', static fn (array $m): string =>
            preg_match(self::KEPT_ATTRIBUTE, '['.$m[1].$m[2]) === 1 && preg_match('/\A[\w -]{0,40}\z/', $m[3]) === 1 && preg_match('/\d{5}/', $m[3]) !== 1
                ? $m[0] : '['.$m[1].$m[2].'""', $css);
        $css = (string) preg_replace_callback('/(^|[;{}\s])(--[\w-]+)(\s*:\s*)(\{[^{}]*\}|[^;{}]*)/', static fn (array $m): string => self::harmless($m[4]) ? $m[0] : $m[1], $css);
        $css = (string) preg_replace('/[\w.+-]{1,64}\\\\?@[\w-]+(?:\\\\?\.[\w-]+)+/', '', $css);
        return (string) preg_replace('/(\.|#(?![0-9a-f]{3,8}\b))([a-z_-][\w-]{0,100}?)\d{5,}/i', '$1$2', $css);
    }

    private static function harmless(string $value): bool
    {
        static $words = null;
        $words ??= array_fill_keys(explode(' ', self::WORDS), true);
        $rest = (string) preg_replace(['/#[0-9a-f]{3,8}\b/i', '/--[\w-]+/'], ' ', $value);
        if (preg_match('/\d{7}/', $rest) === 1) {
            return false;
        }
        preg_match_all('~[^\s()+*/%,.!-][^\s()+*/%,.!]*~', (string) preg_replace('/(?:\d*\.)?\d+(?:%|[a-z]{1,5}\b)?/i', ' ', $rest), $found);
        foreach ($found[0] as $word) {
            if (!isset($words[strtolower($word)])) {
                return false;
            }
        }
        return true;
    }

    private static function declared(string $property, mixed $value): mixed
    {
        return match (true) {
            is_array($value) => array_map(static fn (mixed $item): mixed => is_array($item) ? null : self::declared($property, $item), $value),
            is_string($value) => str_starts_with($property, '--') && !self::harmless($value) ? '' : self::css($value),
            default => $value,
        };
    }

    private static function declarations(array $style): array
    {
        $out = [];
        foreach ($style as $property => $value) {
            $out[$property] = self::declared((string) $property, $value);
        }
        return $out;
    }

    private static function plain(string $value): string
    {
        return (string) preg_replace(['/[^\s@]{1,64}@[^\s@]+/', '/\d{5,}/'], ['', '#'], $value);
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
