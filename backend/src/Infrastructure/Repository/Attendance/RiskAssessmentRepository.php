<?php

declare(strict_types=1);

namespace QRIVO\Infrastructure\Repository\Attendance;

use QRIVO\Infrastructure\Repository\BaseRepository;

/**
 * `risk_assessments`: append-only writes, one row per attendance attempt, inside
 * the verification transaction (CONSTRAINTS.md §6); plus the admin read side.
 */
final class RiskAssessmentRepository extends BaseRepository
{
    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $data['created_at'] = date('Y-m-d H:i:s');

        return (int) $this->insert('risk_assessments', $data);
    }

    /**
     * Newest first, with the student and course the attempt belongs to. The
     * challenge nonce and the session secret are deliberately not selected.
     *
     * @param array{risk_level?: string, min_score?: int} $filters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function paginate(array $filters, int $page, int $perPage): array
    {
        $perPage = max(1, min(100, $perPage));
        $offset  = (max(1, $page) - 1) * $perPage;

        $clauses  = [];
        $bindings = [];
        if (isset($filters['risk_level'])) {
            $clauses[]              = 'ra.`risk_level` = :risk_level';
            $bindings['risk_level'] = $filters['risk_level'];
        }
        if (isset($filters['min_score'])) {
            $clauses[]             = 'ra.`risk_score` >= :min_score';
            $bindings['min_score'] = $filters['min_score'];
        }
        $where = $clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses);

        $total = (int) ($this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM `risk_assessments` ra {$where}",
            $bindings,
        )['c'] ?? 0);

        $rows = $this->db->fetchAll(
            "SELECT ra.`id`, ra.`attendance_session_id`, ra.`student_id`, ra.`risk_level`, ra.`risk_score`,
                    ra.`signals`, ra.`outcome`, ra.`created_at`,
                    s.`student_number`, u.`first_name`, u.`last_name`,
                    c.`code` AS course_code, c.`name` AS course_name
               FROM `risk_assessments` ra
               JOIN `students` s              ON s.`id`   = ra.`student_id`
               JOIN `users` u                 ON u.`id`   = s.`user_id`
               JOIN `attendance_sessions` ses ON ses.`id` = ra.`attendance_session_id`
               JOIN `courses` c               ON c.`id`   = ses.`course_id`
               {$where}
              ORDER BY ra.`created_at` DESC, ra.`id` DESC
              LIMIT {$perPage} OFFSET {$offset}",
            $bindings,
        );

        return ['data' => $rows, 'total' => $total];
    }
}
