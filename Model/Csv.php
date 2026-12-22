<?php

namespace Kanboard\Plugin\Footfall\Model;

/** CSV for spreadsheets. Labels come from visitors, so text a spreadsheet would run as a formula gets a leading quote. */
final class Csv
{
    public static function build(array $header, array $rows): string
    {
        $out = self::line($header);
        foreach ($rows as $row) {
            $out .= self::line($row);
        }
        return $out;
    }

    private static function line(array $cells): string
    {
        return implode(',', array_map(static function (mixed $cell): string {
            if (is_int($cell) || is_float($cell)) {
                return (string) $cell;
            }
            $cell = (string) $cell;
            if ($cell !== '' && strpbrk($cell[0], "=+-@\t\r") !== false) {
                $cell = "'".$cell;
            }
            return strpbrk($cell, ",\"\r\n") === false ? $cell : '"'.str_replace('"', '""', $cell).'"';
        }, array_values($cells)))."\r\n";
    }
}
