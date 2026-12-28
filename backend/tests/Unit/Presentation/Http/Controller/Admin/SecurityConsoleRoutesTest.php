<?php

declare(strict_types=1);

namespace QRIVO\Tests\Unit\Presentation\Http\Controller\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QRIVO\Infrastructure\Config\Config;
use QRIVO\Infrastructure\Database\Connection;
use QRIVO\Infrastructure\Logging\Logger;
use QRIVO\Presentation\Http\Request;
use QRIVO\Presentation\Http\Response\JsonResponse;
use QRIVO\Presentation\Http\Router;
use QRIVO\Tests\Support\AcademicSchemaTrait;

/**
 * The admin security console endpoints, dispatched through the real Router:
 * who may call them, what they count, and what they must never return.
 */
final class SecurityConsoleRoutesTest extends TestCase
{
    use AcademicSchemaTrait;

    private const ENDPOINTS = ['/api/v1/admin/security-summary', '/api/v1/admin/risk-assessments'];
    private const SESSION_SECRET  = 'SESSION-SECRET-VALUE';
    private const CHALLENGE_NONCE = 'CHALLENGE-NONCE-VALUE';
    private const QR_NONCE        = 'QR-NONCE-VALUE';

    private Router $router;
    private Connection $db;
    private Logger $logger;
    private Config $config;
    private int $teacherUserId;
    private int $studentUserId;
    private int $studentId;

    protected function setUp(): void
    {
        $this->pdo    = $this->buildAcademicDb();
        $this->db     = $this->buildConnection();
        $this->config = new Config(QRIVO_ROOT);
        $this->logger = new Logger($this->config);
        $this->router = new Router(QRIVO_ROOT);
        $this->seedAttempts();
    }

    /** One closed session, one student, three risk assessments. */
    private function seedAttempts(): void
    {
        $ids = $this->seedHierarchy();
        $now = date('Y-m-d H:i:s');

        $this->teacherUserId = $this->makeUser('teacher@x.test', ['TEACHER']);
        $this->studentUserId = $this->makeUser('student@x.test', ['STUDENT']);
        $this->pdo->exec("UPDATE users SET first_name = 'Elif', last_name = 'Demir', password_hash = 'HASH-VALUE' WHERE id = {$this->teacherUserId}");
        $this->pdo->exec("UPDATE users SET first_name = 'Deniz', last_name = 'Arslan', password_hash = 'HASH-VALUE' WHERE id = {$this->studentUserId}");

        $teacherId       = $this->row('teachers', ['user_id' => $this->teacherUserId, 'department_id' => $ids['departmentId'], 'employee_number' => 'E1']);
        $this->studentId = $this->row('students', ['user_id' => $this->studentUserId, 'program_id' => $ids['programId'], 'student_number' => 'STU-1', 'enrollment_year' => 2025]);
        $courseId        = $this->row('courses', ['department_id' => $ids['departmentId'], 'name' => 'Data Structures', 'code' => 'CENG201']);
        $classId         = $this->row('classes', ['program_id' => $ids['programId'], 'academic_term_id' => $ids['termId'], 'name' => '2A', 'grade_level' => 2]);
        $roomId          = $this->row('rooms', ['school_id' => $ids['schoolId'], 'name' => 'A', 'code' => 'A']);
        $sessionId       = $this->row('attendance_sessions', [
            'uuid' => 'ses-1', 'course_id' => $courseId, 'class_id' => $classId, 'teacher_id' => $teacherId, 'room_id' => $roomId,
            'academic_term_id' => $ids['termId'], 'start_time' => $now, 'expires_at' => $now, 'status' => 'CLOSED',
            'session_secret' => self::SESSION_SECRET,
        ]);
        $this->row('attendance_records', ['attendance_session_id' => $sessionId, 'student_id' => $this->studentId, 'status' => 'PENDING_REVIEW', 'source' => 'QR']);

        foreach ([
            ['LOW',     0,   null,                                                                'PRESENT',        '10:00:00'],
            ['HIGH',    75,  '["REPLAY_ATTEMPT","EXPIRED_QR"]',                                   'PENDING_REVIEW', '10:01:00'],
            ['BLOCKED', 100, '["REPLAY_ATTEMPT","MULTIPLE_DEVICE_ACTIVITY","EXPIRED_QR"]',        'BLOCKED',        '10:02:00'],
        ] as $i => [$level, $score, $signals, $outcome, $time]) {
            $challengeId = $this->row('qr_challenges', [
                'uuid' => "ch-{$i}", 'attendance_session_id' => $sessionId, 'student_id' => $this->studentId,
                'nonce' => self::CHALLENGE_NONCE . $i, 'qr_nonce' => self::QR_NONCE, 'expires_at' => $now, 'created_at' => $now,
            ], timestamps: false);
            $this->row('risk_assessments', [
                'qr_challenge_id' => $challengeId, 'student_id' => $this->studentId, 'attendance_session_id' => $sessionId,
                'risk_level' => $level, 'risk_score' => $score, 'signals' => $signals, 'outcome' => $outcome, 'created_at' => "2026-03-01 {$time}",
            ], timestamps: false);
        }
    }

    /** @param array<string, mixed> $data */
    private function row(string $table, array $data, bool $timestamps = true): int
    {
        if ($timestamps) {
            $data += ['created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'];
        }
        $this->pdo->prepare(sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', array_keys($data)),
            implode(', ', array_fill(0, count($data), '?')),
        ))->execute(array_values($data));

        return (int) $this->pdo->lastInsertId();
    }

    private function event(string $type, string $severity, string $when): void
    {
        $this->row('security_events', [
            'event_type' => $type, 'severity' => $severity, 'user_id' => $this->studentUserId, 'details' => '{}',
            'created_at' => date('Y-m-d H:i:s', (int) strtotime($when)),
        ], timestamps: false);
    }

    private function failedLogin(string $when, int $success = 0): void
    {
        $this->pdo->prepare('INSERT INTO login_attempts (email_attempted, ip_address, success, created_at) VALUES (?, ?, ?, ?)')
            ->execute(['a@x.test', '203.0.113.1', $success, date('Y-m-d H:i:s', (int) strtotime($when))]);
    }

    private function get(string $uri, ?string $token, string $method = 'GET'): JsonResponse
    {
        [$path, $qs] = array_pad(explode('?', $uri, 2), 2, '');
        parse_str($qs, $query);
        $headers = ['user-agent' => 'PHPUnit'] + ($token === null ? [] : ['authorization' => 'Bearer ' . $token]);

        return $this->router->dispatch(
            new Request($method, $path, $query, [], $headers, ['REMOTE_ADDR' => '203.0.113.50']),
            $this->db,
            $this->logger,
            $this->config,
        );
    }

    /** @return array<string, mixed> */
    private function body(string $uri, string $role = 'ADMIN'): array
    {
        $response = $this->get($uri, $this->issueToken($this->makeUser(uniqid('', true) . '@x.test', [$role])));
        $this->assertSame(200, $response->getStatusCode());

        return (new \ReflectionProperty($response, 'data'))->getValue($response);
    }

    // ─── authorization ──────────────────────────────────────────────────────

    public function test_unauthenticated_is_rejected(): void
    {
        foreach (self::ENDPOINTS as $uri) {
            $this->assertSame(401, $this->get($uri, null)->getStatusCode(), $uri);
        }
    }

    /** @return iterable<array{string}> */
    public static function refusedRoles(): iterable
    {
        yield 'teacher' => ['TEACHER'];
        yield 'student' => ['STUDENT'];
    }

    #[DataProvider('refusedRoles')]
    public function test_other_roles_are_refused_without_data_and_the_attempt_is_recorded(string $role): void
    {
        $userId = $this->makeUser('other@x.test', [$role]);
        $token  = $this->issueToken($userId);

        foreach (self::ENDPOINTS as $i => $uri) {
            $response = $this->get($uri, $token);
            $this->assertSame(403, $response->getStatusCode(), $uri);

            $body = (new \ReflectionProperty($response, 'data'))->getValue($response);
            $this->assertEmpty($body['data'] ?? null);
            $this->assertStringNotContainsString('security.event.view', (string) json_encode($body), 'the refusal must not name the missing permission');

            $recorded = $this->pdo->query("SELECT COUNT(*) FROM security_events WHERE event_type = 'UNAUTHORIZED_ACCESS' AND user_id = {$userId}")->fetchColumn();
            $this->assertSame($i + 1, (int) $recorded);
        }
    }

    public function test_admin_roles_are_allowed(): void
    {
        foreach (self::ENDPOINTS as $uri) {
            foreach (['ADMIN', 'SUPER_ADMIN'] as $role) {
                $this->assertTrue($this->body($uri, $role)['success'], "{$role} {$uri}");
            }
        }
    }

    public function test_there_is_no_write_method(): void
    {
        $token = $this->issueToken($this->makeUser('admin@x.test', ['ADMIN']));
        foreach (self::ENDPOINTS as $uri) {
            foreach (['POST', 'PATCH', 'DELETE'] as $method) {
                $this->assertContains($this->get($uri, $token, $method)->getStatusCode(), [404, 405], "{$method} {$uri}");
            }
        }
    }

    // ─── summary ────────────────────────────────────────────────────────────

    public function test_summary_counts_respect_their_windows(): void
    {
        $this->event('QR_REPLAY', 'HIGH', '-1 hour');
        $this->event('QR_EXPIRED', 'LOW', '-23 hours');
        $this->event('QR_REPLAY', 'HIGH', '-3 days');
        $this->event('QR_REPLAY', 'HIGH', '-20 days');
        $this->failedLogin('-1 hour');
        $this->failedLogin('-3 days');
        $this->failedLogin('-20 days');
        $this->failedLogin('-1 hour', success: 1);

        $data = $this->body('/api/v1/admin/security-summary')['data'];

        $this->assertSame(['LOW' => 1, 'MEDIUM' => 0, 'HIGH' => 1, 'CRITICAL' => 0], $data['last_24h']);
        $this->assertSame(1, $data['pending_review']);
        $this->assertSame(2, $data['failed_logins']);
        $this->assertSame(2, $data['replay_attempts']);
    }

    public function test_daily_series_is_fourteen_consecutive_days_ending_today(): void
    {
        $this->event('QR_REPLAY', 'HIGH', 'today 00:00:00');
        $this->event('QR_REPLAY', 'HIGH', '-13 days 00:00:00');
        $this->event('QR_REPLAY', 'HIGH', '-14 days 23:59:59');

        $daily    = $this->body('/api/v1/admin/security-summary')['data']['daily'];
        $expected = array_map(static fn (int $n): string => date('Y-m-d', (int) strtotime("-{$n} days")), range(13, 0));

        $this->assertSame($expected, array_column($daily, 'date'));
        $this->assertSame([1, ...array_fill(0, 12, 0), 1], array_column($daily, 'total'));
    }

    // ─── risk assessments ───────────────────────────────────────────────────

    public function test_risk_rows_explain_their_score(): void
    {
        $body = $this->body('/api/v1/admin/risk-assessments');

        $this->assertSame([100, 75, 0], array_column($body['data'], 'risk_score'), 'newest first');
        $this->assertSame(['medium' => 30, 'high' => 60, 'blocked' => 100], $body['meta']['thresholds']);

        $high = $body['data'][1];
        $this->assertSame('Deniz Arslan', $high['student_name']);
        $this->assertSame('CENG201', $high['course_code']);
        $this->assertSame([
            ['signal' => 'REPLAY_ATTEMPT', 'points' => 60],
            ['signal' => 'EXPIRED_QR', 'points' => 15],
        ], $high['signals']);
        $this->assertSame([], $body['data'][2]['signals']);

        // 60 + 40 + 15 exceeds the cap; the points still explain a score of 100.
        $this->assertSame(115, array_sum(array_column($body['data'][0]['signals'], 'points')));
    }

    public function test_points_are_withheld_when_the_weights_have_changed_since(): void
    {
        $this->row('system_settings', ['key' => 'risk.weight.expired_qr', 'value' => '20']);

        $high = $this->body('/api/v1/admin/risk-assessments?risk_level=HIGH')['data'][0];

        $this->assertSame(['REPLAY_ATTEMPT', 'EXPIRED_QR'], array_column($high['signals'], 'signal'));
        $this->assertSame([null, null], array_column($high['signals'], 'points'));
    }

    public function test_risk_filters_and_pagination(): void
    {
        $this->assertCount(2, $this->body('/api/v1/admin/risk-assessments?min_score=1')['data']);
        $this->assertCount(1, $this->body('/api/v1/admin/risk-assessments?risk_level=BLOCKED')['data']);

        $second = $this->body('/api/v1/admin/risk-assessments?per_page=2&page=2');
        $this->assertCount(1, $second['data']);
        $this->assertSame([2, 3, 2], [$second['meta']['page'], $second['meta']['total'], $second['meta']['total_pages']]);
    }

    public function test_unknown_risk_level_is_a_validation_error(): void
    {
        $token = $this->issueToken($this->makeUser('admin@x.test', ['ADMIN']));
        foreach (['risk_level=NOPE', 'risk_level[]=HIGH'] as $query) {
            $this->assertSame(422, $this->get('/api/v1/admin/risk-assessments?' . $query, $token)->getStatusCode(), $query);
        }
    }

    // ─── names on the existing trails ───────────────────────────────────────

    public function test_trails_carry_names_beside_the_ids(): void
    {
        $this->event('QR_REPLAY', 'HIGH', '-1 hour');
        $this->row('audit_logs', [
            'event_type' => 'ATTENDANCE_STATUS_CHANGED', 'actor_user_id' => $this->teacherUserId, 'target_entity' => 'attendance_record', 'target_id' => 1,
            'old_value' => '{"status":"WAITING"}', 'new_value' => json_encode(['status' => 'LATE', 'student_id' => $this->studentId]),
            'reason' => 'late bus', 'created_at' => date('Y-m-d H:i:s'),
        ], timestamps: false);
        // A deleted account must not make the trail anonymous.
        $this->pdo->exec("UPDATE users SET deleted_at = '2026-01-02 00:00:00' WHERE id = {$this->teacherUserId}");

        $event = $this->body('/api/v1/admin/security-events?event_type=QR_REPLAY')['data'][0];
        $this->assertSame(['Deniz Arslan', 'student@x.test'], [$event['user_name'], $event['user_email']]);

        $audit = $this->body('/api/v1/admin/audit-logs?event_type=ATTENDANCE_STATUS_CHANGED')['data'][0];
        $this->assertSame(['Elif Demir', 'Deniz Arslan', 'STU-1'], [$audit['actor_name'], $audit['student_name'], $audit['student_number']]);
    }

    // ─── no secrets ─────────────────────────────────────────────────────────

    public function test_no_endpoint_returns_a_secret(): void
    {
        $this->event('QR_REPLAY', 'HIGH', '-1 hour');
        $json = '';
        foreach ([...self::ENDPOINTS, '/api/v1/admin/security-events', '/api/v1/admin/audit-logs'] as $uri) {
            $json .= json_encode($this->body($uri));
        }

        foreach ([self::SESSION_SECRET, self::CHALLENGE_NONCE, self::QR_NONCE, 'HASH-VALUE', 'password_hash', 'session_secret', 'token_hash'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }
}
