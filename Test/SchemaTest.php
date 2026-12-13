<?php

namespace Kanboard\Plugin\Footfall\Test;

use KanboardTests\units\Base;

final class SchemaTest extends Base
{
    public function testMysqlSchemaUsesCollationsAvailableOnMysqlAndMariaDb(): void
    {
        $schema = (string) file_get_contents(__DIR__.'/../Schema/Mysql.php');
        $this->assertStringNotContainsString('nopad', strtolower($schema));
    }

    public function testCountryColumnPreservesEmptyStrings(): void
    {
        foreach (['Sqlite', 'Mysql', 'Postgres'] as $driver) {
            $schema = (string) file_get_contents(__DIR__.'/../Schema/'.$driver.'.php');
            $this->assertMatchesRegularExpression(
                "/^\s*country\s+VARCHAR\(2\)\s+NOT NULL DEFAULT '',/mi",
                $schema,
                $driver.' must store an unknown country as an empty string.'
            );
        }
    }
}
