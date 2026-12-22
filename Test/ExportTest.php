<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Footfall\Controller\FootfallController;
use Kanboard\Plugin\Footfall\Model\Csv;

final class ExportTest extends FootfallTestCase
{
    public function testCellsThatASpreadsheetWouldRunAreDefused(): void
    {
        $this->assertSame("label,n\r\n'=1+1,1\r\n'@SUM(A1),2\r\n\"a,b\",3\r\n/ok,4\r\n'-2,5\r\n", Csv::build(['label', 'n'], [
            ['=1+1', 1], ['@SUM(A1)', 2], ['a,b', 3], ['/ok', 4], ['-2', 5],
        ]));
    }

    public function testProjectViewersDownloadTheSeriesOrOneDimension(): void
    {
        $project = $this->project();
        $site = $this->sites->create($project, 'My Shop!', 'shop.example', time());
        $this->member($project, $this->login('viewer'), Role::PROJECT_VIEWER);
        $now = time();
        $this->pageView($site, $now - 60);
        $this->assertTrue($this->container['db']->table('footfall_events')->insert([
            'site_id' => $site, 'ts' => $now - 30, 'day' => (int) gmdate('Ymd', $now - 30), 'visitor' => str_repeat('b', 32), 'visit' => str_repeat('b', 16),
            'kind' => 0, 'path' => '/x', 'name' => '', 'source' => '=cmd|evil', 'device' => 'desktop', 'browser' => 'Firefox', 'country' => '',
        ]));

        [$body, $headers] = $this->export(['project_id' => $project, 'site_id' => $site, 'range' => '7d']);
        $lines = explode("\r\n", trim($body));
        $this->assertSame('date,visitors,visits,views', $lines[0]);
        $this->assertCount(8, $lines, 'A header and seven days.');
        $this->assertSame(gmdate('Y-m-d').',2,2,2', $lines[7]);
        $this->assertStringContainsString('text/csv', $headers['Content-Type']);
        $this->assertMatchesRegularExpression('~attachment; filename="?my-shop-7d-\d{4}-\d{2}-\d{2}\.csv~', $headers['Content-Disposition']);

        $html = '';
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(function (string $out) use (&$html): void {
            $html = $out;
        });
        $this->container['response'] = $response;
        $this->pageRequest(['project_id' => $project, 'site_id' => $site, 'range' => '7d', 'view' => 'acquisition'], 'GET', [], false);
        (new FootfallController($this->container))->show();
        $this->assertMatchesRegularExpression('~href="[^"]*action=export[^"]*range=7d[^"]*"[^>]*>CSV<~', $html, 'The chart offers its series.');
        $this->assertMatchesRegularExpression('~href="[^"]*action=export[^"]*dim=source[^"]*"[^>]*>CSV<~', $html, 'A card offers its dimension.');

        [$body] = $this->export(['project_id' => $project, 'site_id' => $site, 'range' => '7d', 'dim' => 'source']);
        $this->assertSame("source,visitors,visits,views\r\n(direct),1,1,1\r\n'=cmd|evil,1,1,1\r\n", $body);
    }

    /** @return array{string, array<string, string>} */
    private function export(array $query): array
    {
        $body = '';
        $headers = [];
        $response = $this->createMock(Response::class);
        $response->method('withHeader')->willReturnCallback(function (string $name, string $value) use (&$headers, $response): Response {
            $headers[$name] = $value;
            return $response;
        });
        $response->method('withContentType')->willReturnCallback(function (string $value) use (&$headers, $response): Response {
            $headers['Content-Type'] = $value;
            return $response;
        });
        $response->method('withFileDownload')->willReturnCallback(function (string $name) use (&$headers, $response): Response {
            $headers['Content-Disposition'] = 'attachment; filename="'.$name.'"';
            return $response;
        });
        $response->method('withBody')->willReturnCallback(function (string $out) use (&$body, $response): Response {
            $body = $out;
            return $response;
        });
        $this->container['response'] = $response;
        $this->pageRequest($query, 'GET', [], false);
        (new FootfallController($this->container))->export();
        return [$body, $headers];
    }
}
