<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Goals;

final class GoalsTest extends FootfallTestCase
{
    private Goals $goals;
    private int $siteId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->goals = $this->container['footfallGoals'];
        $this->siteId = $this->sites->create($this->project(), 'Shop', 'shop.test', 1);
    }

    public function testGoalsValidateTheirPattern(): void
    {
        $this->assertGreaterThan(0, $this->goals->create($this->siteId, 'Signed up', 'event', 'signup'));
        $this->assertGreaterThan(0, $this->goals->create($this->siteId, 'Docs', 'path', '/docs/*'));
        $this->assertSame(0, $this->goals->create($this->siteId, 'Bad', 'path', 'docs'));
        $this->assertSame(0, $this->goals->create($this->siteId, '', 'event', 'signup'));
        $this->assertSame(['Signed up', 'Docs'], array_column($this->goals->forSite($this->siteId), 'name'));
    }

    public function testFunnelsKeepTwoToFiveValidSteps(): void
    {
        $steps = [['path', '/pricing'], ['event', 'signup'], ['path', '/welcome*']];
        $id = $this->goals->createFunnel($this->siteId, 'Checkout', $steps);
        $this->assertGreaterThan(0, $id);
        $this->assertSame([['id' => $id, 'name' => 'Checkout', 'steps' => $steps]], $this->goals->funnels($this->siteId));

        $this->assertSame(0, $this->goals->createFunnel($this->siteId, 'One', [['path', '/']]));
        $this->assertSame(0, $this->goals->createFunnel($this->siteId, 'Six', array_fill(0, 6, ['path', '/'])));
        $this->assertSame(0, $this->goals->createFunnel($this->siteId, 'Bad', [['path', '/'], ['nope', 'x']]));
        $this->assertFalse($this->goals->removeFunnel($this->siteId + 1, $id), 'A funnel is removed only through its own site.');
        $this->assertTrue($this->goals->removeFunnel($this->siteId, $id));
        $this->assertSame([], $this->goals->funnels($this->siteId));
    }

    public function testNotesAnnotateDaysInRange(): void
    {
        $user = $this->login('editor');
        $id = $this->goals->addNote($this->siteId, '2026-12-01', 'Winter newsletter sent', $user);
        $this->goals->addNote($this->siteId, '2026-11-01', 'Older', $user);
        $this->assertSame(0, $this->goals->addNote($this->siteId, '2026-13-01', 'Bad day', $user));
        $this->assertSame(0, $this->goals->addNote($this->siteId, '2026-12-02', '  ', $user));
        $this->assertSame([['id' => $id, 'day' => 20261201, 'text' => 'Winter newsletter sent']], $this->goals->notes($this->siteId, 20261115, 20261231));
        $this->assertTrue($this->goals->removeNote($this->siteId, $id));
        $this->assertSame([], $this->goals->notes($this->siteId, 20261115, 20261231));
    }
}
