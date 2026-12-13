<?php

namespace Kanboard\Plugin\Footfall\Test;

use Kanboard\Plugin\Footfall\Model\Geo\MmdbReader;
use Kanboard\Plugin\Footfall\Test\Support\MmdbBuilder;
use RuntimeException;

require_once __DIR__.'/Support/MmdbBuilder.php';

final class MmdbReaderTest extends FootfallTestCase
{
    public function testRecordWidthsAndAddressFamilies(): void
    {
        $file = $this->geoFixtureDir().'/test.mmdb';
        foreach ([24, 28, 32] as $recordSize) {
            foreach ([4, 6] as $ipVersion) {
                $networks = ['8.8.8.0/24' => 'US', '1.1.1.0/24' => 'AU'];
                if ($ipVersion === 6) {
                    $networks['2001:db8::/32'] = 'DE';
                }
                $epoch = 4294967297;
                MmdbBuilder::write($file, $networks, $ipVersion, $recordSize, $epoch);
                $reader = new MmdbReader($file);
                try {
                    $metadata = $reader->metadata();
                    $this->assertSame('Test-Country', $metadata['database_type']);
                    $this->assertSame($epoch, $metadata['build_epoch']);
                    $this->assertSame($ipVersion, $metadata['ip_version']);
                    $this->assertSame($recordSize, $metadata['record_size']);
                    $this->assertSame($ipVersion === 6 ? 168 : 43, $metadata['node_count']);
                    $this->assertSame('US', $reader->country('8.8.8.255'));
                    $this->assertSame('AU', $reader->country('1.1.1.2'));
                    $this->assertSame($ipVersion === 6 ? 'DE' : '', $reader->country('2001:db8::17'));
                    $this->assertSame('', $reader->country('2001:db9::17'));
                    $this->assertSame('', $reader->country('8.8.9.0'));
                    $this->assertSame('', $reader->country('not-an-ip'));
                    $this->assertSame('', $reader->country("8.8.8.8\0"));
                } finally {
                    $reader->close();
                }
            }
        }
    }

    public function testSharedDataRecord(): void
    {
        $file = $this->geoFixtureDir().'/shared.mmdb';
        MmdbBuilder::write($file, ['8.8.8.0/24' => 'US', '1.1.1.0/24' => 'US'], shareRecords: true);
        $reader = new MmdbReader($file);
        $this->assertSame('US', $reader->country('8.8.8.8'));
        $this->assertSame('US', $reader->country('1.1.1.1'));
        $reader->close();
        $reader->close();
    }

    public function testCountryFallbacks(): void
    {
        $file = $this->geoFixtureDir().'/fallback.mmdb';
        foreach ([
            'AU' => MmdbBuilder::map([
                'registered_country' => MmdbBuilder::map(['iso_code' => MmdbBuilder::string('AU')]),
                'country_code' => MmdbBuilder::string('US'),
            ]),
            'US' => MmdbBuilder::map(['country_code' => MmdbBuilder::string('US')]),
            'DE' => MmdbBuilder::map([
                'country' => MmdbBuilder::map(['iso_code' => MmdbBuilder::string('DE')]),
                'registered_country' => MmdbBuilder::map(['iso_code' => MmdbBuilder::string('AU')]),
            ]),
        ] as $code => $data) {
            file_put_contents($file, $this->database($data));
            $reader = new MmdbReader($file);
            $this->assertSame($code, $reader->country('8.8.8.8'));
            $reader->close();
        }
    }

    public function testDbIpRecordWithSharedNamesAndKeys(): void
    {
        $file = $this->geoFixtureDir().'/dbip.mmdb';
        $languages = ['en', 'de', 'es', 'fr', 'ja', 'pt-BR', 'ru', 'zh-CN', 'it', 'ko'];
        MmdbBuilder::write($file, ['8.8.8.0/24' => [
            'continent' => [
                'code' => 'NA',
                'geoname_id' => 6255149,
                'names' => array_fill_keys($languages, 'North America'),
            ],
            'country' => [
                'geoname_id' => 6252001,
                'is_in_european_union' => false,
                'iso_code' => 'US',
                'names' => array_fill_keys($languages, 'United States'),
            ],
        ]], type: 'DBIP-Country-Lite', shareRecords: true);
        $reader = new MmdbReader($file);
        $this->assertSame('US', $reader->country('8.8.8.8'));
    }

    public function testCountryCodeVariants(): void
    {
        $file = $this->geoFixtureDir().'/variants.mmdb';
        foreach ([
            ['US', ['country' => ['iso_code' => 'US'], 'country_code' => 'US']],
            ['DE', ['registered_country' => ['iso_code' => 'DE']]],
            ['AU', ['country_code' => 'AU']],
            ['US', ['country' => ['iso_code' => 'us']]],
            ['', ['country' => ['iso_code' => 'USA']]],
            ['AU', ['country' => ['iso_code' => false], 'country_code' => 'au']],
        ] as [$expected, $data]) {
            MmdbBuilder::write($file, ['8.8.8.0/24' => $data], type: 'Country (compat=GeoLite2-Country)');
            $reader = new MmdbReader($file);
            $this->assertSame($expected, $reader->country('8.8.8.8'));
            $reader->close();
        }
    }

    public function testSkipsUnselectedPointerTargets(): void
    {
        $file = $this->geoFixtureDir().'/ignored-pointer.mmdb';
        // The unrelated pointers lead back to their enclosing map.
        file_put_contents($file, $this->database(MmdbBuilder::map([
            'continent' => MmdbBuilder::pointer(0),
            'country' => MmdbBuilder::map([
                'iso_code' => MmdbBuilder::string('US'),
                'names' => MmdbBuilder::pointer(0),
            ]),
            'country_code' => MmdbBuilder::string('AU'),
        ])));
        $reader = new MmdbReader($file);
        $this->assertSame('US', $reader->country('8.8.8.8'));
    }

    public function testSkipsLargeKeysWithoutAllocatingTheirBytes(): void
    {
        $file = $this->geoFixtureDir().'/long-key.mmdb';
        MmdbBuilder::write($file, ['8.8.8.0/24' => [
            str_repeat('k', 1024 * 1024) => 'unused',
            'country' => ['iso_code' => 'US'],
        ]]);
        $reader = new MmdbReader($file);
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();
        $country = $reader->country('8.8.8.8');
        $this->assertLessThan(512 * 1024, memory_get_peak_usage() - $before);
        $this->assertSame('US', $country);
    }

    public function testRejectsLargeCountryStrings(): void
    {
        $file = $this->geoFixtureDir().'/long-country.mmdb';
        MmdbBuilder::write($file, ['8.8.8.0/24' => str_repeat('U', 1024 * 1024)]);
        $reader = new MmdbReader($file);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MaxMind DB string limit exceeded');
        $reader->country('8.8.8.8');
    }

    public function testRejectsLargeDatabaseTypes(): void
    {
        $file = $this->geoFixtureDir().'/long-type.mmdb';
        foreach ([65, 1024 * 1024] as $size) {
            MmdbBuilder::write($file, ['8.8.8.0/24' => 'US'], type: str_repeat('C', $size));
            try {
                new MmdbReader($file);
                $this->fail('Accepted a database type of '.$size.' bytes');
            } catch (RuntimeException $exception) {
                // Metadata larger than the format's search window is rejected at the marker.
                $this->assertStringContainsString($size === 65 ? 'string limit' : 'metadata marker', $exception->getMessage());
            }
        }
    }

    public function testLookupHasAByteBudgetEvenForShortKeys(): void
    {
        $file = $this->geoFixtureDir().'/byte-budget.mmdb';
        $entries = [];
        for ($index = 0; $index < 57; ++$index) {
            $entries[str_pad((string) $index, 64, 'k')] = '';
        }
        $entries['country'] = ['iso_code' => 'US'];
        MmdbBuilder::write($file, ['8.8.8.0/24' => $entries]);
        $reader = new MmdbReader($file);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MaxMind DB byte limit exceeded');
        $reader->country('8.8.8.8');
    }

    public function testSkipsUnselectedMetadataValues(): void
    {
        $file = $this->geoFixtureDir().'/metadata.mmdb';
        $metadata = MmdbBuilder::metadata(1, 24, 4, MmdbBuilder::epoch(1));
        $metadata = "\xE7".substr($metadata, 1)
            .MmdbBuilder::string('description').MmdbBuilder::string(str_repeat('d', 8192))
            .MmdbBuilder::string('languages')."\x01\x04".MmdbBuilder::string(str_repeat('l', 8192));
        file_put_contents($file, $this->database(MmdbBuilder::country('US'), $metadata));
        $this->assertSame('Test-Country', (new MmdbReader($file))->metadata()['database_type']);
    }

    public function testRejectsExtendedTypeBelowEight(): void
    {
        $file = $this->geoFixtureDir().'/invalid-type.mmdb';
        $data = "\x01\x00".substr(MmdbBuilder::country('US'), 1);
        file_put_contents($file, $this->database($data));
        $reader = new MmdbReader($file);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid MaxMind DB extended type');
        $reader->country('8.8.8.8');
    }

    public function testRejectsRecordWithSixHundredKeysWithinBudget(): void
    {
        $file = $this->geoFixtureDir().'/value-budget.mmdb';
        $data = ['country' => ['iso_code' => 'US']];
        for ($index = 1; $index < 600; ++$index) {
            $data['key'.$index] = false;
        }
        MmdbBuilder::write($file, ['8.8.8.0/24' => $data]);
        $reader = new MmdbReader($file);
        $start = hrtime(true);
        try {
            $reader->country('8.8.8.8');
            $this->fail('Accepted a record with 600 keys');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('value', $exception->getMessage());
            $this->assertLessThan(2_000_000_000, hrtime(true) - $start);
        }
    }

    public function testHostileFilesFailWithinBudget(): void
    {
        $file = $this->geoFixtureDir().'/hostile.mmdb';
        $nested = MmdbBuilder::country('US');
        for ($depth = 0; $depth < 20; ++$depth) {
            $nested = MmdbBuilder::map(['nested' => $nested]);
        }
        $metadata = MmdbBuilder::metadata(1, 24, 4, MmdbBuilder::epoch(1764547200));
        $country = MmdbBuilder::country('US');
        $cases = [
            'truncated' => substr($this->database($country), 0, -10),
            'no marker' => str_replace(MmdbBuilder::MARKER, '', $this->database($country)),
            'old marker' => $this->database($country).str_repeat("\0", 128 * 1024),
            'bad record size' => $this->database($country, MmdbBuilder::metadata(1, 26, 4, MmdbBuilder::epoch(1))),
            'bad IP version' => $this->database($country, MmdbBuilder::metadata(1, 24, 5, MmdbBuilder::epoch(1))),
            'tree too large' => $this->database($country, MmdbBuilder::metadata(1000, 24, 4, MmdbBuilder::epoch(1))),
            'pointer past file end' => $this->database(MmdbBuilder::pointer(2048)),
            'tree record inside separator' => $this->database($country, record: 2),
            'cyclic pointer' => $this->database(MmdbBuilder::pointer(0)),
            'huge map' => $this->database("\xFF\xFF\xFF\xFF".str_repeat("\0", 1900)),
            'deep nesting' => $this->database($nested),
            'more than 512 skipped values' => $this->database(MmdbBuilder::map(array_fill_keys(
                ['one', 'two', 'three'],
                "\x1D\x04\x97".str_repeat("\x00\x07", 180)
            ))),
            'string epoch' => $this->database($country, MmdbBuilder::metadata(1, 24, 4, MmdbBuilder::string('1764547200'))),
            'uint64 overflow' => $this->database($country, MmdbBuilder::metadata(1, 24, 4, "\x08\x02\x80".str_repeat("\0", 7))),
            'duplicate metadata key' => $this->database($country, "\xE6".substr($metadata, 1).MmdbBuilder::string('build_epoch').MmdbBuilder::epoch(1)),
        ];
        foreach ($cases as $label => $contents) {
            file_put_contents($file, $contents);
            $start = hrtime(true);
            $reader = null;
            try {
                $reader = new MmdbReader($file);
                $reader->country('8.8.8.8');
                $this->fail('Accepted '.$label);
            } catch (RuntimeException $exception) {
                $this->assertLessThan(2_000_000_000, hrtime(true) - $start, $label);
            } finally {
                $reader?->close();
            }
        }
    }

    public function testRejectsDataPointerIntoMetadata(): void
    {
        $file = $this->geoFixtureDir().'/pointer.mmdb';
        // Keep the target decodable and the metadata valid so this checks the section boundary.
        $metadata = MmdbBuilder::metadata(1, 24, 4, MmdbBuilder::epoch(1));
        file_put_contents($file, $this->database(
            MmdbBuilder::pointer(5 + strlen(MmdbBuilder::MARKER) + strlen($metadata) + 6),
            "\xE6".substr($metadata, 1).MmdbBuilder::string('extra').MmdbBuilder::country('US')
        ));
        $reader = new MmdbReader($file);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MaxMind DB pointer is outside its section');
        $reader->country('8.8.8.8');
    }

    private function database(string $data, ?string $metadata = null, int $record = 17): string
    {
        return MmdbBuilder::node($record, 1, 24).str_repeat("\0", 16).$data.MmdbBuilder::MARKER
            .($metadata ?? MmdbBuilder::metadata(1, 24, 4, MmdbBuilder::epoch(1764547200)));
    }
}
