<?php

declare(strict_types=1);

/**
 * QRIVO — the time-dependent half of the demo seeder (LOCAL DEVELOPMENT ONLY).
 *
 * Everything here is derived from the moment the seeder runs; no date is written
 * down anywhere. Every function but the last is pure, so the unit test can check
 * them for any day of the year; qrivo_demo_write_history() is the one that uses the
 * database.
 *
 * The history is deterministic: which lesson a student misses comes from a hash of
 * (student, lesson number), not from a random generator, so two runs on the same
 * day give the same attendance.
 */

use QRIVO\Domain\Enum\RiskLevel;
use QRIVO\Domain\Enum\RiskSignal;
use QRIVO\Domain\Risk\RiskPolicy;

const QRIVO_DEMO_HISTORY_DAYS = 28;

/** Marks seeded login attempts and security events, so a re-run replaces only those. */
const QRIVO_DEMO_USER_AGENT = 'Dart/3.13 (dart:io) qrivo-demo-seed';

/**
 * The academic year and term that contain `$now`.
 *
 * @return array{year: array<string, mixed>, term: array<string, mixed>}
 */
function qrivo_demo_calendar(DateTimeImmutable $now): array
{
    $month     = (int) $now->format('n');
    $firstYear = (int) $now->format('Y') - ($month >= 9 ? 0 : 1);
    $nextYear  = $firstYear + 1;
    $isFall    = $month >= 9 || $month === 1;

    $yearStart = "{$firstYear}-09-01";
    $termStart = $isFall ? $yearStart : "{$nextYear}-02-01";

    // Early in a term the four weeks of history would begin before the term does.
    $historyStart = $now->modify('-' . QRIVO_DEMO_HISTORY_DAYS . ' days')->format('Y-m-d');

    return [
        'year' => [
            'name'       => "{$firstYear}-{$nextYear}",
            'start_date' => min($yearStart, $historyStart),
            'end_date'   => "{$nextYear}-08-31",
            'is_active'  => 1,
        ],
        'term' => [
            'name'        => $isFall ? "Fall {$firstYear}" : "Spring {$nextYear}",
            'term_number' => $isFall ? 1 : 2,
            'start_date'  => min($termStart, $historyStart),
            'end_date'    => $isFall ? "{$nextYear}-01-31" : "{$nextYear}-08-31",
            'is_active'   => 1,
        ],
    ];
}

/**
 * This week's lessons: the normal timetable, with today's lessons replaced by one
 * all-day lesson. It is open 08:00–18:00, stretched only when the seeder runs
 * outside those hours, so attendance can always be started right after seeding.
 *
 * @param list<array{course:string, dow:int, start:string, end:string}> $timetable
 * @return list<array{course:string, dow:int, start:string, end:string, live:bool}>
 */
function qrivo_demo_schedule(array $timetable, string $liveCourse, DateTimeImmutable $now): array
{
    $today = (int) $now->format('N') - 1;   // QRIVO: 0 = Monday; PHP 'N': 1 = Monday
    $slots = [];

    foreach ($timetable as $lesson) {
        if ($lesson['dow'] !== $today) {
            $slots[] = $lesson + ['live' => false];
        }
    }

    $hour    = (int) $now->format('G');
    $slots[] = [
        'course' => $liveCourse,
        'dow'    => $today,
        'start'  => sprintf('%02d:00:00', min(8, $hour)),
        'end'    => match (true) {
            $hour < 18 => '18:00:00',
            $hour < 22 => sprintf('%02d:00:00', $hour + 2),
            default    => '23:59:59',
        },
        'live'   => true,
    ];

    return $slots;
}

/**
 * The past lessons, oldest first, with one outcome per student.
 *
 * Shares are counted per teacher, because a teacher's reports only cover their own
 * lessons and must show different percentages too.
 *
 * @param array<string, mixed> $dataset database/seeders/demo_dataset.php
 * @return list<array{course:string, start:DateTimeImmutable, end:DateTimeImmutable, outcomes:array<int, array<string, mixed>>}>
 */
function qrivo_demo_plan(array $dataset, DateTimeImmutable $now): array
{
    $teacherOf = array_column($dataset['assignments'], 'teacher', 'course');
    $lessons   = [];

    for ($daysAgo = QRIVO_DEMO_HISTORY_DAYS; $daysAgo >= 1; $daysAgo--) {
        $day = $now->modify("-{$daysAgo} days");

        foreach ($dataset['timetable'] as $lesson) {
            if ($lesson['dow'] === (int) $day->format('N') - 1) {
                $lessons[] = [
                    'course'   => $lesson['course'],
                    'start'    => new DateTimeImmutable($day->format('Y-m-d') . ' ' . $lesson['start'], $now->getTimezone()),
                    'end'      => new DateTimeImmutable($day->format('Y-m-d') . ' ' . $lesson['end'], $now->getTimezone()),
                    'outcomes' => [],
                ];
            }
        }
    }

    foreach ($dataset['missed_percent'] as $student => $percent) {
        foreach (array_unique(array_values($teacherOf)) as $teacher) {
            // This teacher's lessons in a shuffled but repeatable order.
            $order = [];
            foreach ($lessons as $i => $lesson) {
                if ($teacherOf[$lesson['course']] === $teacher) {
                    $order[$i] = crc32("{$teacher}|{$student}|" . count($order));
                }
            }
            asort($order);
            $order  = array_keys($order);
            $missed = (int) round(count($order) * $percent / 100);
            $late   = (int) round($missed / 4);

            foreach ($order as $rank => $i) {
                $lessons[$i]['outcomes'][$student] = match (true) {
                    $rank >= $missed => ['status' => 'PRESENT', 'source' => 'QR', 'signals' => []],
                    $rank < $late    => [
                        'status' => 'LATE',
                        'source' => 'MANUAL',
                        'reason' => $dataset['late_reasons'][($student + $rank) % count($dataset['late_reasons'])],
                    ],
                    default          => ['status' => 'ABSENT', 'source' => 'SYSTEM'],
                };
            }
        }
    }

    foreach ($dataset['cases'] as $case) {
        $needed = in_array($case['kind'], ['rejected', 'blocked'], true) ? 'ABSENT' : 'PRESENT';
        $nth    = $case['nth'];

        for ($i = count($lessons) - 1; $i >= 0; $i--) {
            if ($lessons[$i]['outcomes'][$case['student']]['status'] !== $needed || --$nth > 0) {
                continue;
            }

            $lessons[$i]['outcomes'][$case['student']] = match ($case['kind']) {
                'manual'   => ['status' => 'PRESENT', 'source' => 'MANUAL', 'reason' => $case['reason']],
                'accepted' => ['status' => 'PRESENT', 'source' => 'QR', 'signals' => $case['signals']],
                'resolved' => ['status' => 'PRESENT', 'source' => 'MANUAL', 'signals' => $case['signals'], 'reason' => $case['reason']],
                'rejected' => ['status' => 'ABSENT', 'source' => 'MANUAL', 'signals' => $case['signals'], 'reason' => $case['reason']],
                'blocked'  => ['status' => 'ABSENT', 'source' => 'SYSTEM', 'signals' => $case['signals']],
            };
            continue 2;
        }

        throw new LogicException("Demo case '{$case['kind']}' found no matching lesson for student {$case['student']}.");
    }

    return $lessons;
}

/**
 * The moment `$time` on the day `$daysAgo` days before `$now`.
 */
function qrivo_demo_moment(DateTimeImmutable $now, int $daysAgo, string $time): DateTimeImmutable
{
    return new DateTimeImmutable($now->modify("-{$daysAgo} days")->format('Y-m-d') . ' ' . $time, $now->getTimezone());
}

/** Score signals exactly as the risk engine does with its default policy. */
function qrivo_demo_risk(array $signals): array
{
    $policy = new RiskPolicy([], 30, 60, 100, 300, 6, 900, []);
    $score  = $policy->score(array_map(static fn (string $s): RiskSignal => RiskSignal::from($s), $signals));

    return ['score' => $score, 'level' => $policy->levelForScore($score)];
}

/**
 * Replace all attendance history of the demo class. Runs in one transaction: it
 * either completes or leaves the database as it was.
 *
 * Audit and security rows written by the running system are kept, and rows this
 * seeder added earlier are replaced. One exception: a manual change made without a
 * reason, in a rehearsal session that no longer exists, is removed. A reason is never
 * written in afterwards: that would falsify what the teacher really recorded.
 *
 * @param array<string, mixed> $dataset
 * @param array{now:DateTimeImmutable, class_id:int, term_id:int, courses:array<string, array<string, int>>, students:list<array{id:int, user_id:int}>, emails:list<string>, uuid:callable():string} $ctx
 * @return array{removed:int, unexplained:int, closed:int, sessions:int, records:int, risks:int, events:int}
 */
function qrivo_demo_write_history(PDO $pdo, array $dataset, array $ctx): array
{
    $statements = [];
    $insert = static function (string $table, array $row) use ($pdo, &$statements): int {
        $key = $table . ':' . implode(',', array_keys($row));
        $statements[$key] ??= $pdo->prepare(sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (:%s)',
            $table,
            implode('`, `', array_keys($row)),
            implode(', :', array_keys($row)),
        ));
        $statements[$key]->execute($row);

        return (int) $pdo->lastInsertId();
    };
    $json = static fn (array $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $sql  = static fn (DateTimeImmutable $at): string => $at->format('Y-m-d H:i:s');

    $audit = static function (string $event, int $actor, string $entity, int $target, ?array $old, array $new, ?string $reason, string $ip, string $at) use ($insert, $json): void {
        $insert('audit_logs', [
            'event_type'    => $event,
            'actor_user_id' => $actor,
            'target_entity' => $entity,
            'target_id'     => $target,
            'old_value'     => $old === null ? null : $json($old),
            'new_value'     => $json($new + ['demo_seed' => true]),
            'reason'        => $reason,
            'ip_address'    => $ip,
            'created_at'    => $at,
        ]);
    };

    $done  = ['removed' => 0, 'unexplained' => 0, 'closed' => 0, 'sessions' => 0, 'records' => 0, 'risks' => 0, 'events' => 0];
    $event = static function (string $type, string $severity, ?int $user, ?int $session, string $ip, array $details, string $at) use ($insert, $json, &$done): void {
        $insert('security_events', [
            'event_type'            => $type,
            'severity'              => $severity,
            'user_id'               => $user,
            'attendance_session_id' => $session,
            'ip_address'            => $ip,
            'user_agent'            => QRIVO_DEMO_USER_AGENT,
            'details'               => $json($details),
            'created_at'            => $at,
        ]);
        $done['events']++;
    };

    $pdo->beginTransaction();

    try {
        // ── clean state ─────────────────────────────────────────────────────
        $classId = (int) $ctx['class_id'];
        $owned   = "(SELECT `id` FROM `attendance_sessions` WHERE `class_id` = {$classId})";
        foreach (['risk_assessments', 'qr_challenges', 'qr_used_nonces', 'attendance_records'] as $table) {
            $pdo->exec("DELETE FROM `{$table}` WHERE `attendance_session_id` IN {$owned}");
        }
        $done['removed'] = (int) $pdo->exec("DELETE FROM `attendance_sessions` WHERE `class_id` = {$classId}");

        // A session some other class left open is closed the way the teacher would.
        $nowSql = $sql($ctx['now']);
        $pdo->prepare(
            "UPDATE `attendance_records` r JOIN `attendance_sessions` s ON s.`id` = r.`attendance_session_id`
                SET r.`status` = 'ABSENT', r.`source` = 'SYSTEM', r.`marked_at` = :at
              WHERE s.`status` = 'ACTIVE' AND r.`status` = 'WAITING'"
        )->execute(['at' => $nowSql]);
        $close = $pdo->prepare("UPDATE `attendance_sessions` SET `status` = 'CLOSED', `end_time` = :at WHERE `status` = 'ACTIVE'");
        $close->execute(['at' => $nowSql]);
        $done['closed'] = $close->rowCount();

        foreach (['security_events', 'login_attempts'] as $table) {
            $pdo->prepare("DELETE FROM `{$table}` WHERE `user_agent` = :ua")->execute(['ua' => QRIVO_DEMO_USER_AGENT]);
        }
        $pdo->exec("DELETE FROM `audit_logs` WHERE JSON_CONTAINS_PATH(`new_value`, 'one', '$.demo_seed')");
        $done['unexplained'] = (int) $pdo->exec(
            "DELETE FROM `audit_logs`
              WHERE `event_type` = 'ATTENDANCE_STATUS_CHANGED'
                AND TRIM(COALESCE(`reason`, '')) = ''
                AND JSON_EXTRACT(`new_value`, '$.attendance_session_id') IS NOT NULL
                AND CAST(JSON_UNQUOTE(JSON_EXTRACT(`new_value`, '$.attendance_session_id')) AS UNSIGNED)
                    NOT IN (SELECT `id` FROM `attendance_sessions`)"
        );

        // ── past sessions ───────────────────────────────────────────────────
        $latestSession = [];   // course code => id of its most recent session
        foreach (qrivo_demo_plan($dataset, $ctx['now']) as $n => $lesson) {
            $course  = $ctx['courses'][$lesson['course']];
            $teacher = $course['teacher_user_id'];
            $laptop  = '192.168.137.1';
            $opened  = $lesson['start']->modify('+' . (120 + crc32("open{$n}") % 300) . ' seconds');
            $closed  = $opened->modify('+' . (1500 + crc32("close{$n}") % 900) . ' seconds');

            $sessionId = $insert('attendance_sessions', [
                'uuid'             => ($ctx['uuid'])(),
                'course_id'        => $course['course_id'],
                'class_id'         => $classId,
                'teacher_id'       => $course['teacher_id'],
                'room_id'          => $course['room_id'],
                'academic_term_id' => $ctx['term_id'],
                'start_time'       => $sql($opened),
                'end_time'         => $sql($closed),
                'expires_at'       => $sql($lesson['end']),
                'status'           => 'CLOSED',
                'session_secret'   => bin2hex(random_bytes(32)),
                'created_at'       => $sql($opened),
                'updated_at'       => $sql($closed),
            ]);
            $done['sessions']++;
            $latestSession[$lesson['course']] = $sessionId;

            $audit('ATTENDANCE_SESSION_STARTED', $teacher, 'attendance_session', $sessionId, null, [
                'class_id'         => $classId,
                'course_id'        => $course['course_id'],
                'academic_term_id' => $ctx['term_id'],
                'room_id'          => $course['room_id'],
            ], null, $laptop, $sql($opened));

            $absent = 0;
            foreach ($ctx['students'] as $i => $student) {
                $outcome = $lesson['outcomes'][$i];
                $phone   = '192.168.137.' . (20 + $i);
                $scanned = $opened->modify('+' . (15 + crc32("scan{$n}|{$i}") % 400) . ' seconds');
                $decided = $scanned->modify('+' . (420 + crc32("mark{$n}|{$i}") % 480) . ' seconds');

                $markedAt = match (true) {
                    $outcome['source'] === 'QR'     => $scanned,
                    $outcome['source'] === 'MANUAL' => $decided,
                    default                         => $closed,
                };
                $absent += $outcome['source'] === 'SYSTEM' ? 1 : 0;

                $recordId = $insert('attendance_records', [
                    'attendance_session_id' => $sessionId,
                    'student_id'            => $student['id'],
                    'status'                => $outcome['status'],
                    'source'                => $outcome['source'],
                    'marked_at'             => $sql($markedAt),
                    'created_at'            => $sql($opened),
                    'updated_at'            => $sql($markedAt),
                ]);
                $done['records']++;

                $before = ['status' => 'WAITING', 'source' => 'SYSTEM'];

                // A `signals` entry means the student really scanned the QR.
                if (isset($outcome['signals'])) {
                    $risk          = qrivo_demo_risk($outcome['signals']);
                    $level         = $risk['level'];
                    $challengeUuid = ($ctx['uuid'])();

                    $challengeId = $insert('qr_challenges', [
                        'uuid'                  => $challengeUuid,
                        'attendance_session_id' => $sessionId,
                        'student_id'            => $student['id'],
                        'nonce'                 => bin2hex(random_bytes(32)),
                        'qr_nonce'              => bin2hex(random_bytes(16)),
                        'expires_at'            => $sql($scanned->modify('+118 seconds')),
                        'used_at'               => $sql($scanned),
                        'created_at'            => $sql($scanned->modify('-2 seconds')),
                    ]);
                    $insert('risk_assessments', [
                        'qr_challenge_id'       => $challengeId,
                        'student_id'            => $student['id'],
                        'attendance_session_id' => $sessionId,
                        'risk_level'            => $level->value,
                        'risk_score'            => $risk['score'],
                        'signals'               => $outcome['signals'] === [] ? null : $json($outcome['signals']),
                        'outcome'               => $level->toOutcome()->value,
                        'created_at'            => $sql($scanned),
                    ]);
                    $done['risks']++;

                    foreach ($outcome['signals'] as $signal) {
                        [$type, $severity, $details] = match ($signal) {
                            'REPLAY_ATTEMPT'           => ['QR_REPLAY', 'HIGH', ['stage' => 'challenge_response', 'reason' => 'CHALLENGE_ALREADY_USED']],
                            'EXPIRED_QR'               => ['QR_EXPIRED', 'LOW', ['reason' => 'EXPIRED']],
                            'NEW_DEVICE'               => ['NEW_DEVICE', 'LOW', ['stage' => 'login', 'reason' => 'new_device_fingerprint']],
                            'MULTIPLE_DEVICE_ACTIVITY' => ['SUSPICIOUS_DEVICE', 'MEDIUM', ['stage' => 'login', 'reason' => 'multiple_active_sessions', 'ceiling' => 5, 'active_sessions' => 6]],
                        };
                        $event($type, $severity, $student['user_id'], $sessionId, $phone, $details, $sql($scanned->modify('-10 seconds')));
                    }
                    if ($level->securityEventType() !== null) {
                        $event($level->securityEventType()->value, $level->securityEventSeverity(), $student['user_id'], $sessionId, $phone, [
                            'attendance_session_id' => $sessionId,
                            'risk_level'            => $level->value,
                            'risk_score'            => $risk['score'],
                            'signals'               => $outcome['signals'],
                        ], $sql($scanned));
                    }

                    if ($level !== RiskLevel::BLOCKED) {
                        $before = ['status' => $level->toOutcome()->value, 'source' => 'QR'];
                        $audit('ATTENDANCE_RECORDED', $student['user_id'], 'attendance_record', $recordId, null, $before + [
                            'student_id'   => $student['id'],
                            'challenge_id' => $challengeUuid,
                        ], null, $phone, $sql($scanned));
                    }
                }

                if ($outcome['source'] === 'MANUAL') {
                    $audit('ATTENDANCE_STATUS_CHANGED', $teacher, 'attendance_record', $recordId, $before, [
                        'status'                => $outcome['status'],
                        'source'                => 'MANUAL',
                        'teacher_id'            => $course['teacher_id'],
                        'student_id'            => $student['id'],
                        'attendance_session_id' => $sessionId,
                        'old_status'            => $before['status'],
                        'new_status'            => $outcome['status'],
                        'marked_at'             => $decided->format('c'),
                    ], $outcome['reason'], $laptop, $sql($decided));
                }
            }

            $audit('ATTENDANCE_SESSION_CLOSED', $teacher, 'attendance_session', $sessionId, ['status' => 'ACTIVE'], [
                'status'                 => 'CLOSED',
                'waiting_resolved_to'    => 'ABSENT',
                'waiting_resolved_count' => $absent,
            ], null, $laptop, $sql($closed));
        }

        // A wrong password leaves two rows, as in AuthService.
        $wrongPassword = static function (int $student, string $ip, string $at) use ($ctx, $insert, $event): void {
            $userId = $ctx['students'][$student]['user_id'];
            $email  = $ctx['emails'][$student];
            $insert('login_attempts', [
                'user_id'         => $userId,
                'email_attempted' => $email,
                'ip_address'      => $ip,
                'user_agent'      => QRIVO_DEMO_USER_AGENT,
                'success'         => 0,
                'created_at'      => $at,
            ]);
            $event('LOGIN_FAILURE', 'MEDIUM', $userId, null, $ip, ['reason' => 'invalid_credentials', 'email' => $email], $at);
        };

        // ── failed login streak: ten wrong passwords, then the rate limit ───
        $streak = $dataset['login_streak'];
        $email  = $ctx['emails'][$streak['student']];
        $first  = qrivo_demo_moment($ctx['now'], $streak['days_ago'], $streak['time']);
        for ($i = 0; $i < 10; $i++) {
            $wrongPassword($streak['student'], $streak['ip'], $sql($first->modify('+' . ($i * 7) . ' seconds')));
        }
        $event('LOGIN_FAILURE', 'HIGH', null, null, $streak['ip'], ['reason' => 'rate_limited', 'email' => $email], $sql($first->modify('+70 seconds')));

        // ── the evening before the seed day ─────────────────────────────────
        foreach ($dataset['evening_events'] as $row) {
            $at = $sql(qrivo_demo_moment($ctx['now'], 1, $row['time']));
            if ($row['type'] === 'LOGIN_FAILURE') {
                $wrongPassword($row['student'], $row['ip'], $at);
                continue;
            }

            $userId = isset($row['student'])
                ? $ctx['students'][$row['student']]['user_id']
                : $ctx['courses'][$row['teacher_of']]['teacher_user_id'];
            $details = $row['details'];
            if (isset($row['session_of'])) {
                $details['attendance_session_id'] = $latestSession[$row['session_of']];
            }
            $event($row['type'], $row['severity'], $userId, null, $row['ip'], $details, $at);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();

        throw $e;
    }

    return $done;
}
