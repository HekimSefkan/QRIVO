<?php

declare(strict_types=1);

namespace QRIVO\Infrastructure\Repository;

/**
 * User repository.
 *
 * Provides data access for the `users` and `user_roles` tables.
 * Implements ONLY query methods — no business logic.
 *
 * Security:
 * - findByEmail() returns the full row INCLUDING password_hash.
 *   The caller (AuthService) verifies the hash then discards the raw value.
 * - Never log or expose password_hash outside the verification step.
 */
final class UserRepository extends BaseRepository
{
    /**
     * Find a user by email address (for login).
     * Returns null if not found OR if soft-deleted.
     *
     * @return array<string, mixed>|null
     */
    public function findByEmail(string $email): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM `users` WHERE `email` = :email AND `deleted_at` IS NULL LIMIT 1',
            ['email' => $email]
        );
    }

    /**
     * Find a user by UUID (safe external identifier).
     *
     * @return array<string, mixed>|null
     */
    public function findByUuid(string $uuid): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM `users` WHERE `uuid` = :uuid AND `deleted_at` IS NULL LIMIT 1',
            ['uuid' => $uuid]
        );
    }

    /**
     * Find a user by internal ID.
     *
     * @return array<string, mixed>|null
     */
    public function findUserById(int|string $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM `users` WHERE `id` = :id AND `deleted_at` IS NULL LIMIT 1',
            ['id' => $id]
        );
    }

    /**
     * Get role names assigned to a user.
     *
     * @return string[]
     */
    public function getRoleNames(int $userId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT r.`name`
               FROM `roles` r
               JOIN `user_roles` ur ON ur.`role_id` = r.`id`
              WHERE ur.`user_id` = :user_id',
            ['user_id' => $userId]
        );

        return array_column($rows, 'name');
    }

    /**
     * Names for a set of user ids, for display beside log rows. Deleted accounts
     * are included on purpose: an audit trail must still say who acted. Only
     * display columns are selected, never the password hash.
     *
     * @param list<int> $userIds
     * @return array<int, array{name: string, email: string}>
     */
    public function displayNames(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        [$in, $bindings] = $this->idList($userIds);

        $out = [];
        foreach ($this->db->fetchAll(
            "SELECT `id`, `first_name`, `last_name`, `email` FROM `users` WHERE `id` IN ({$in})",
            $bindings,
        ) as $row) {
            $out[(int) $row['id']] = [
                'name'  => trim($row['first_name'] . ' ' . $row['last_name']),
                'email' => (string) $row['email'],
            ];
        }

        return $out;
    }

    /**
     * Names for a set of `students.id` values, deleted students included.
     *
     * @param list<int> $studentIds
     * @return array<int, array{name: string, student_number: string}>
     */
    public function studentDisplayNames(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }
        [$in, $bindings] = $this->idList($studentIds);

        $out = [];
        foreach ($this->db->fetchAll(
            "SELECT s.`id`, s.`student_number`, u.`first_name`, u.`last_name`
               FROM `students` s
               JOIN `users` u ON u.`id` = s.`user_id`
              WHERE s.`id` IN ({$in})",
            $bindings,
        ) as $row) {
            $out[(int) $row['id']] = [
                'name'           => trim($row['first_name'] . ' ' . $row['last_name']),
                'student_number' => (string) $row['student_number'],
            ];
        }

        return $out;
    }

    /**
     * @param list<int> $ids
     * @return array{0: string, 1: array<string, int>}
     */
    private function idList(array $ids): array
    {
        $bindings = [];
        foreach (array_values(array_unique($ids)) as $i => $id) {
            $bindings["id{$i}"] = $id;
        }

        return [':' . implode(', :', array_keys($bindings)), $bindings];
    }
}
