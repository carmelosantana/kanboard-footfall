<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;

/**
 * Personal read keys for the Umami-compatible API ("umami_…"). The token is shown once; only its SHA-256 is
 * stored, so a database leak gives no working key. A key reads what its owner may read, no more.
 */
final class Keys extends Base
{
    public const TABLE = 'footfall_keys';
    public const PER_USER = 10;
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    /** Last-used times are written at most this often, so reads do not turn into writes. */
    private const TOUCH_EVERY = 300;

    /** The new token, or '' when the name is empty or the user already has PER_USER keys. */
    public function create(int $userId, string $name, int $now): string
    {
        $name = trim(Normalize::stripControl($name));
        $name = mb_substr($name, 0, 80, 'UTF-8');
        if ($name === '' || $this->db->table(self::TABLE)->eq('user_id', $userId)->count() >= self::PER_USER) {
            return '';
        }
        $token = 'umami_';
        for ($i = 0; $i < 40; ++$i) {
            $token .= self::ALPHABET[random_int(0, 61)];
        }
        $saved = $this->db->table(self::TABLE)->insert([
            'user_id' => $userId,
            'name' => $name,
            'hash' => hash('sha256', $token),
            'hint' => 'umami_…'.substr($token, -4),
            'created_at' => $now,
            'used_at' => 0,
        ]);
        return $saved ? $token : '';
    }

    /** @return list<array{id:int, name:string, hint:string, created_at:int, used_at:int}> */
    public function forUser(int $userId): array
    {
        $rows = $this->db->table(self::TABLE)->columns('id', 'name', 'hint', 'created_at', 'used_at')
            ->eq('user_id', $userId)->asc('id')->findAll();
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'name' => $row['name'], 'hint' => $row['hint'],
            'created_at' => (int) $row['created_at'], 'used_at' => (int) $row['used_at'],
        ], $rows);
    }

    public function remove(int $userId, int $keyId): bool
    {
        $query = $this->db->table(self::TABLE)->eq('id', $keyId)->eq('user_id', $userId);
        return $query->exists() && $this->db->table(self::TABLE)->eq('id', $keyId)->eq('user_id', $userId)->remove();
    }

    /** The active user a token belongs to, or null. */
    public function userFor(string $token, int $now): ?int
    {
        if (!preg_match('/\Aumami_[A-Za-z0-9]{40}\z/', $token)) {
            return null;
        }
        $row = $this->db->table(self::TABLE)->columns('id', 'user_id', 'used_at')->eq('hash', hash('sha256', $token))->findOne();
        if ($row === null || !$this->userModel->isActive((int) $row['user_id'])) {
            return null;
        }
        if ((int) $row['used_at'] < $now - self::TOUCH_EVERY) {
            $this->db->table(self::TABLE)->eq('id', $row['id'])->update(['used_at' => $now]);
        }
        return (int) $row['user_id'];
    }
}
