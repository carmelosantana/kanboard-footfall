<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Geo\Sources;
use Kanboard\Plugin\Footfall\Model\Stats;
use Kanboard\Plugin\Footfall\Plugin;
use KanboardTests\units\Base;

/** Checks mcp-tools.json against the suite's MCP description rules. */
final class McpManifestTest extends Base
{
    public function testVersionAndHandlersMatchThePlugin(): void
    {
        $manifest = self::manifest();
        $plugin = json_decode((string) file_get_contents(__DIR__.'/../plugin.json'), true);
        $this->assertSame('Footfall', $manifest['plugin']);
        $this->assertSame($plugin['version'], $manifest['version']);
        $this->assertSame([], $manifest['errors']);

        $declared = array_merge(...array_map(
            static fn (array $tool): array => array_column($tool['actions'], 'handler'),
            $manifest['tools']
        ));
        $handlers = (new Plugin($this->container))->getMcpHandlers();
        $this->assertEqualsCanonicalizing($declared, array_keys($handlers));
        $this->assertContainsOnlyInstancesOf(\Closure::class, $handlers);
    }

    public function testToolTextFollowsTheDescriptionRules(): void
    {
        foreach (self::manifest()['tools'] as $tool) {
            $name = $tool['name'];
            $this->assertMatchesRegularExpression('/\Afootfall_[a-z_]+\z/', $name);
            $this->assertLessThanOrEqual(32, strlen($name), $name);
            $this->assertMatchesRegularExpression('/\AFootfall [a-z ]+\z/', $tool['title'], $name);
            $this->assertLessThanOrEqual(64, strlen($tool['title']), $name);

            $description = $tool['description'];
            $this->assertGreaterThanOrEqual(200, strlen($description), $name);
            $this->assertLessThanOrEqual(600, strlen($description), $name);
            $this->assertStringContainsString('Footfall', $description, $name);
            $this->assertStringNotContainsString('—', $description, $name);
            $sentences = preg_split('/(?<=\.) /', $description);
            $this->assertGreaterThanOrEqual(2, count($sentences), $name);
            $this->assertLessThanOrEqual(5, count($sentences), $name);
            $this->assertLessThan(250, strlen($sentences[0]), $name);
            $this->assertLessThanOrEqual(8, count($tool['actions']), $name);
            foreach ($tool['actions'] as $action) {
                $this->assertMatchesRegularExpression('/\b'.$action['name'].'/i', $description, $name.' '.$action['name']);
            }
            foreach ($tool['argumentSchemas'] ?? [] as $argument => $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), $name.' '.$argument);
            }
            $this->assertLessThan(5000, strlen(json_encode(self::publishedSchema($tool))), $name);
        }
    }

    public function testEveryArgumentHasASchemaAndEveryEnumMatchesTheCode(): void
    {
        $enums = [];
        foreach (self::manifest()['tools'] as $tool) {
            $schemas = $tool['argumentSchemas'] ?? [];
            $used = [];
            foreach ($tool['actions'] as $action) {
                $used = [...$used, ...$action['params']['required'], ...$action['params']['optional']];
            }
            $this->assertEqualsCanonicalizing(array_values(array_unique($used)), array_keys($schemas), $tool['name']);
            foreach ($schemas as $argument => $schema) {
                if (isset($schema['enum'])) {
                    $enums[$argument] = $schema['enum'];
                }
            }
        }
        $this->assertSame(Stats::RANGES, $enums['range']);
        $this->assertSame(Stats::DIMS, $enums['dimension']);
        $this->assertSame(Sources::IDS, $enums['source']);
    }

    public function testReadsWritesAndRemovalAreSeparateTools(): void
    {
        $tools = array_column(self::manifest()['tools'], null, 'name');
        $this->assertSame(
            ['footfall_stats', 'footfall_sites', 'footfall_site_removal', 'footfall_countries', 'footfall_countries_setup'],
            array_keys($tools)
        );
        $writes = ['createSite', 'updateSite', 'pauseSite', 'resumeSite', 'removeSite', 'chooseCountrySource', 'retryCountryInstall', 'continueCountryInstall'];
        foreach ($tools as $name => $tool) {
            $read = $tool['annotations']['readOnlyHint'];
            $this->assertSame($read, $tool['readTokens'] ?? false, $name);
            $this->assertSame($read ? [] : array_column($tool['actions'], 'handler'),
                array_values(array_intersect(array_column($tool['actions'], 'handler'), $writes)), $name);
            $country = str_starts_with($name, 'footfall_countries');
            $this->assertSame($country ? ['admin'] : ['full', 'admin'], $tool['profiles'], $name);
            $removal = $name === 'footfall_site_removal';
            $this->assertSame($removal, $tool['annotations']['destructiveHint'] ?? false, $name);
            $this->assertSame($removal ? 'site_id' : null, $tool['confirm'] ?? null, $name);
        }
        $this->assertSame(['site_id'], $tools['footfall_site_removal']['actions'][0]['params']['required']);
    }

    /** The schema with the text McpServer adds to it. */
    private static function publishedSchema(array $tool): array
    {
        $properties = ['action' => ['type' => 'string', 'enum' => array_column($tool['actions'], 'name'), 'description' => 'Action to run']];
        foreach ($tool['argumentSchemas'] ?? [] as $argument => $schema) {
            $uses = [];
            foreach ($tool['actions'] as $action) {
                foreach (['required', 'optional'] as $kind) {
                    if (in_array($argument, $action['params'][$kind], true)) {
                        $uses[] = $action['name'].' ('.$kind.')';
                    }
                }
            }
            $schema['description'] = trim(($schema['description'] ?? '').' Used by '.implode(', ', $uses).'.');
            $properties[$argument] = $schema;
        }
        if (isset($tool['confirm'])) {
            $properties['confirm'] = ['type' => 'string', 'description' => 'Repeat the value of '.$tool['confirm'].' to confirm.'];
        }
        return ['type' => 'object', 'properties' => $properties, 'required' => ['action'], 'additionalProperties' => false];
    }

    private static function manifest(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
