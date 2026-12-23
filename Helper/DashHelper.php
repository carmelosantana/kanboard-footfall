<?php

namespace Kanboard\Plugin\Footfall\Helper;

use Kanboard\Core\Base;
use Kanboard\Plugin\Footfall\Model\Display;
use Kanboard\Plugin\Footfall\Model\Report;

/**
 * Pieces of the analytics page. Every control is a plain link that rebuilds the page for a new URL state, so the
 * page works without script; footfall-dash.js only adds the realtime poll. The chart, badges,
 * sparklines and share bars are Harbor's dash kit.
 * Every label passes through e() here, once.
 */
final class DashHelper extends Base
{
    private const AH = ' aria-hidden="true"';
    private const DIMS = [
        'path' => ['Pages', 'Page'], 'entry' => ['Entry pages', 'Entry page'], 'exit' => ['Exit pages', 'Exit page'],
        'title' => ['Titles', 'Title'], 'hostname' => ['Hostnames', 'Hostname'], 'tag' => ['Tags', 'Tag'],
        'source' => ['Referrers', 'Referrer'], 'channel' => ['Channels', 'Channel'], 'utm_source' => ['UTM source', 'UTM source'],
        'utm_medium' => ['Medium', 'UTM medium'], 'utm_campaign' => ['Campaign', 'UTM campaign'], 'utm_content' => ['Content', 'UTM content'],
        'utm_term' => ['Term', 'UTM term'], 'country' => ['Countries', 'Country'], 'lang' => ['Languages', 'Language'],
        'device' => ['Devices', 'Device'], 'browser' => ['Browsers', 'Browser'], 'os' => ['Systems', 'System'],
        'screen' => ['Screen widths', 'Screen width'], 'app_version' => ['Versions', 'Version'], 'model' => ['Models', 'Model'],
        'event' => ['Events', 'Event'],
    ];

    private array $base = [];
    private array $state = [];

    /** The route every link starts from, and the current URL state they change. */
    public function context(string $controller, string $action, array $params, array $state): void
    {
        $this->base = [$controller, $action, $params];
        $this->state = $state;
    }

    /** A CSV download of the range's series, or of one dimension, where the page offers exports (not on share links). */
    public function csvLink(?string $dim = null): string
    {
        [$controller, , $params] = $this->base;
        if (!in_array($controller, ['FootfallController', 'FootfallGlobalController'], true) || ($params['site'] ?? null) === 'all') {
            return '';
        }
        $params += array_intersect_key($this->state, array_flip(['range', 'from', 'to', 'f'])) + ($dim === null ? [] : ['dim' => $dim]);
        return '<a class="ff-csv" href="'.$this->helper->url->href($controller, 'export', $params).'" download>CSV</a>';
    }

    /** "Open on page": draws this page's heat over the live site in a new tab. Empty without a project route. */
    public function overlayLink(string $path, array $siteRoute): string
    {
        if (!isset($siteRoute['project_id'], $siteRoute['site_id'])) {
            return '';
        }
        $params = $siteRoute + ['plugin' => 'Footfall', 'heat' => $path] + array_intersect_key($this->state, array_flip(['range', 'from', 'to']));
        return '<a class="ff-open" href="'.$this->helper->url->href('FootfallController', 'heatOverlay', $params).'" target="_blank" rel="noopener">'
            .t('Open on page').' <span aria-hidden="true">↗</span></a>';
    }

    /** A URL for the current state with $change applied. Null removes a key; f, tab and sort merge one level deep. */
    public function href(array $change = []): string
    {
        $state = $this->state;
        foreach ($change as $key => $value) {
            if (in_array($key, ['f', 'tab', 'sort'], true) && is_array($value)) {
                foreach ($value as $inner => $innerValue) {
                    if ($innerValue === null) {
                        unset($state[$key][$inner]);
                    } else {
                        $state[$key][$inner] = $innerValue;
                    }
                }
                if (($state[$key] ?? []) === []) {
                    unset($state[$key]);
                }
            } elseif ($value === null) {
                unset($state[$key]);
            } else {
                $state[$key] = $value;
            }
        }
        [$controller, $action, $params] = $this->base;
        return $this->helper->url->href($controller, $action, $params + $state);
    }

    public function nav(array $change, string $html, string $attrs = ''): string
    {
        return '<a href="'.$this->href($change).'"'.$attrs.'>'.$html.'</a>';
    }

    public function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function int(int|float|null $n): string
    {
        return $n === null ? Display::DASH : number_format((float) $n);
    }

    public function compact(int|float $n): string
    {
        foreach ([[1e6, 'M'], [1e3, 'k']] as [$size, $unit]) {
            if (abs($n) >= $size) {
                $v = $n / $size;
                return rtrim(rtrim(number_format($v, abs($v) >= 100 ? 0 : 1, '.', ''), '0'), '.').$unit;
            }
        }
        return (string) round($n, 2);
    }

    public function pct(int|float|null $n, int $digits = 0): string
    {
        return $n === null ? Display::DASH : number_format((float) $n, $digits).'%';
    }

    public function duration(int|float|null $seconds): string
    {
        if ($seconds === null) {
            return Display::DASH;
        }
        $s = (int) round($seconds);
        return match (true) {
            $s < 60 => $s.'s',
            $s < 3600 => intdiv($s, 60).'m'.($s % 60 ? ' '.($s % 60).'s' : ''),
            default => intdiv($s, 3600).'h '.intdiv($s % 3600, 60).'m',
        };
    }

    /** A KPI value in its unit. */
    public function metric(string $key, int|float|null $value): string
    {
        return match ($key) {
            'bounce_rate' => $this->pct($value),
            'visit_seconds' => $this->duration($value),
            'views_per_visit' => $value === null ? Display::DASH : number_format((float) $value, 2),
            default => $this->int($value),
        };
    }

    public function badge(array $delta, bool $lowerIsBetter = false): string
    {
        return $delta['dir'] === 'none' ? ''
            : $this->helper->dash->badge(Display::fmtDelta($delta), Display::tone($delta['dir'], $lowerIsBetter));
    }

    public function ptBadge(int|float|null $cur, int|float|null $prev, bool $lowerIsBetter = false): string
    {
        $p = Display::pointDelta($cur, $prev);
        if ($p['dir'] === 'none') {
            return '';
        }
        $sign = $p['pts'] > 0 ? '+' : ($p['pts'] < 0 ? '−' : '');
        return '<span class="kd-d '.Display::tone($p['dir'], $lowerIsBetter).'">'.$sign.abs($p['pts']).' <abbr title="'.$this->e(t('percentage points')).'">pt</abbr></span>';
    }

    public function spark(array $values): string
    {
        return $this->helper->dash->spark($values);
    }

    /** [plural, singular] names of a dimension. */
    public function dimNames(string $dim): array
    {
        return array_map('t', self::DIMS[$dim] ?? [$dim, $dim]);
    }

    /** A stored label as people read it: country and language names, "Direct" for no referrer. */
    public function label(string $dim, string $label): string
    {
        if ($label === '' || $label === '(unknown)') {
            return t('Unknown');
        }
        if ($label === '(direct)') {
            return t('Direct');
        }
        if (class_exists(\Locale::class)) {
            if ($dim === 'country' && preg_match('/\A[A-Z]{2}\z/', $label)) {
                $name = \Locale::getDisplayRegion('-'.$label, 'en');
                return $name !== '' && $name !== $label ? $name : $label;
            }
            if ($dim === 'lang' && preg_match('/\A[a-z]{2,3}(-[A-Za-z]{2,4})?\z/', $label)) {
                $name = \Locale::getDisplayName($label, 'en');
                return $name !== '' ? $name : $label;
            }
        }
        return $dim === 'device' ? ucfirst($label) : $label;
    }

    /** A row label: a bar, an optional swatch and the text, as a filter link unless $link is false. */
    public function rowCell(string $dim, array $row, int|float $top, bool $link = true, ?int $swatch = null): string
    {
        $text = $this->e($this->label($dim, $row['label']));
        $inner = '<span class="kd-bar" style="--w:'.Display::pct($row['visitors'] ?? $row['views'] ?? 0, $top).'%"></span>'
            .($swatch !== null ? '<i class="kd-sw" style="--c:'.$this->color($swatch).'"></i>' : '')
            .'<span class="kd-lab">'.$text.'</span>';
        $filterable = $link && isset(\Kanboard\Plugin\Footfall\Model\Query::FILTERS[$dim]) && $row['label'] !== '';
        if (!$filterable) {
            return '<span class="kd-row">'.$inner.'</span>';
        }
        $active = ($this->state['f'][$dim] ?? null) === $row['label'];
        $title = ($active ? t('Remove the filter') : t('Show only')).' '.$this->e($this->dimNames($dim)[1]).': '.$text;
        return $this->nav(['f' => [$dim => $active ? null : $row['label']]], $inner,
            ' class="kd-row" title="'.$title.'"'.($active ? ' aria-current="true"' : ''));
    }

    public function mini(string $dim, array $rows, int $n = 4): string
    {
        $rows = array_slice($rows, 0, $n);
        $top = max([1, ...array_column($rows, 'visitors')]);
        $html = '<ol class="ff-mini">';
        foreach ($rows as $row) {
            $html .= '<li>'.$this->rowCell($dim, $row, $top).'<span class="kd-n">'.$this->int($row['visitors']).'</span></li>';
        }
        return $html.'</ol>';
    }

    public function color(int $i): string
    {
        return $i < 5 ? 'var(--chart-'.($i + 1).')' : 'var(--kd-rest)';
    }

    /** A stacked share bar; the aria label carries every share. */
    public function shareBar(array $rows, string $dim, string $label): string
    {
        return $this->helper->dash->share(array_map(
            fn (array $row): array => ['label' => $this->label($dim, $row['label']), 'value' => $row['visitors']], $rows), $label);
    }

    public function dayHour(array $grid): string
    {
        $peak = max(1, ...array_merge(...$grid['cells']));
        $hh = static fn (int $h): string => str_pad((string) $h, 2, '0', STR_PAD_LEFT);
        $head = '';
        for ($h = 0; $h < 24; ++$h) {
            $head .= '<th scope="col">'.($h % 6 ? '<span class="kd-vh">'.$hh($h).'</span>' : $hh($h)).'</th>';
        }
        $body = '';
        foreach ($grid['cells'] as $d => $hours) {
            $day = t($grid['rows'][$d]);
            $body .= '<tr><th scope="row">'.$day.'</th>';
            foreach ($hours as $h => $v) {
                $body .= '<td style="--v:'.round(100 * $v / $peak).'%" title="'.$day.' '.$hh($h).':00 · '.$this->int($v).' '.t('views').'">'.$v.'</td>';
            }
            $body .= '</tr>';
        }
        return '<table class="ff-dh"><caption class="kd-vh">'.t('Page views by weekday and hour, UTC').'</caption><thead><tr><td></td>'.$head
            .'</tr></thead><tbody>'.$body.'</tbody></table><p class="ff-scale"'.self::AH.'>'.t('Fewer').'<i></i><i></i><i></i><i></i>'.t('More views').'</p>';
    }

    public function card(string $id, string $title, string $body, string $class = '', string $tools = ''): string
    {
        return '<article class="kd-card'.($class !== '' ? ' '.$class : '').'" id="ff-'.$id.'"><header class="kd-ch"><h3>'.$title.'</h3>'
            .$tools.'</header>'.$body.'</article>';
    }

    /** A table card with dimension tabs, sortable headers, filter links and the previous period's change. */
    public function dimCard(string $id, string $title, array $card, bool $compare, bool $app = false, bool $swatch = false, string $pre = ''): string
    {
        if ($card['dim'] === null) {
            return $this->card($id, $title, '<p class="kd-none">'.t('Nothing recorded for this range and filter.').'</p>');
        }
        $dim = $card['dim'];
        [$key, $dir] = $card['sort'] ?? ['', ''];
        $th = function (string $sortKey, string $label, bool $narrow = false) use ($id, $key, $dir): string {
            $next = $key === $sortKey ? ($dir === 'desc' ? 'asc' : 'desc') : ($sortKey === 'label' ? 'asc' : 'desc');
            $arrow = $key === $sortKey ? '<i'.self::AH.'>'.($dir === 'asc' ? '↑' : '↓').'</i>' : '';
            return '<th scope="col"'.($narrow ? ' class="kd-x"' : '').($key === $sortKey ? ' aria-sort="'.$dir.'ending"' : '').'>'
                .$this->nav(['sort' => [$id => $sortKey.'.'.$next]], $label.$arrow).'</th>';
        };
        $tabs = '';
        if (count($card['tabs']) > 1) {
            $tabs = '<nav class="kd-tabs" aria-label="'.$this->e($title).'">';
            foreach ($card['tabs'] as $tab) {
                $tabs .= $this->nav(['tab' => [$id => $tab], 'sort' => [$id => null]], $this->e($this->dimNames($tab)[0]),
                    $tab === $dim ? ' aria-current="true"' : '');
            }
            $tabs .= '</nav>';
        }
        $rows = $card['rows'];
        $top = max([1, ...array_column($rows, 'visitors')]);
        $body = '';
        foreach ($rows as $i => $row) {
            $body .= '<tr><th scope="row">'.$this->rowCell($dim, $row, $top, !$app, $swatch ? $i : null).'</th><td>'.$this->int($row['visitors']).'</td>'
                .($compare ? '<td>'.$this->badge(Display::delta($row['visitors'], $row['prev_visitors'] ?? null)).'</td>' : '')
                .'<td class="kd-x">'.$this->int($row['views']).'</td><td class="kd-x">'.$this->int($row['visits']).'</td></tr>';
        }
        $head = '<thead><tr>'.$th('label', $this->e($this->dimNames($dim)[1])).$th('visitors', $app ? t('Users') : t('Visitors'))
            .($compare ? $th('change', t('Change')) : '').$th('views', $dim === 'event' ? t('Count') : t('Views'), true)
            .$th('visits', $app ? t('Sessions') : t('Visits'), true).'</tr></thead>';
        return $this->card($id, $title, $pre.'<div class="kd-scroll"><table class="kd-t">'.$head.'<tbody>'.$body.'</tbody></table></div>'
            .($app ? '' : '<p class="ff-cardfoot">'.$this->csvLink($dim).'</p>'), '', $tabs);
    }

    /**
     * The trend, drawn by Harbor's dash kit: the current line (with a still-filling last hour or day), the comparison
     * dashed, and notes flagged. The kit escapes every name, so pass plain text: e(), not t().
     *
     * @param list<array{label: string, ts: int}> $series
     */
    public function chart(array $series, ?array $previous, string $metric, string $label, string $unit, array $notes, string $cmpLabel, int $now): string
    {
        $hourly = $unit === 'hour';
        $values = static fn (array $rows): array => array_map(static fn (array $r): int => (int) $r[$metric], $rows);
        $marks = [];
        if (!$hourly) {
            $index = array_flip(array_map(static fn (array $r): int => (int) gmdate('Ymd', $r['ts']), $series));
            foreach ($notes as $note) {
                if (isset($index[$note['day']])) {
                    $marks[] = ['at' => $index[$note['day']], 'text' => $note['text']];
                }
            }
        }
        $last = end($series);
        $filling = $last !== false && $last['ts'] + ($hourly ? 3600 : 86400) > $now;

        return $this->helper->dash->chart([
            'name' => $label,
            'labels' => array_map(static fn (array $r): string => $hourly ? $r['label'] : gmdate('M j', $r['ts']), $series),
            'values' => $values($series),
            'marks' => $marks,
            'format' => $this->int(...),
            'axis' => $this->compact(...),
            'caption' => $hourly ? e('Per hour, UTC') : e('Per day, UTC'),
            'labelHeading' => $hourly ? e('Hour') : e('Day'),
        ] + ($previous === null ? [] : ['compare' => ['name' => $cmpLabel, 'values' => $values(array_slice($previous, 0, count($series)))]])
            + ($filling ? ['partial' => $hourly ? e('Current hour, still filling') : e('Today, still filling')] : []));
    }

    /** Web vital value in its unit. */
    public function vital(string $metric, float $value): string
    {
        if ($metric === 'cls') {
            return (string) round($value, 3);
        }
        return $value >= 1000 ? round($value / 1000, 2).' s' : (int) round($value).' ms';
    }

    public function rate(string $rating, string $text = ''): string
    {
        [$mark, $word] = match ($rating) {
            'good' => ['✓', t('Good')],
            'ok' => ['!', t('Needs work')],
            'poor' => ['✕', t('Poor')],
            default => ['', t('No data')],
        };
        return '<span class="kd-rate '.$rating.'"><i'.self::AH.'>'.$mark.'</i>'.($text !== '' ? $text : $word).'</span>';
    }

    public function money(float $amount, string $currency): string
    {
        if (class_exists(\NumberFormatter::class) && preg_match('/\A[A-Z]{3}\z/', $currency)) {
            $formatted = (new \NumberFormatter('en_US', \NumberFormatter::CURRENCY))->formatCurrency($amount, $currency);
            if ($formatted !== false) {
                return $formatted;
            }
        }
        return number_format($amount, 2).($currency !== '' ? ' '.$currency : '');
    }

    public static function vitalThresholds(): array
    {
        return Report::VITALS;
    }
}
