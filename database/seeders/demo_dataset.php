<?php

declare(strict_types=1);

/**
 * QRIVO — demo dataset definition (structure only, NO secrets).
 *
 * Consumed by backend/scripts/seed.php, which does the inserting and generates
 * every `password_hash` at runtime with PASSWORD_ARGON2ID. There is deliberately
 * no password, hash, token or key in this file — the demo password comes from
 * `SEED_DEFAULT_PASSWORD` in backend/.env (gitignored).
 *
 * The shape mirrors database/docs/TABLES.md. Nothing here changes the schema.
 */

return [
    'school'     => ['name' => 'QRIVO Demo University',      'code' => 'QDU'],
    'faculty'    => ['name' => 'Faculty of Engineering',     'code' => 'ENG'],
    'department' => ['name' => 'Computer Engineering',       'code' => 'CENG'],
    'program'    => ['name' => 'Computer Engineering BSc',   'code' => 'CENG-BSC', 'duration_years' => 4],

    // The academic year and term are NOT listed here: they are derived from the day
    // the seeder runs (qrivo_demo_calendar), so this file never goes out of date.

    'rooms' => [
        ['name' => 'Lecture Hall A', 'code' => 'A-101', 'capacity' => 120],
        ['name' => 'Lab B',          'code' => 'B-205', 'capacity' => 40],
    ],

    'courses' => [
        ['name' => 'Data Structures',        'code' => 'CENG201', 'credit_hours' => 5],
        ['name' => 'Discrete Mathematics',   'code' => 'CENG203', 'credit_hours' => 3],
        ['name' => 'Operating Systems',      'code' => 'CENG301', 'credit_hours' => 4],
        ['name' => 'Database Systems',       'code' => 'CENG305', 'credit_hours' => 4],
    ],

    'class' => ['name' => 'CENG-2A', 'grade_level' => 2],

    // Privileged accounts. `role` maps to the seeded `roles` rows.
    'staff' => [
        ['email' => 'superadmin@qrivo.local', 'first_name' => 'Sena',  'last_name' => 'Yilmaz',  'role' => 'SUPER_ADMIN'],
        ['email' => 'admin@qrivo.local',      'first_name' => 'Adem',  'last_name' => 'Kaya',    'role' => 'ADMIN'],
    ],

    // Teachers get a `teachers` profile row in addition to the TEACHER role.
    'teachers' => [
        ['email' => 'teacher1@qrivo.local', 'first_name' => 'Elif',  'last_name' => 'Demir',  'employee_number' => 'EMP-1001'],
        ['email' => 'teacher2@qrivo.local', 'first_name' => 'Murat', 'last_name' => 'Aydin',  'employee_number' => 'EMP-1002'],
    ],

    // 12 students — all enrolled in the single demo class.
    'students' => [
        ['email' => 'student01@qrivo.local', 'first_name' => 'Ayse',    'last_name' => 'Celik',    'student_number' => 'STU-2025-001'],
        ['email' => 'student02@qrivo.local', 'first_name' => 'Burak',   'last_name' => 'Sahin',    'student_number' => 'STU-2025-002'],
        ['email' => 'student03@qrivo.local', 'first_name' => 'Ceren',   'last_name' => 'Ozturk',   'student_number' => 'STU-2025-003'],
        ['email' => 'student04@qrivo.local', 'first_name' => 'Deniz',   'last_name' => 'Arslan',   'student_number' => 'STU-2025-004'],
        ['email' => 'student05@qrivo.local', 'first_name' => 'Emre',    'last_name' => 'Dogan',    'student_number' => 'STU-2025-005'],
        ['email' => 'student06@qrivo.local', 'first_name' => 'Fatma',   'last_name' => 'Kilic',    'student_number' => 'STU-2025-006'],
        ['email' => 'student07@qrivo.local', 'first_name' => 'Gokhan',  'last_name' => 'Aslan',    'student_number' => 'STU-2025-007'],
        ['email' => 'student08@qrivo.local', 'first_name' => 'Hande',   'last_name' => 'Yildiz',   'student_number' => 'STU-2025-008'],
        ['email' => 'student09@qrivo.local', 'first_name' => 'Ibrahim', 'last_name' => 'Korkmaz',  'student_number' => 'STU-2025-009'],
        ['email' => 'student10@qrivo.local', 'first_name' => 'Jale',    'last_name' => 'Erdogan',  'student_number' => 'STU-2025-010'],
        ['email' => 'student11@qrivo.local', 'first_name' => 'Kemal',   'last_name' => 'Polat',    'student_number' => 'STU-2025-011'],
        ['email' => 'student12@qrivo.local', 'first_name' => 'Leyla',   'last_name' => 'Simsek',   'student_number' => 'STU-2025-012'],
    ],

    'enrollment_year' => 2025,

    // Course → teacher wiring. `teacher` and `room` are indexes into the lists above.
    'assignments' => [
        ['course' => 'CENG201', 'teacher' => 0, 'room' => 0],
        ['course' => 'CENG301', 'teacher' => 0, 'room' => 1],
        ['course' => 'CENG305', 'teacher' => 1, 'room' => 1],
        ['course' => 'CENG203', 'teacher' => 0, 'room' => 0],
    ],

    // The normal week (`dow`: 0 = Monday … 6 = Sunday). The past sessions follow it.
    // On the day the seeder runs, that day's lessons give way to `live_course`, open
    // 08:00–18:00: the scheduling rules forbid overlapping lessons for one teacher
    // or one room, so an all-day lesson has to be the only one.
    'timetable' => [
        ['course' => 'CENG201', 'dow' => 0, 'start' => '09:00:00', 'end' => '11:00:00'],
        ['course' => 'CENG305', 'dow' => 0, 'start' => '13:00:00', 'end' => '15:00:00'],
        ['course' => 'CENG203', 'dow' => 1, 'start' => '10:00:00', 'end' => '12:00:00'],
        ['course' => 'CENG301', 'dow' => 2, 'start' => '13:00:00', 'end' => '15:00:00'],
        ['course' => 'CENG201', 'dow' => 3, 'start' => '09:00:00', 'end' => '11:00:00'],
        ['course' => 'CENG305', 'dow' => 4, 'start' => '09:00:00', 'end' => '11:00:00'],
        ['course' => 'CENG301', 'dow' => 4, 'start' => '13:00:00', 'end' => '15:00:00'],
    ],
    'live_course' => 'CENG201',

    // Percentage of lessons each student misses or is late for, in `students` order.
    // All different, so no two rows of a report look the same.
    'missed_percent' => [5, 25, 0, 40, 10, 55, 15, 30, 20, 45, 65, 35],

    // Reasons a teacher gives for a manual change. LATE is always one of these: a QR
    // scan can only produce PRESENT, so in QRIVO "late" is a teacher's decision.
    'late_reasons' => [
        'Derse 15 dakika geç geldi.',
        'Ulaşım gecikmesi nedeniyle geç katıldı.',
        'Önceki sınavı uzadığı için geç geldi.',
        'Yoklama kapanmadan hemen önce sınıfa girdi.',
    ],

    /*
     * Individual cases placed on top of that. `student` is an index into `students`;
     * `nth` picks that student's nth most recent lesson with a fitting outcome.
     *   manual   — the phone could not scan; the teacher marks PRESENT by hand
     *   accepted — risk signals fired, attendance still accepted (LOW / MEDIUM)
     *   resolved — HIGH risk, held for review, then confirmed by the teacher
     *   rejected — HIGH risk, held for review, then marked ABSENT by the teacher
     *   blocked  — BLOCKED; the student ends the lesson absent
     * Levels are computed from the signals with the default risk policy. No record is
     * left in review: the reports have no column for it, so rows would not add up.
     */
    'cases' => [
        ['kind' => 'manual',   'student' => 2,  'nth' => 3, 'reason' => 'Telefonunun şarjı bitti, sınıfta olduğu görüldü.'],
        ['kind' => 'manual',   'student' => 7,  'nth' => 2, 'reason' => 'Kamera QR kodu okuyamadı, kimliği kontrol edildi.'],
        ['kind' => 'manual',   'student' => 9,  'nth' => 4, 'reason' => 'Telefonunu evde unuttu, sınıfta olduğu görüldü.'],
        ['kind' => 'accepted', 'student' => 4,  'nth' => 5, 'signals' => ['NEW_DEVICE']],
        ['kind' => 'accepted', 'student' => 1,  'nth' => 2, 'signals' => ['MULTIPLE_DEVICE_ACTIVITY']],
        ['kind' => 'accepted', 'student' => 6,  'nth' => 4, 'signals' => ['MULTIPLE_DEVICE_ACTIVITY', 'EXPIRED_QR']],
        ['kind' => 'resolved', 'student' => 8,  'nth' => 3, 'signals' => ['REPLAY_ATTEMPT'], 'reason' => 'Aynı QR iki kez gönderilmiş, sınıfta olduğu doğrulandı.'],
        ['kind' => 'rejected', 'student' => 3,  'nth' => 1, 'signals' => ['REPLAY_ATTEMPT', 'EXPIRED_QR'], 'reason' => 'QR ekran görüntüsünden okutulmuş, öğrenci sınıfta değildi.'],
        ['kind' => 'blocked',  'student' => 10, 'nth' => 2, 'signals' => ['REPLAY_ATTEMPT', 'MULTIPLE_DEVICE_ACTIVITY', 'EXPIRED_QR']],
    ],

    // A run of wrong passwords against one account that the demo itself never uses,
    // from an address reserved for documentation (RFC 5737), two evenings ago.
    'login_streak' => ['student' => 10, 'ip' => '203.0.113.45', 'days_ago' => 2, 'time' => '22:14:05'],

    /*
     * An ordinary evening before the seed day, so the "last 24 hours" of the security
     * console is not empty on the morning of a demo. Type, severity and details are
     * what the application itself records for these situations. The actor is either a
     * `student` or the teacher of a course (`teacher_of`).
     *
     * Times stay between 18:00 and 23:00: later than 18:00 so they are still inside
     * the 24 hours when today's lesson ends, earlier than 23:00 so they are over even
     * if the seeder runs just after midnight. No QR event may be added here: the risk
     * engine looks back at those when it scores a live scan.
     */
    'evening_events' => [
        ['time' => '19:12:20', 'student' => 5, 'ip' => '198.51.100.27', 'type' => 'LOGIN_FAILURE', 'severity' => 'MEDIUM', 'details' => ['reason' => 'invalid_credentials']],
        ['time' => '19:12:43', 'student' => 5, 'ip' => '198.51.100.27', 'type' => 'LOGIN_FAILURE', 'severity' => 'MEDIUM', 'details' => ['reason' => 'invalid_credentials']],
        ['time' => '20:05:11', 'student' => 4, 'ip' => '198.51.100.64', 'type' => 'NEW_DEVICE', 'severity' => 'LOW', 'details' => ['stage' => 'login', 'reason' => 'new_device_fingerprint']],
        ['time' => '20:48:36', 'student' => 7, 'ip' => '198.51.100.112', 'type' => 'UNAUTHORIZED_ACCESS', 'severity' => 'MEDIUM', 'details' => ['action' => 'view security events', 'actor_roles' => ['STUDENT'], 'required_permission' => 'security.event.view']],
        // A teacher opened a colleague's session; `session_of` becomes its id.
        ['time' => '21:26:02', 'teacher_of' => 'CENG305', 'ip' => '198.51.100.80', 'type' => 'IDOR_ATTEMPT', 'severity' => 'HIGH', 'details' => ['action' => 'view live attendance'], 'session_of' => 'CENG201'],
        ['time' => '21:55:49', 'student' => 1, 'ip' => '198.51.100.31', 'type' => 'NEW_DEVICE', 'severity' => 'LOW', 'details' => ['stage' => 'login', 'reason' => 'new_device_fingerprint']],
        ['time' => '22:17:30', 'student' => 6, 'ip' => '198.51.100.146', 'type' => 'SUSPICIOUS_DEVICE', 'severity' => 'MEDIUM', 'details' => ['stage' => 'login', 'reason' => 'multiple_active_sessions', 'active_sessions' => 6, 'ceiling' => 5]],
    ],
];
