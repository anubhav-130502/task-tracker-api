<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Helpers\UserClock;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;
use Tests\DatabaseTestCase;

/**
 * "Overdue" follows each user's own calendar day, not the server's UTC one.
 *
 * Two users at opposite ends of the clock - Pacific/Kiritimati (UTC+14) and
 * Pacific/Pago_Pago (UTC-11) - are always 25 hours apart, so their local
 * dates ALWAYS differ, whatever time the suite runs. A task due on
 * Kiritimati's yesterday is therefore overdue for the Kiritimati user and
 * never for the Pago Pago one.
 */
final class UserTimezoneTest extends DatabaseTestCase
{
    private const AHEAD  = 'Pacific/Kiritimati';
    private const BEHIND = 'Pacific/Pago_Pago';

    /** @return array{0: array<string, string>, 1: int} */
    private function userIn(string $timezone, string $email): array
    {
        $id = $this->createUser($email, 'manager');
        $this->pdo()->prepare('UPDATE users SET timezone = :tz WHERE id = :id')->execute(['tz' => $timezone, 'id' => $id]);

        return [$this->bearer($this->login($email)['access_token']), $id];
    }

    private function aheadYesterday(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone(self::AHEAD)))->modify('-1 day')->format('Y-m-d');
    }

    /** @param array<string, string> $headers */
    private function taskDueAheadYesterday(array $headers, int $ownerId, string $code): void
    {
        $project = $this->createProject($ownerId, $code);
        $board   = $this->createBoard($project);

        $response = $this->request('POST', "/api/v1/boards/{$board}/tasks", [
            'title'       => 'Due yesterday in Kiritimati',
            'assignee_id' => $ownerId,
            'due_date'    => $this->aheadYesterday(),
        ], $headers);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }

    /** @param array<string, string> $headers */
    private function dashboardOverdue(array $headers): int
    {
        return (int) $this->decode($this->request('GET', '/api/v1/dashboard', null, $headers))['data']['counts']['overdue'];
    }

    /** @param array<string, string> $headers */
    private function overdueReportTotal(array $headers): int
    {
        return (int) $this->decode($this->request('GET', '/api/v1/reports/overdue-tasks', null, $headers))['data']['pagination']['total'];
    }

    public function testOverdueFollowsTheUsersOwnCalendarDay(): void
    {
        [$ahead, $aheadId]   = $this->userIn(self::AHEAD, 'ahead@example.test');
        [$behind, $behindId] = $this->userIn(self::BEHIND, 'behind@example.test');

        $this->taskDueAheadYesterday($ahead, $aheadId, 'AHD');
        $this->taskDueAheadYesterday($behind, $behindId, 'BHD');

        self::assertSame(1, $this->dashboardOverdue($ahead));
        self::assertSame(0, $this->dashboardOverdue($behind));

        self::assertSame(1, $this->overdueReportTotal($ahead));
        self::assertSame(0, $this->overdueReportTotal($behind));
    }

    public function testTheCompletedTrendEndsOnTheUsersToday(): void
    {
        [$ahead] = $this->userIn(self::AHEAD, 'ahead@example.test');

        $trend = $this->decode($this->request('GET', '/api/v1/dashboard', null, $ahead))['data']['charts']['completed_trend'];

        $aheadToday = (new DateTimeImmutable('now', new DateTimeZone(self::AHEAD)))->format('Y-m-d');
        self::assertSame($aheadToday, $trend[count($trend) - 1]['date']);
    }

    public function testUserClockFallsBackToUtcForAnUnknownZone(): void
    {
        $user = User::fromArray([
            'id' => 1, 'uuid' => 'u', 'role_id' => 1, 'first_name' => 'A', 'last_name' => 'B',
            'email' => 'a@b.test', 'status' => 'active', 'timezone' => 'Not/AZone',
        ]);

        $now = new DateTimeImmutable('2026-03-01 23:30:00', new DateTimeZone('UTC'));

        self::assertSame('2026-03-01', UserClock::today($user, $now));
        self::assertSame('+00:00', UserClock::utcOffset($user, $now));
    }
}
