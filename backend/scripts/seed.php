<?php

declare(strict_types=1);

/**
 * QRIVO — demo data seeder (LOCAL DEVELOPMENT ONLY).
 *
 *   php scripts/seed.php
 *
 * One command prepares the whole demo: accounts, timetable, a lesson that is open
 * today from 08:00 to 18:00, and four weeks of finished sessions so the dashboard
 * and the reports have something to show. Every date is derived from the day it
 * runs. Resolves FINAL_AUDIT F-2 / OQ-004 for local development (production
 * provisioning remains an open question).
 *
 * ATTENDANCE HISTORY IS REPLACED ON EVERY RUN. All attendance sessions of the demo
 * class — rehearsals included — are deleted with their records, challenges and
 * risk rows, then rebuilt (see _demo_history.php). Manual changes made in those
 * sessions stay in the audit trail, except the ones without a reason. Accounts are
 * never changed.
 *
 * Safety rules enforced here:
 *   - refuses to run unless APP_ENV=local
 *   - every password_hash is generated at RUNTIME with PASSWORD_ARGON2ID;
 *     no hash and no plaintext is ever stored in the repository
 *   - the demo password comes from SEED_DEFAULT_PASSWORD in backend/.env
 *   - safe to re-run: structural rows are found by their UNIQUE column, history is
 *     generated deterministically, so a second run ends in the same state
 *   - an existing account keeps its password hash; the password is never printed
 *
 * It writes ONLY through the documented schema. No schema, algorithm or security
 * control is modified.
 */

require_once __DIR__ . '/_cli.php';
require_once __DIR__ . '/_demo_history.php';

$config = qrivo_config();

qrivo_heading('QRIVO demo seeder');

// ─── guards ─────────────────────────────────────────────────────────────────

qrivo_require_local_env('seed.php');

$password = (string) ($_ENV['SEED_DEFAULT_PASSWORD'] ?? '');

if ($password === '') {
    qrivo_abort(
        'SEED_DEFAULT_PASSWORD is not set in backend/.env.' . PHP_EOL
        . '         Add a development password, e.g.:' . PHP_EOL
        . '             SEED_DEFAULT_PASSWORD=<choose-a-local-dev-password>' . PHP_EOL
        . '         backend/.env is gitignored, so it is never committed.'
    );
}

if (strlen($password) < 8) {
    qrivo_abort('SEED_DEFAULT_PASSWORD must be at least 8 characters.');
}

$pdo     = qrivo_database_pdo();
$dataset = require QRIVO_ROOT . '/../database/seeders/demo_dataset.php';

// The migrations must have run first.
$hasUsers = (bool) $pdo->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'")->fetchColumn();
if (!$hasUsers) {
    qrivo_abort('Schema not found. Run `php scripts/migrate.php` first.');
}

qrivo_line('  database : ' . $config->getString('database.database', 'qrivo'));
qrivo_line('  password : from SEED_DEFAULT_PASSWORD (hashed with Argon2id at runtime)');
qrivo_line();

// ─── helpers ────────────────────────────────────────────────────────────────

$created = ['inserted' => 0, 'existing' => 0];

/**
 * Idempotent "find by unique key, else insert" — returns the row id.
 *
 * @param array<string, mixed> $unique columns that identify the row
 * @param array<string, mixed> $data   full column set used when inserting
 */
$upsert = function (string $table, array $unique, array $data) use ($pdo, &$created): int {
    $where  = implode(' AND ', array_map(static fn (string $c): string => "`{$c}` = :{$c}", array_keys($unique)));
    $select = $pdo->prepare("SELECT `id` FROM `{$table}` WHERE {$where} LIMIT 1");
    $select->execute($unique);
    $id = $select->fetchColumn();

    if ($id !== false) {
        $created['existing']++;

        return (int) $id;
    }

    $columns      = implode(', ', array_map(static fn (string $c): string => "`{$c}`", array_keys($data)));
    $placeholders = implode(', ', array_map(static fn (string $c): string => ":{$c}", array_keys($data)));
    $pdo->prepare("INSERT INTO `{$table}` ({$columns}) VALUES ({$placeholders})")->execute($data);
    $created['inserted']++;

    return (int) $pdo->lastInsertId();
};

/**
 * Make the demo timetable exactly `$slots`: update a slot that exists for the same
 * (assignment, weekday), insert a missing one, delete the rest. The deletion
 * matters — "today" moves, so yesterday's all-day lesson has to go.
 *
 * @param list<array{tca:int, room:int, dow:int, start:string, end:string}> $slots
 * @param list<int> $tcaIds every assignment the demo owns
 */
$syncSchedules = function (array $slots, array $tcaIds) use ($pdo, &$created): void {
    $find   = $pdo->prepare('SELECT `id` FROM `course_schedules` WHERE `teacher_class_assignment_id` = :tca AND `day_of_week` = :dow ORDER BY `id` LIMIT 1');
    $update = $pdo->prepare('UPDATE `course_schedules` SET `room_id` = :room, `start_time` = :start, `end_time` = :end WHERE `id` = :id');
    $insert = $pdo->prepare(
        'INSERT INTO `course_schedules` (`teacher_class_assignment_id`, `room_id`, `day_of_week`, `start_time`, `end_time`)
         VALUES (:tca, :room, :dow, :start, :end)'
    );

    $keep = [];
    foreach ($slots as $slot) {
        $find->execute(['tca' => $slot['tca'], 'dow' => $slot['dow']]);
        $id = $find->fetchColumn();

        if ($id !== false) {
            $update->execute(['room' => $slot['room'], 'start' => $slot['start'], 'end' => $slot['end'], 'id' => (int) $id]);
            $created['existing']++;
            $keep[] = (int) $id;
            continue;
        }

        $insert->execute($slot);
        $created['inserted']++;
        $keep[] = (int) $pdo->lastInsertId();
    }

    $pdo->exec(
        'DELETE FROM `course_schedules`
          WHERE `teacher_class_assignment_id` IN (' . implode(',', $tcaIds) . ')
            AND `id` NOT IN (' . implode(',', $keep) . ')'
    );
};

/** Link a user to a role (composite PK, so INSERT IGNORE is the idempotent form). */
$attachRole = function (int $userId, string $role) use ($pdo): void {
    $pdo->prepare(
        'INSERT IGNORE INTO `user_roles` (`user_id`, `role_id`)
         SELECT :uid, `id` FROM `roles` WHERE `name` = :role'
    )->execute(['uid' => $userId, 'role' => $role]);
};

$uuid = static function (): string {
    $d = random_bytes(16);
    $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
    $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);

    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
};

/**
 * Create (or find) a user. The Argon2id hash is computed HERE, at runtime.
 * is_active / is_approved are 1 so the account can log in immediately.
 */
$makeUser = function (string $email, string $first, string $last) use ($pdo, $uuid, $password, &$created): int {
    $select = $pdo->prepare('SELECT `id` FROM `users` WHERE `email` = :e LIMIT 1');
    $select->execute(['e' => $email]);
    $id = $select->fetchColumn();

    if ($id !== false) {
        $created['existing']++;

        return (int) $id;
    }

    $pdo->prepare(
        'INSERT INTO `users` (`uuid`, `email`, `password_hash`, `first_name`, `last_name`, `is_active`, `is_approved`)
         VALUES (:uuid, :email, :hash, :first, :last, 1, 1)'
    )->execute([
        'uuid'  => $uuid(),
        'email' => $email,
        'hash'  => password_hash($password, PASSWORD_ARGON2ID), // runtime hash — never stored in the repo
        'first' => $first,
        'last'  => $last,
    ]);
    $created['inserted']++;

    return (int) $pdo->lastInsertId();
};

$now = new DateTimeImmutable('now');

// ─── 1. institutional structure ─────────────────────────────────────────────

qrivo_info('Institutional structure');

$schoolId = $upsert('schools', ['code' => $dataset['school']['code']], $dataset['school']);
$facultyId = $upsert(
    'faculties',
    ['school_id' => $schoolId, 'code' => $dataset['faculty']['code']],
    $dataset['faculty'] + ['school_id' => $schoolId],
);
$departmentId = $upsert(
    'departments',
    ['faculty_id' => $facultyId, 'code' => $dataset['department']['code']],
    $dataset['department'] + ['faculty_id' => $facultyId],
);
$programId = $upsert(
    'programs',
    ['department_id' => $departmentId, 'code' => $dataset['program']['code']],
    $dataset['program'] + ['department_id' => $departmentId],
);

qrivo_ok("school #{$schoolId} → faculty #{$facultyId} → department #{$departmentId} → program #{$programId}");

// ─── 2. academic calendar (term must be ACTIVE for attendance) ──────────────

qrivo_info('Academic calendar');

$calendar = qrivo_demo_calendar($now);

// A demo database seeded in an earlier term already has a class attached to that
// term. Move the term forward in place rather than adding a second one: a second
// term would leave the old timetable on the teacher's dashboard.
$current = $pdo->prepare(
    'SELECT t.`id` AS term_id, t.`academic_year_id` AS year_id
       FROM `classes` c JOIN `academic_terms` t ON t.`id` = c.`academic_term_id`
      WHERE c.`program_id` = :program AND c.`name` = :name
      ORDER BY c.`id` LIMIT 1'
);
$current->execute(['program' => $programId, 'name' => $dataset['class']['name']]);
$current = $current->fetch() ?: null;

$yearByName = $pdo->prepare('SELECT `id` FROM `academic_years` WHERE `school_id` = :school AND `name` = :name');
$yearByName->execute(['school' => $schoolId, 'name' => $calendar['year']['name']]);
$yearId = $yearByName->fetchColumn();
if ($yearId === false && $current !== null) {
    $yearId = $current['year_id'];
}
$yearId = $yearId !== false
    ? (int) $yearId
    : $upsert('academic_years', ['school_id' => $schoolId, 'name' => $calendar['year']['name']], $calendar['year'] + ['school_id' => $schoolId]);

$termId = $current !== null
    ? (int) $current['term_id']
    : $upsert('academic_terms', ['academic_year_id' => $yearId, 'name' => $calendar['term']['name']], $calendar['term'] + ['academic_year_id' => $yearId]);

// The eligibility engine requires an ACTIVE term.
$pdo->prepare(
    'UPDATE `academic_years` SET `name` = :name, `start_date` = :start_date, `end_date` = :end_date, `is_active` = :is_active WHERE `id` = :id'
)->execute($calendar['year'] + ['id' => $yearId]);
$pdo->prepare(
    'UPDATE `academic_terms`
        SET `academic_year_id` = :year, `name` = :name, `term_number` = :term_number,
            `start_date` = :start_date, `end_date` = :end_date, `is_active` = :is_active
      WHERE `id` = :id'
)->execute($calendar['term'] + ['year' => $yearId, 'id' => $termId]);

qrivo_ok("academic year {$calendar['year']['name']} → term #{$termId} '{$calendar['term']['name']}' (ACTIVE)");

// ─── 3. rooms, courses, class ───────────────────────────────────────────────

qrivo_info('Rooms, courses and class');

$roomIds = [];
foreach ($dataset['rooms'] as $room) {
    $roomIds[] = $upsert('rooms', ['school_id' => $schoolId, 'code' => $room['code']], $room + ['school_id' => $schoolId]);
}

$courseIds = [];
foreach ($dataset['courses'] as $course) {
    $courseIds[$course['code']] = $upsert(
        'courses',
        ['department_id' => $departmentId, 'code' => $course['code']],
        $course + ['department_id' => $departmentId],
    );
}

$classId = $upsert(
    'classes',
    ['program_id' => $programId, 'academic_term_id' => $termId, 'name' => $dataset['class']['name']],
    $dataset['class'] + ['program_id' => $programId, 'academic_term_id' => $termId],
);

qrivo_ok(count($roomIds) . ' room(s), ' . count($courseIds) . " course(s), class #{$classId} '{$dataset['class']['name']}'");

// ─── 4. accounts ────────────────────────────────────────────────────────────

qrivo_info('User accounts (Argon2id hashed at runtime)');

/** @var list<array{email:string, role:string, name:string}> $logins */
$logins = [];

foreach ($dataset['staff'] as $person) {
    $userId = $makeUser($person['email'], $person['first_name'], $person['last_name']);
    $attachRole($userId, $person['role']);
    $logins[] = ['email' => $person['email'], 'role' => $person['role'], 'name' => $person['first_name'] . ' ' . $person['last_name']];
}

$teacherIds = [];
foreach ($dataset['teachers'] as $person) {
    $userId = $makeUser($person['email'], $person['first_name'], $person['last_name']);
    $attachRole($userId, 'TEACHER');
    $teacherIds[] = $upsert(
        'teachers',
        ['user_id' => $userId],
        [
            'user_id'         => $userId,
            'department_id'   => $departmentId,
            'employee_number' => $person['employee_number'],
        ],
    );
    $logins[] = ['email' => $person['email'], 'role' => 'TEACHER', 'name' => $person['first_name'] . ' ' . $person['last_name']];
}

$studentIds = [];
foreach ($dataset['students'] as $person) {
    $userId = $makeUser($person['email'], $person['first_name'], $person['last_name']);
    $attachRole($userId, 'STUDENT');
    $studentIds[] = $upsert(
        'students',
        ['user_id' => $userId],
        [
            'user_id'         => $userId,
            'program_id'      => $programId,
            'student_number'  => $person['student_number'],
            'enrollment_year' => $dataset['enrollment_year'],
        ],
    );
    $logins[] = ['email' => $person['email'], 'role' => 'STUDENT', 'name' => $person['first_name'] . ' ' . $person['last_name']];
}

qrivo_ok(count($dataset['staff']) . ' staff, ' . count($teacherIds) . ' teacher(s), ' . count($studentIds) . ' student(s)');

// ─── 5. assignments + schedules ─────────────────────────────────────────────

qrivo_info('Course assignments and schedules');

$tcaIds = [];

foreach ($dataset['assignments'] as $assignment) {
    $courseId  = $courseIds[$assignment['course']];
    $teacherId = $teacherIds[$assignment['teacher']];
    $roomId    = $roomIds[$assignment['room']];

    // class_courses — the course is taught to this class in this term
    $upsert(
        'class_courses',
        ['class_id' => $classId, 'course_id' => $courseId, 'academic_term_id' => $termId],
        ['class_id' => $classId, 'course_id' => $courseId, 'academic_term_id' => $termId],
    );

    // teacher_courses — the teacher is responsible for the course
    $upsert(
        'teacher_courses',
        ['teacher_id' => $teacherId, 'course_id' => $courseId, 'academic_term_id' => $termId],
        ['teacher_id' => $teacherId, 'course_id' => $courseId, 'academic_term_id' => $termId],
    );

    // teacher_class_assignments — the authorization record for starting attendance
    $tcaId = $upsert(
        'teacher_class_assignments',
        ['teacher_id' => $teacherId, 'class_id' => $classId, 'course_id' => $courseId, 'academic_term_id' => $termId],
        ['teacher_id' => $teacherId, 'class_id' => $classId, 'course_id' => $courseId, 'academic_term_id' => $termId],
    );

    $tcaIds[$assignment['course']] = $tcaId;
}

$assignments = array_column($dataset['assignments'], null, 'course');
$slots       = qrivo_demo_schedule($dataset['timetable'], $dataset['live_course'], $now);

$syncSchedules(
    array_map(static fn (array $slot): array => [
        'tca'   => $tcaIds[$slot['course']],
        'room'  => $roomIds[$assignments[$slot['course']]['room']],
        'dow'   => $slot['dow'],
        'start' => $slot['start'],
        'end'   => $slot['end'],
    ], $slots),
    array_values($tcaIds),
);

$live = current(array_filter($slots, static fn (array $slot): bool => $slot['live']));

qrivo_ok(count($tcaIds) . ' assignment(s), ' . count($slots) . ' weekly lesson(s)');

// ─── 6. student enrolment (+ the derived student_courses rows, DD-005) ──────

qrivo_info('Student enrolment');

$classCourseIds = $pdo->prepare('SELECT `course_id` FROM `class_courses` WHERE `class_id` = :c AND `academic_term_id` = :t');
$classCourseIds->execute(['c' => $classId, 't' => $termId]);
$enrolledCourseIds = array_map(static fn (array $r): int => (int) $r['course_id'], $classCourseIds->fetchAll());

foreach ($studentIds as $studentId) {
    $upsert(
        'student_class_assignments',
        ['student_id' => $studentId, 'class_id' => $classId, 'academic_term_id' => $termId],
        ['student_id' => $studentId, 'class_id' => $classId, 'academic_term_id' => $termId, 'enrolled_at' => $calendar['term']['start_date'] . ' 09:00:00'],
    );

    // student_courses is the denormalised membership lookup (DD-005) that the
    // challenge-response step 8 check reads. Keep it in sync with the class.
    foreach ($enrolledCourseIds as $courseId) {
        $upsert(
            'student_courses',
            ['student_id' => $studentId, 'course_id' => $courseId, 'academic_term_id' => $termId],
            ['student_id' => $studentId, 'course_id' => $courseId, 'class_id' => $classId, 'academic_term_id' => $termId],
        );
    }
}

qrivo_ok(count($studentIds) . ' student(s) enrolled in ' . count($enrolledCourseIds) . ' course(s) each');

// ─── 7. attendance history ──────────────────────────────────────────────────

qrivo_info('Attendance history (replacing whatever was there)');

$teacherUserIds = [];
foreach ($pdo->query('SELECT `id`, `user_id` FROM `teachers`')->fetchAll() as $row) {
    $teacherUserIds[(int) $row['id']] = (int) $row['user_id'];
}
$studentUserIds = [];
foreach ($pdo->query('SELECT `id`, `user_id` FROM `students`')->fetchAll() as $row) {
    $studentUserIds[(int) $row['id']] = (int) $row['user_id'];
}

$courses = [];
foreach ($dataset['assignments'] as $assignment) {
    $teacherId = $teacherIds[$assignment['teacher']];
    $courses[$assignment['course']] = [
        'course_id'       => $courseIds[$assignment['course']],
        'teacher_id'      => $teacherId,
        'teacher_user_id' => $teacherUserIds[$teacherId],
        'room_id'         => $roomIds[$assignment['room']],
    ];
}

$history = qrivo_demo_write_history($pdo, $dataset, [
    'now'      => $now,
    'class_id' => $classId,
    'term_id'  => $termId,
    'courses'  => $courses,
    'students' => array_map(static fn (int $id): array => ['id' => $id, 'user_id' => $studentUserIds[$id]], $studentIds),
    'emails'   => array_column($dataset['students'], 'email'),
    'uuid'     => $uuid,
]);

qrivo_ok("removed {$history['removed']} old session(s)" . ($history['closed'] > 0 ? ", closed {$history['closed']} active session(s) of other classes" : ''));
if ($history['unexplained'] > 0) {
    qrivo_ok("removed {$history['unexplained']} rehearsal change(s) without a reason from the audit trail");
}
qrivo_ok("created {$history['sessions']} closed session(s), {$history['records']} attendance record(s)");
qrivo_ok("created {$history['risks']} risk assessment(s), {$history['events']} security event(s)");

$active = (int) $pdo->query("SELECT COUNT(*) FROM `attendance_sessions` WHERE `status` = 'ACTIVE'")->fetchColumn();
if ($active !== 0) {
    qrivo_abort("{$active} attendance session(s) are still ACTIVE — the demo database is not clean.");
}
qrivo_ok('active sessions: 0');

// ─── summary ────────────────────────────────────────────────────────────────

qrivo_heading('Seeded accounts');
qrivo_line('  All accounts share the password from SEED_DEFAULT_PASSWORD in backend/.env.');
qrivo_line();

$w = 26;
qrivo_line('  ' . str_pad('E-MAIL', $w) . str_pad('ROLE', 14) . 'NAME');
qrivo_line('  ' . str_repeat('─', $w + 14 + 22));

foreach ($logins as $login) {
    qrivo_line('  ' . str_pad($login['email'], $w) . str_pad($login['role'], 14) . $login['name']);
}

qrivo_line();
qrivo_line('  structural rows inserted: ' . $created['inserted'] . ', already present: ' . $created['existing']);

$liveCourse = $courses[$live['course']];

qrivo_heading('Ready for the demo');
qrivo_line('  teacher : ' . $dataset['teachers'][$assignments[$live['course']]['teacher']]['email']);
qrivo_line('  course  : ' . $live['course'] . ' (id ' . $liveCourse['course_id'] . '), class ' . $dataset['class']['name'] . ' (id ' . $classId . ')');
qrivo_line('  open    : ' . $now->format('l j F Y') . ', ' . substr($live['start'], 0, 5) . '–' . substr($live['end'], 0, 5) . '  (this day only — run again on another day)');

qrivo_line();
qrivo_line(qrivo_paint('  Seeding complete.', 'green'));
qrivo_line();
