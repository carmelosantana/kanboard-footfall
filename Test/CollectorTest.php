<?php

namespace Kanboard\Plugin\Footfall\Test;

use Error;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\Footfall\Controller\FootfallCollectController;
use Kanboard\Plugin\Footfall\Model\Ingest;

final class CollectorTest extends FootfallTestCase
{
    private const NOW = 1797116400;

    public function testRejectsGetWithoutRecordingAnything(): void
    {
        $this->assertResponse(405, 'GET', $this->validBody());
        $this->assertSame([], $this->container['db']->table('footfall_events')->findAll());
        $this->assertSame([], $this->container['db']->table('footfall_drops')->findAll());
    }

    public function testAcceptsValidPost(): void
    {
        $this->assertResponse(204, 'POST', $this->validBody());
        $rows = $this->container['db']->table('footfall_events')->findAll();
        $this->assertCount(1, $rows);
        $this->assertSame('/pricing', $rows[0]['path']);
    }

    public function testHidesInvalidPostOutcomeButTalliesTheDrop(): void
    {
        $this->assertResponse(204, 'POST', 'invalid JSON');
        $this->assertSame([], $this->container['db']->table('footfall_events')->findAll());
        $drops = $this->container['db']->table('footfall_drops')->findAll();
        $this->assertCount(1, $drops);
        $this->assertSame('body', $drops[0]['reason']);
    }

    public function testControllerPassesAnEmptyOriginOnlyWhenPresent(): void
    {
        $response = $this->createPartialMock(Response::class, ['send']);
        $response->expects($this->exactly(2))->method('send');
        $this->container['response'] = $response;
        $server = $_SERVER;
        $origins = [];
        $ingest = $this->createMock(Ingest::class);
        $ingest->expects($this->exactly(2))->method('record')->willReturnCallback(
            static function (string $body, array $headers) use (&$origins): string {
                $origins[] = $headers['HTTP_ORIGIN'] ?? null;
                return 'domain';
            }
        );
        $this->container['footfallIngest'] = $ingest;
        $controller = new FootfallCollectController($this->container);
        try {
            // PHPUnit has already printed its banner in this CLI process.
            unset($_SERVER['HTTP_ORIGIN']);
            $this->pageRequest([], 'POST');
            @$controller->collect();
            $_SERVER['HTTP_ORIGIN'] = '';
            $this->pageRequest([], 'POST', server: ['HTTP_ORIGIN' => '']);
            @$controller->collect();
        } finally {
            $_SERVER = $server;
        }
        $this->assertSame([null, ''], $origins);
    }

    public function testHidesIngestFailure(): void
    {
        $ingest = $this->createMock(Ingest::class);
        $ingest->expects($this->once())->method('record')->willThrowException(new Error('Test failure'));
        $this->container['footfallIngest'] = $ingest;

        $this->assertResponse(204, 'POST', $this->validBody());
        $this->assertSame([], $this->container['db']->table('footfall_events')->findAll());
    }

    private function assertResponse(int $status, string $method, string $body): void
    {
        $this->assertSame(
            ['status' => $status, 'headers' => ['Cache-Control' => 'no-store']],
            $this->container['footfallCollector']->handle($method, $body, [
                'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/120.0',
                'HTTP_ORIGIN' => 'https://example.com',
            ], '198.51.100.42', self::NOW)
        );
    }

    private function validBody(): string
    {
        $project = $this->project();
        $site = $this->sites->create($project, 'Site', 'example.com', self::NOW);
        $id = $this->sites->find($project, $site)['public_id'];
        return json_encode(['s' => $id, 'h' => 'example.com', 'p' => '/pricing']);
    }
}
