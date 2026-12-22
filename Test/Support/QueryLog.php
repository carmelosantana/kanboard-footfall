<?php

namespace Kanboard\Plugin\Footfall\Test\Support;

use PDO;
use PDOStatement;

/** Records the statements a read executes, with their bound values, so tests can pin what a page costs. */
final class QueryLog extends PDOStatement
{
    /** @var list<array{string, list<mixed>}> */
    private static array $queries = [];
    private array $bound = [];

    protected function __construct()
    {
    }

    /** @return list<array{string, list<mixed>}> [sql, values] of every statement $read executed */
    public static function record(PDO $pdo, callable $read): array
    {
        self::$queries = [];
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [self::class]);
        try {
            $read();
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        return self::$queries;
    }

    /** @return list<array{string, list<mixed>}> the recorded statements that read $table */
    public static function on(array $queries, string $table): array
    {
        return array_values(array_filter($queries, static fn (array $query): bool => str_contains($query[0], $table)));
    }

    /** @return list<string> statements that ran more than once with the same values */
    public static function repeats(array $queries): array
    {
        $seen = $repeats = [];
        foreach ($queries as [$sql, $values]) {
            $key = $sql."\n".json_encode($values);
            if (isset($seen[$key])) {
                $repeats[] = preg_replace('/\s+/', ' ', $sql);
            }
            $seen[$key] = true;
        }
        return $repeats;
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bound[$param] = $value;
        return parent::bindValue($param, $value, $type);
    }

    public function execute(?array $params = null): bool
    {
        self::$queries[] = [$this->queryString, array_values($params ?? $this->bound)];
        return parent::execute($params);
    }
}
