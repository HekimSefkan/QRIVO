<?php

declare(strict_types=1);

namespace QRIVO\Tests\Unit\Scripts;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QRIVO\Application\Service\Security\RiskScoringService;
use QRIVO\Domain\Enum\SecurityEventType;

require_once __DIR__ . '/../../../scripts/_demo_history.php';

/**
 * The demo seeder derives every date from the day it runs. These tests pin the
 * parts that would only fail on some days: weekday, term and midnight boundaries.
 */
final class DemoHistoryTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function dataset(): array
    {
        return require __DIR__ . '/../../../../database/seeders/demo_dataset.php';
    }

    /** @return iterable<string, array{string}> */
    public static function moments(): iterable
    {
        foreach (['Monday' => '14', 'Tuesday' => '15', 'Wednesday' => '16', 'Thursday' => '17', 'Friday' => '18', 'Saturday' => '19', 'Sunday' => '20'] as $name => $day) {
            yield "{$name} morning" => ["2026-12-{$day} 08:30:00"];
        }
        yield 'just after midnight' => ['2027-01-01 00:00:10'];
        yield 'just before midnight' => ['2026-12-31 23:59:50'];
        yield 'evening' => ['2027-03-03 21:10:00'];
        yield 'first day of the autumn term' => ['2026-09-01 09:00:00'];
        yield 'first day of the spring term' => ['2027-02-01 09:00:00'];
        yield 'leap day' => ['2028-02-29 12:00:00'];
    }

    #[DataProvider('moments')]
    public function testTodaysLessonCoversTheWorkingDayAndTheCurrentTime(string $moment): void
    {
        $now     = new DateTimeImmutable($moment);
        $dataset = self::dataset();
        $slots   = qrivo_demo_schedule($dataset['timetable'], $dataset['live_course'], $now);
        $today   = array_values(array_filter($slots, static fn (array $s): bool => $s['dow'] === (int) $now->format('N') - 1));

        // One lesson only: overlapping lessons break the scheduling rules.
        self::assertCount(1, $today);
        self::assertTrue($today[0]['live']);
        self::assertLessThanOrEqual('08:00:00', $today[0]['start']);
        self::assertGreaterThanOrEqual('18:00:00', $today[0]['end']);
        self::assertLessThanOrEqual($now->format('H:i:s'), $today[0]['start']);
        self::assertGreaterThan($now->format('H:i:s'), $today[0]['end']);
    }

    public function testWorkingHoursAlwaysGiveTheSameWindow(): void
    {
        $dataset = self::dataset();
        foreach (['08:00:00', '09:00:00', '12:34:56', '17:00:00', '17:59:59'] as $time) {
            $slots = qrivo_demo_schedule($dataset['timetable'], $dataset['live_course'], new DateTimeImmutable("2026-12-30 {$time}"));
            $live  = end($slots);
            self::assertSame(['08:00:00', '18:00:00'], [$live['start'], $live['end']], $time);
        }
    }

    #[DataProvider('moments')]
    public function testHistoryIsPastFullAndInsideTheTerm(string $moment): void
    {
        $now     = new DateTimeImmutable($moment);
        $dataset = self::dataset();
        $plan    = qrivo_demo_plan($dataset, $now);
        $term    = qrivo_demo_calendar($now)['term'];

        self::assertCount(4 * count($dataset['timetable']), $plan);
        foreach ($plan as $lesson) {
            self::assertLessThan($now->format('Y-m-d'), $lesson['start']->format('Y-m-d'));
            self::assertGreaterThanOrEqual($term['start_date'], $lesson['start']->format('Y-m-d'));
            self::assertCount(count($dataset['students']), $lesson['outcomes']);
        }
        self::assertGreaterThanOrEqual($now->format('Y-m-d'), $term['end_date']);
        self::assertEquals($plan, qrivo_demo_plan($dataset, $now), 'the plan must be repeatable');
    }

    #[DataProvider('moments')]
    public function testStudentsOfTheLiveTeacherAllHaveDifferentPercentages(string $moment): void
    {
        $dataset = self::dataset();
        $teacher = array_column($dataset['assignments'], 'teacher', 'course');
        $present = array_fill(0, count($dataset['students']), 0);
        $seen    = [];

        foreach (qrivo_demo_plan($dataset, new DateTimeImmutable($moment)) as $lesson) {
            foreach ($lesson['outcomes'] as $student => $outcome) {
                $seen[$outcome['status']] = true;
                if ($outcome['source'] === 'MANUAL') {
                    self::assertNotSame('', $outcome['reason']);
                }
                if ($teacher[$lesson['course']] === $teacher[$dataset['live_course']] && $outcome['status'] === 'PRESENT') {
                    $present[$student]++;
                }
            }
        }

        self::assertCount(count($present), array_unique($present));
        self::assertEqualsCanonicalizing(['PRESENT', 'LATE', 'ABSENT'], array_keys($seen));
    }

    public function testCasesReachTheIntendedRiskLevels(): void
    {
        $levels = [];
        foreach (self::dataset()['cases'] as $case) {
            if (isset($case['signals'])) {
                $levels[$case['kind']][] = qrivo_demo_risk($case['signals'])['level']->value;
            }
        }

        self::assertSame(
            ['accepted' => ['LOW', 'MEDIUM', 'MEDIUM'], 'resolved' => ['HIGH'], 'rejected' => ['HIGH'], 'blocked' => ['BLOCKED']],
            $levels,
        );
    }

    #[DataProvider('moments')]
    public function testEveningEventsStayInTheLast24HoursUntilTheLessonEnds(string $moment): void
    {
        $now     = new DateTimeImmutable($moment);
        $dataset = self::dataset();
        $dayEnd  = new DateTimeImmutable($now->format('Y-m-d') . ' 18:00:00');

        self::assertNotEmpty($dataset['evening_events']);
        foreach ($dataset['evening_events'] as $event) {
            $at = qrivo_demo_moment($now, 1, $event['time']);
            self::assertGreaterThan($dayEnd->modify('-24 hours'), $at, $event['time']);
            // Past the 15-minute look-back of the login rate limit and the risk engine.
            self::assertLessThan($now->modify('-15 minutes'), $at, $event['time']);
        }
    }

    public function testEveningEventsAreRealTypesAndCannotAffectALiveScan(): void
    {
        $dataset   = self::dataset();
        $teacherOf = array_column($dataset['assignments'], 'teacher', 'course');
        $riskTypes = (new \ReflectionClassConstant(RiskScoringService::class, 'HISTORY_MAP'))->getValue();
        $severities = [];

        foreach ($dataset['evening_events'] as $event) {
            self::assertNotNull(SecurityEventType::tryFrom($event['type']), $event['type']);
            self::assertArrayNotHasKey($event['type'], $riskTypes);
            self::assertStringStartsWith('198.51.100.', $event['ip'], 'documentation addresses only (RFC 5737)');
            self::assertTrue(isset($event['student']) xor isset($event['teacher_of']));
            // student01 holds the phone in the demo and student12 is for rehearsing.
            self::assertNotContains($event['student'] ?? null, [0, 11]);
            if (isset($event['session_of'])) {
                self::assertNotSame($teacherOf[$event['teacher_of']], $teacherOf[$event['session_of']]);
            }
            $severities[$event['severity']] = true;
        }

        self::assertEqualsCanonicalizing(['LOW', 'MEDIUM', 'HIGH'], array_keys($severities));
    }

    #[DataProvider('terms')]
    public function testCalendarFollowsTheDate(string $day, string $year, string $term): void
    {
        $calendar = qrivo_demo_calendar(new DateTimeImmutable($day));
        self::assertSame([$year, $term], [$calendar['year']['name'], $calendar['term']['name']]);
    }

    /** @return iterable<array{string, string, string}> */
    public static function terms(): iterable
    {
        yield ['2026-12-30', '2026-2027', 'Fall 2026'];
        yield ['2027-01-15', '2026-2027', 'Fall 2026'];
        yield ['2027-02-01', '2026-2027', 'Spring 2027'];
        yield ['2027-08-31', '2026-2027', 'Spring 2027'];
        yield ['2027-09-01', '2027-2028', 'Fall 2027'];
    }
}
