<?php

declare(strict_types=1);

namespace QRIVO\Application\Service\Security;

use QRIVO\Application\Service\BaseService;
use QRIVO\Domain\Contract\LoggerInterface;
use QRIVO\Domain\Enum\RiskLevel;
use QRIVO\Domain\Enum\SecurityEventType;
use QRIVO\Domain\Exception\ValidationException;
use QRIVO\Domain\Risk\RiskPolicy;
use QRIVO\Domain\Security\LogSanitizer;
use QRIVO\Infrastructure\Repository\Attendance\RiskAssessmentRepository;
use QRIVO\Infrastructure\Repository\LoginAttemptRepository;
use QRIVO\Infrastructure\Repository\Report\AttendanceReportRepository;
use QRIVO\Infrastructure\Repository\SecurityEventRepository;

/**
 * Aggregates for the admin security console (PROJECT_SPECIFICATION.md §6.15).
 *
 * Read-only. Authorization is enforced by the controller
 * (`security.event.view`). It returns counts, risk levels and signal names; no
 * nonce, token or session secret is ever read from the database here.
 */
final class SecurityConsoleService extends BaseService
{
    public const WINDOW_DAYS = 14;

    private const SEVERITIES = ['LOW', 'MEDIUM', 'HIGH', 'CRITICAL'];

    public function __construct(
        LoggerInterface $logger,
        private readonly SecurityEventRepository $securityEvents,
        private readonly LoginAttemptRepository $loginAttempts,
        private readonly AttendanceReportRepository $attendance,
        private readonly RiskAssessmentRepository $riskAssessments,
        private readonly RiskScoringService $riskScoring,
    ) {
        parent::__construct($logger);
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(?\DateTimeImmutable $at = null): array
    {
        $at ??= new \DateTimeImmutable('now');

        $dayAgo      = $at->modify('-24 hours')->format('Y-m-d H:i:s');
        $firstDay    = $at->modify('-' . (self::WINDOW_DAYS - 1) . ' days');
        $windowStart = $firstDay->format('Y-m-d') . ' 00:00:00';

        $bySeverity = $this->securityEvents->countBySeveritySince($dayAgo);
        $byDay      = $this->securityEvents->countByDaySince($windowStart);

        // Every day is listed, so a quiet day shows as zero instead of vanishing.
        $daily = [];
        for ($i = 0; $i < self::WINDOW_DAYS; $i++) {
            $day     = $firstDay->modify("+{$i} days")->format('Y-m-d');
            $daily[] = ['date' => $day, 'total' => $byDay[$day] ?? 0];
        }

        return [
            'generated_at'    => $at->format('c'),
            'last_24h'        => array_map(
                static fn (string $s): int => $bySeverity[$s] ?? 0,
                array_combine(self::SEVERITIES, self::SEVERITIES),
            ),
            'pending_review'  => $this->attendance->summary(['status' => 'PENDING_REVIEW'])['counts']['pending_review'],
            'window_days'     => self::WINDOW_DAYS,
            'failed_logins'   => $this->loginAttempts->countFailuresSince($windowStart),
            'replay_attempts' => $this->securityEvents->countOfTypeSince(SecurityEventType::QR_REPLAY->value, $windowStart),
            'daily'           => $daily,
        ];
    }

    /**
     * Risk assessments with the points each signal contributed.
     *
     * Weights are configurable, so an old score may have been computed with other
     * values. Points are therefore only reported when today's weights reproduce
     * the stored score; otherwise they are null rather than misleading.
     *
     * @param array<string, mixed> $query risk_level?, min_score?, page?, per_page?
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function riskAssessments(array $query): array
    {
        $page    = max(1, $this->intParam($query, 'page', 1));
        $perPage = max(1, min(100, $this->intParam($query, 'per_page', 25)));

        $filters = [];
        if (($query['risk_level'] ?? '') !== '') {
            $level = is_string($query['risk_level']) ? RiskLevel::tryFrom($query['risk_level']) : null;
            if ($level === null) {
                throw new ValidationException('Validation failed.', [
                    'risk_level' => ['The risk_level must be one of: ' . implode(', ', array_column(RiskLevel::cases(), 'value')) . '.'],
                ]);
            }
            $filters['risk_level'] = $level->value;
        }
        if (($query['min_score'] ?? '') !== '') {
            $filters['min_score'] = max(0, $this->intParam($query, 'min_score', 0));
        }

        $policy = $this->riskScoring->describePolicy();
        $result = $this->riskAssessments->paginate($filters, $page, $perPage);

        return [
            'data' => array_map(fn (array $row): array => $this->shapeRisk($row, $policy['weights']), $result['data']),
            'meta' => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $result['total'],
                'total_pages' => (int) ceil($result['total'] / $perPage),
                'thresholds'  => $policy['thresholds'],
                'score_cap'   => RiskPolicy::SCORE_CAP,
            ],
        ];
    }

    // ─── internals ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $row
     * @param array<string, int>   $weights
     * @return array<string, mixed>
     */
    private function shapeRisk(array $row, array $weights): array
    {
        $decoded = is_string($row['signals'] ?? null) ? json_decode($row['signals'], true) : null;
        $names   = is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
        $score   = (int) $row['risk_score'];

        $sum       = array_sum(array_map(static fn (string $name): int => $weights[$name] ?? 0, $names));
        $explained = min(RiskPolicy::SCORE_CAP, $sum) === $score;

        return [
            'id'                    => (int) $row['id'],
            'attendance_session_id' => (int) $row['attendance_session_id'],
            'student_name'          => trim($row['first_name'] . ' ' . $row['last_name']),
            'student_number'        => (string) $row['student_number'],
            'course_code'           => (string) $row['course_code'],
            'course_name'           => (string) $row['course_name'],
            'risk_level'            => (string) $row['risk_level'],
            'risk_score'            => $score,
            'outcome'               => (string) $row['outcome'],
            'signals'               => array_map(static fn (string $name): array => [
                'signal' => LogSanitizer::sanitizeString($name),
                'points' => $explained ? ($weights[$name] ?? 0) : null,
            ], $names),
            'created_at'            => (string) $row['created_at'],
        ];
    }

    /** @param array<string, mixed> $query */
    private function intParam(array $query, string $key, int $default): int
    {
        return is_numeric($query[$key] ?? null) ? (int) $query[$key] : $default;
    }
}
