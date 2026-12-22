<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Display;
use PHPUnit\Framework\TestCase;

final class DisplayTest extends TestCase
{
    public function testDeltaCoversGrowthDeclineNewAndMissing(): void
    {
        $this->assertSame(['dir' => 'up', 'pct' => 22, 'abs' => 2316], Display::delta(12755, 10439));
        $this->assertSame(['dir' => 'down', 'pct' => -5, 'abs' => -5], Display::delta(95, 100));
        $this->assertSame(['dir' => 'flat', 'pct' => 0, 'abs' => 0], Display::delta(0, 0));
        $this->assertSame(['dir' => 'new', 'pct' => null, 'abs' => 7], Display::delta(7, 0));
        $this->assertSame(['dir' => 'none', 'pct' => null, 'abs' => null], Display::delta(7, null));
        $this->assertSame('+22%', Display::fmtDelta(Display::delta(12755, 10439)));
        $this->assertSame('−5%', Display::fmtDelta(Display::delta(95, 100)));
        $this->assertSame('new', Display::fmtDelta(Display::delta(7, 0)));
        $this->assertSame('good', Display::tone('up'));
        $this->assertSame('bad', Display::tone('up', true));
        $this->assertSame(['dir' => 'down', 'pts' => -0.7], Display::pointDelta(21.6, 22.3));
    }

    public function testNiceTicksReachTheMaximumInRoundSteps(): void
    {
        $this->assertSame(['max' => 800, 'ticks' => [0, 200, 400, 600, 800]], Display::niceTicks(610));
        $this->assertSame(['max' => 1, 'ticks' => [0, 1]], Display::niceTicks(0));
        $this->assertSame([0, 2.5, 5, 7.5, 10], Display::niceTicks(9)['ticks']);
    }

    public function testLinePathSpansTheSeriesAndBreaksOnGaps(): void
    {
        $this->assertSame('M0,100L50,50L100,0', Display::linePath([0, 5, 10], 100, 100, 10));
        $this->assertSame('M0,50L100,50', Display::linePath([5], 100, 100, 10));
        $this->assertSame('M0,100M100,0', Display::linePath([0, null, 10], 100, 100, 10));
        $this->assertSame('M50,50L100,0', Display::linePath([0, 5, 10], 100, 100, 10, 1, 2));
        $this->assertSame('', Display::linePath([], 100, 100, 10));
    }

    public function testMoversRankTheBiggestVisitorChanges(): void
    {
        $now = ['channel' => [['label' => 'Direct', 'visitors' => 100], ['label' => 'Social', 'visitors' => 40]],
            'country' => [['label' => 'DE', 'visitors' => 90], ['label' => '', 'visitors' => 500]]];
        $before = ['channel' => [['label' => 'Direct', 'visitors' => 160], ['label' => 'Social', 'visitors' => 40]],
            'country' => [['label' => 'DE', 'visitors' => 10]]];
        $movers = Display::movers($now, $before, ['channel', 'country'], 3);
        $this->assertSame([['country', 'DE', 80], ['channel', 'Direct', -60]], array_map(
            static fn (array $m): array => [$m['dim'], $m['label'], $m['abs']], $movers
        ), 'Unchanged and blank labels are left out; a label new this period counts in full.');
    }

    public function testSharesSumVisitorsToAHundred(): void
    {
        $this->assertSame([75.0, 25.0], array_column(Display::shares([['visitors' => 3], ['visitors' => 1]]), 'share'));
        $this->assertSame([0.0], array_column(Display::shares([['visitors' => 0]]), 'share'));
    }

    public function testVerdictPhrasesAndBusiestHour(): void
    {
        $this->assertSame('22% more than', Display::verdictPhrase(Display::delta(12755, 10439)));
        $this->assertSame('5% fewer than', Display::verdictPhrase(Display::delta(95, 100)));
        $this->assertSame('level with', Display::verdictPhrase(Display::delta(5, 5)));
        $this->assertSame('', Display::verdictPhrase(Display::delta(5, null)));

        $cells = array_fill(0, 7, array_fill(0, 24, 0));
        $this->assertNull(Display::busiest($cells));
        $cells[5][12] = 178;
        $cells[1][9] = 40;
        $this->assertSame(['day' => 5, 'hour' => 12, 'value' => 178], Display::busiest($cells));
    }

    public function testFunnelStepsReportShareOfFirstAndOfPrevious(): void
    {
        $steps = Display::funnel([100, 40, 10]);
        $this->assertSame([100.0, 40.0, 10.0], array_column($steps, 'of_first'));
        $this->assertSame([100.0, 40.0, 25.0], array_column($steps, 'of_prev'));
        $this->assertSame([0, 60, 30], array_column($steps, 'drop'));
        $this->assertSame([0.0, 0.0], array_column(Display::funnel([0, 0]), 'of_first'));
    }

    public function testVitalRatingAndTrack(): void
    {
        $this->assertSame('good', Display::rateVital(2140, 2500, 4000));
        $this->assertSame('ok', Display::rateVital(240, 200, 500));
        $this->assertSame('poor', Display::rateVital(0.3, 0.1, 0.25));
        $this->assertSame(['good' => 50.0, 'poor' => 80.0, 'at' => 100.0], Display::vitalTrack(9000, 2500, 4000));
    }
}
