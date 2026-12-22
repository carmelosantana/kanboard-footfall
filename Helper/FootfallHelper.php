<?php

namespace Kanboard\Plugin\Footfall\Helper;

use Kanboard\Core\Base;
use Kanboard\Plugin\Footfall\Model\Geo\Installer;
use Kanboard\Plugin\Footfall\Model\Limits;

final class FootfallHelper extends Base
{
    public function geoStatus(array $state): array
    {
        $public = array_replace(Installer::PUBLIC_STATE, array_intersect_key($state, Installer::PUBLIC_STATE));
        $current = array_search($public['step'], Installer::STEPS, true);
        $mark = match ($public['status']) {
            'running' => 'now',
            'failed' => 'fail',
            default => 'todo',
        };

        foreach (Installer::STEPS as $index => $step) {
            $public['steps'][$step] = match (true) {
                $public['status'] === 'installed', $current !== false && $index < $current => 'done',
                $index === $current => $mark,
                default => 'todo',
            };
        }
        return $public;
    }

    /** The named template variables, for passing a page's parameters on to a partial. */
    public function only(array $vars, array $names): array
    {
        return array_intersect_key($vars, array_flip($names));
    }

    public function text(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
    }

    public function tag(array $site): string
    {
        $url = rtrim(trim($this->configModel->get('application_url')), '/');
        if ($url === '') {
            return '';
        }

        $src = $this->text($url.'/plugins/Footfall/Assets/js/footfall.js');
        $id = $this->text($site['public_id']);
        $heat = (int) ($site['heatmaps'] ?? 0) === 1 ? ' data-heatmaps' : '';
        $replay = (int) ($site['replay'] ?? 0) === 1 && !$this->footfallReplay->serverOff() ? ' data-replay' : '';
        return '<script defer src="'.$src.'" data-site="'.$id.'"'.$heat.$replay.' referrerpolicy="strict-origin"></script>';
    }

    /** What to do about a site that counts nothing, as plain text. Empty while hits arrive. */
    public function arrivalHint(array $site, array $arrival): string
    {
        $url = rtrim(trim($this->configModel->get('application_url')), '/');
        if ($url === '') {
            return e('An administrator must set the application URL in Settings > Application settings. The script tag is built from it.');
        }
        if ($arrival['state'] === 'paused') {
            return e('The site is paused, so hits are not counted. Resume it to count them again.');
        }
        if ($arrival['state'] === 'receiving') {
            return '';
        }

        $domain = $site['domain'];
        return match (array_key_first($arrival['dropped_7d'])) {
            'domain' => e('Hits arrived from a page that is not on %s or %s, so they were not counted. Correct the domain, or add a site for the other host.', $domain, 'www.'.$domain),
            'site' => e('Hits arrived while the site was paused. Load a page to count a new one.'),
            'bot' => e('Only known bots have arrived, and they are not counted. Load a page in a normal browser.'),
            'dnt' => e('Hits arrived from browsers that send Do Not Track or Global Privacy Control, and those are not counted.'),
            'rate' => e('Hits arrived faster than the limits of %d a minute for the site and %d for one visitor.', Limits::SITE_PER_MINUTE, Limits::VISITOR_PER_MINUTE),
            'body' => e('Hits arrived in a form Footfall does not accept. Check that the page loads the current script.'),
            default => e("Nothing has arrived lately. Load a page on the site, then check that it has this site's tag and that the script loads. A Content Security Policy on the site must allow %s in script-src and connect-src.", $this->origin($url)),
        };
    }

    /** A CSP source with a path must end in a slash to cover what is below it, so hints name the origin. */
    private function origin(string $url): string
    {
        return preg_match('~\A[a-z][a-z0-9+.-]*://[^/?#]+~i', $url, $match) === 1 ? $match[0] : $url;
    }

    public function dropReasons(): array
    {
        return [
            'domain' => t('Another domain'),
            'site' => t('While paused'),
            'bot' => t('Known bots'),
            'dnt' => t('Do Not Track or Global Privacy Control'),
            'rate' => t('Over the rate limit'),
            'body' => t('Not a valid hit'),
        ];
    }

    public function pct(int $value, int $max): int
    {
        return $max <= 0 ? 0 : (int) round(100 * min($max, max(0, $value)) / $max);
    }

    public function duration(int $seconds): string
    {
        return $seconds >= 3600
            ? t('%dh %dm', intdiv($seconds, 3600), intdiv($seconds % 3600, 60))
            : t('%dm %ds', intdiv($seconds, 60), $seconds % 60);
    }

    public function chart(array $series): string
    {
        $width = 600;
        $height = 200;
        $max = max([1, ...array_column($series, 'views'), ...array_column($series, 'visitors')]);
        $intervals = max(1, count($series) - 1);
        $label = $this->helper->text->e(t('Line chart of page views and visitors over time'));
        $svg = '<svg viewBox="0 0 '.$width.' '.$height.'" role="img" aria-label="'.$label.'" fill="none" stroke-width="2">';
        foreach ([50, 100, 150] as $y) {
            $svg .= '<line data-chart-grid x1="0" x2="'.$width.'" y1="'.$y.'" y2="'.$y.'"/>';
        }

        foreach (['views' => '--chart-1', 'visitors' => '--chart-2'] as $key => $color) {
            $points = [];
            foreach (array_values($series) as $index => $row) {
                $x = $index * $width / $intervals;
                $y = $height - 4 - (int) $row[$key] / $max * ($height - 12);
                $points[] = sprintf('%.1F %.1F', $x, $y);
            }
            if ($points === []) {
                $points[] = '0 '.($height - 4);
            }
            if (count($points) === 1) {
                $points[] = $points[0];
            }
            $svg .= '<path data-chart-color="'.$color.'" d="M'.implode(' L', $points).'"/>';
        }

        return $svg.'</svg>';
    }
}
