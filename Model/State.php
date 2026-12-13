<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;

final class State extends Base
{
    private const TABLE = 'footfall_state';

    public function get(string $name, string $default = ''): string
    {
        $value = $this->storedValue($name);
        return $value === false ? $default : $value;
    }

    public function set(string $name, string $value): bool
    {
        if ($this->storedValue($name) === false && $this->insert($name, $value)) {
            return true;
        }

        return $this->db->table(self::TABLE)->eq('name', $name)->update(['value' => $value]);
    }

    public function compareAndSet(string $name, string $expected, string $value, string $missing = ''): bool
    {
        $update = $this->db->getConnection()->prepare('UPDATE footfall_state SET value = ? WHERE name = ? AND value = ?');
        $update->execute([$value, $name, $expected]);
        if ($update->rowCount() > 0) {
            return true;
        }
        if ($expected !== $missing && $expected !== $value) {
            return false;
        }

        $stored = $this->storedValue($name);
        // MariaDB reports zero changed rows when the assignment leaves the value alone.
        if ($expected === $value && $stored === $expected) {
            return true;
        }

        return $expected === $missing && $stored === false && $this->insert($name, $value);
    }

    private function storedValue(string $name): string|false
    {
        return $this->db->table(self::TABLE)->eq('name', $name)->findOneColumn('value');
    }

    private function insert(string $name, string $value): bool
    {
        return $this->db->table(self::TABLE)->insert(['name' => $name, 'value' => $value]);
    }
}
