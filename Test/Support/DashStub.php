<?php

namespace Kanboard\Plugin\Footfall\Test\Support;

use Kanboard\Core\Base;

/** Stands in for Harbor's `$this->dash`, with its arguments and its escaping. */
final class DashStub extends Base
{
    /** @var list<array> */
    public static array $charts = [];

    public function badge(string $text, string $tone = ''): string
    {
        return '<span class="kd-d '.$tone.'">'.$this->e($text).'</span>';
    }

    public function spark(array $values): string
    {
        return '<svg class="kd-spark" viewBox="0 0 100 24"></svg>';
    }

    public function share(array $parts, string $label): string
    {
        return '<div class="kd-share" role="img" aria-label="'.$this->e($label.': '.implode(', ', array_map(
            static fn (array $part): string => $part['label'].' '.$part['value'], $parts))).'"></div>';
    }

    public function chart(array $chart): string
    {
        self::$charts[] = $chart;
        $text = [$chart['name'], $chart['compare']['name'] ?? '', $chart['partial'] ?? '', $chart['caption'], $chart['labelHeading'],
            ...$chart['labels'], ...array_column($chart['marks'], 'text')];
        foreach ($chart['values'] as $value) {
            $text[] = $chart['format']($value).' '.$chart['axis']($value);
        }
        return '<figure class="kd-chart">'.$this->e(implode('|', $text)).'</figure>';
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
