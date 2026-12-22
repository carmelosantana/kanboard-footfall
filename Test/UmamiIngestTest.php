<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Umami;
use PDO;
use PDOStatement;

final class UmamiIngestTest extends FootfallTestCase
{
    private const NOW = 1797116400;
    private const IP = '198.51.100.42';
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36';

    private Umami $umami;
    private int $projectId;
    private int $siteId;
    private string $uuid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->umami = $this->container['footfallUmami'];
        $this->projectId = $this->project();
        $this->siteId = $this->sites->create($this->projectId, 'Shop', 'shop.test', self::NOW);
        $this->uuid = $this->sites->find($this->projectId, $this->siteId)['uuid'];
    }

    public function testPreflightAnswersWithCorsHeaders(): void
    {
        $response = $this->umami->handle('OPTIONS', '/api/send', [], '', [], self::IP, self::NOW);
        $this->assertSame(204, $response['status']);
        $this->assertSame('*', $response['headers']['Access-Control-Allow-Origin']);
        $this->assertStringContainsString('x-umami-cache', $response['headers']['Access-Control-Allow-Headers']);
        $this->assertSame('86400', $response['headers']['Access-Control-Max-Age']);
        $this->assertSame('', $response['body']);
    }

    public function testSendStoresAStrippedPageView(): void
    {
        $response = $this->send([
            'url' => 'https://shop.test/pricing?utm_source=google&utm_medium=cpc&gclid=SECRET&token=abc#plans',
            'referrer' => 'https://www.google.com/search?q=private',
            'screen' => '1280x800',
            'language' => 'en-US',
            'title' => 'Pricing for Jane',
            'tag' => 'variant-b',
        ]);
        $this->assertSame(200, $response['status']);
        $this->assertSame('application/json', $response['headers']['Content-Type']);
        $reply = json_decode($response['body'], true);
        $this->assertSame(['cache', 'sessionId', 'visitId'], array_keys($reply));
        $this->assertMatchesRegularExpression('/\A[0-9a-f-]{36}\z/', $reply['sessionId']);
        $this->assertArrayNotHasKey('disabled', $reply);
        $this->assertNotSame($reply, json_decode($this->send([])['body'], true), 'Every reply is fresh, so it can never link hits.');

        $row = $this->events()[0];
        $this->assertSame('/pricing', $row['path']);
        $this->assertSame('google.com', $row['source']);
        $this->assertSame('google', $row['utm_source']);
        $this->assertSame('Paid search', $row['channel']);
        $this->assertSame('1024-1439', $row['screen']);
        $this->assertSame('en', $row['lang']);
        $this->assertSame('variant-b', $row['tag']);
        $this->assertSame('', $row['title']);
        $this->assertSame('Windows', $row['os']);
        $encoded = json_encode($this->container['db']->table('footfall_events')->findAll());
        foreach (['SECRET', 'token', 'private', 'plans', 'Jane'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $encoded);
        }
    }

    public function testEventsKeepTheirDataAndOtherTypesAreAcceptedAndDiscarded(): void
    {
        $this->assertSame(200, $this->send(['url' => '/', 'name' => 'signup', 'data' => ['plan' => 'pro']])['status']);
        $this->assertSame('signup', $this->events()[0]['name']);
        $this->assertSame('pro', $this->container['db']->table('footfall_props')->findOneColumn('pvalue'));

        foreach (['identify', 'salt', 'error', 'some-future-type'] as $type) {
            $response = $this->send(['id' => 'user-42', 'data' => ['email' => 'jane@example.com']], $type);
            $this->assertSame(200, $response['status'], $type);
            $this->assertArrayHasKey('cache', json_decode($response['body'], true));
        }
        $this->assertCount(1, $this->events());
        $this->assertStringNotContainsString('user-42', (string) json_encode($this->container['db']->table('footfall_props')->findAll()));
    }

    public function testPerformanceBecomesWebVitalsForAKnownVisit(): void
    {
        $this->send(['url' => '/pricing']);
        $this->assertSame(200, $this->send(['url' => '/pricing', 'lcp' => 2140.5, 'inp' => 240, 'cls' => 0.07, 'fcp' => 'x', 'ttfb' => -1], 'performance')['status']);
        $vitals = $this->container['db']->table('footfall_vitals')->asc('metric')->findAll();
        $this->assertSame(['cls', 'inp', 'lcp'], array_column($vitals, 'metric'));
        $this->assertSame('/pricing', $vitals[0]['path']);
    }

    public function testPerformanceObeysPrivacySignalsDomainExclusionsAndTheRateLimit(): void
    {
        $this->send(['url' => '/pricing']);
        $perf = ['url' => '/pricing', 'lcp' => 900];
        foreach ([['HTTP_DNT' => '1'], ['HTTP_SEC_GPC' => '1'], ['HTTP_ORIGIN' => 'https://evil.test']] as $headers) {
            $this->assertSame(200, $this->send($perf, 'performance', null, $headers)['status']);
        }
        $this->send(['hostname' => 'evil.test'] + $perf, 'performance');
        $this->assertTrue($this->sites->updateOptions($this->projectId, $this->siteId, ['exclude' => '/pricing']));
        $this->send($perf, 'performance');
        $vitals = fn (): int => $this->container['db']->table('footfall_vitals')->count();
        $this->assertSame(0, $vitals());
        foreach (range(1, 70) as $i) {
            $this->send(['url' => '/ok'] + $perf, 'performance');
        }
        $this->assertSame(60, $vitals());
    }

    public function testRefusalsUseUmamiShapes(): void
    {
        $this->assertSame(400, $this->umami->handle('POST', '/api/send', [], '{not json', $this->server(), self::IP, self::NOW)['status']);
        $unknown = $this->send([], 'event', '00000000-0000-4000-8000-000000000000');
        $this->assertSame(400, $unknown['status']);
        $this->assertSame('{"message":"Website not found."}', $unknown['body']);
        $this->assertSame(0, $this->container['db']->table('footfall_drops')->count(), 'An unknown site never causes a write.');

        $bot = $this->send([], 'event', null, ['HTTP_USER_AGENT' => 'Googlebot/2.1']);
        $this->assertSame(200, $bot['status']);
        $this->assertSame('{"beep":"boop"}', $bot['body']);

        $dnt = $this->send([], 'event', null, ['HTTP_SEC_GPC' => '1']);
        $this->assertSame(200, $dnt['status'], 'A privacy drop looks like success, so it reveals nothing.');
        $this->assertSame([], $this->events());

        $this->assertSame(413, $this->umami->handle('POST', '/api/send', [], str_repeat(' ', 16385), $this->server(), self::IP, self::NOW)['status']);
        $this->assertSame(405, $this->umami->handle('GET', '/api/send', [], '', $this->server(), self::IP, self::NOW)['status']);
    }

    public function testBatchRunsEachBodyAndReportsLikeUmami(): void
    {
        $items = [
            ['type' => 'event', 'payload' => ['website' => $this->uuid, 'hostname' => 'shop.test', 'url' => '/a']],
            ['type' => 'event', 'payload' => ['website' => $this->uuid, 'hostname' => 'shop.test', 'url' => '/b', 'name' => 'tap']],
            ['type' => 'event', 'payload' => ['website' => 'nope']],
        ];
        $response = $this->umami->handle('POST', '/api/batch', [], (string) json_encode($items), $this->server(), self::IP, self::NOW);
        $this->assertSame(200, $response['status']);
        $reply = json_decode($response['body'], true);
        $this->assertSame([3, 2, 1], [$reply['size'], $reply['processed'], $reply['errors']]);
        $this->assertSame(2, $reply['details'][0]['index']);
        $this->assertCount(2, $this->events());

        $tooMany = array_fill(0, 101, $items[0]);
        $this->assertSame(400, $this->umami->handle('POST', '/api/batch', [], (string) json_encode($tooMany), $this->server(), self::IP, self::NOW)['status']);
    }

    public function testBatchSharesReadsAndOnlyKeepsVitalsAfterTheFirstView(): void
    {
        $payload = ['website' => $this->uuid, 'hostname' => 'shop.test', 'url' => '/pricing'];
        $view = ['type' => 'event', 'payload' => $payload];
        $vitals = ['type' => 'performance', 'payload' => $payload + ['lcp' => 250]];
        $items = [$vitals, $view, $vitals, $view, $vitals];
        $db = $this->container['db'];
        $pdo = $db->getConnection();
        $previous = $pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS);
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [IngestStatementSpy::class]);
        try {
            IngestStatementSpy::$reads = [];
            $this->umami->handle('POST', '/api/batch', [], (string) json_encode($items), $this->server(), self::IP, self::NOW);
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, $previous);
        }

        $this->assertCount(2, $this->events());
        $this->assertSame(2, $db->table('footfall_vitals')->count());
        $this->assertSame(2, IngestStatementSpy::$reads['events'], 'One site rate check and one visitor window.');
        foreach (['sites', 'salts', 'state'] as $table) {
            $this->assertSame(1, IngestStatementSpy::$reads[$table], $table);
        }
    }

    public function testUmamiRecorderIsToldReplayIsOff(): void
    {
        $config = $this->umami->handle('GET', '/api/websites/'.$this->uuid.'/recorder', [], '', [], self::IP, self::NOW);
        $this->assertSame(200, $config['status']);
        $this->assertSame(['enabled' => false], json_decode($config['body'], true));
        $this->assertSame(403, $this->umami->handle('POST', '/api/record', [], '[]', $this->server(), self::IP, self::NOW)['status']);
        $this->assertSame(404, $this->umami->handle('GET', '/api/nothing-here', [], '', [], self::IP, self::NOW)['status']);
    }

    private function send(array $payload, string $type = 'event', ?string $website = null, array $headers = []): array
    {
        $body = json_encode(['type' => $type, 'payload' => $payload + ['website' => $website ?? $this->uuid, 'hostname' => 'shop.test', 'url' => '/']]);
        return $this->umami->handle('POST', '/api/send', [], (string) $body, $this->server($headers), self::IP, self::NOW);
    }

    private function server(array $headers = []): array
    {
        return $headers + ['HTTP_USER_AGENT' => self::UA, 'HTTP_ORIGIN' => 'https://shop.test', 'CONTENT_TYPE' => 'application/json'];
    }

    private function events(): array
    {
        return $this->container['db']->table('footfall_events')->orderBy('id')->findAll();
    }
}

final class IngestStatementSpy extends PDOStatement
{
    public static array $reads = [];

    public function execute(?array $params = null): bool
    {
        if (preg_match('/^SELECT .*?footfall_(\w+)/is', $this->queryString, $match)) {
            self::$reads[$match[1]] = (self::$reads[$match[1]] ?? 0) + 1;
        }
        return parent::execute($params);
    }
}
