<?php

namespace Kanboard\Plugin\Footfall\Helper;

use Kanboard\Core\Base;
use Kanboard\Plugin\Footfall\Model\Geo\Installer;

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
        return '<script defer src="'.$src.'" data-site="'.$id.'" referrerpolicy="strict-origin"></script>';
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
