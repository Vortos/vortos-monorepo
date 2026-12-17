<?php

declare(strict_types=1);

namespace Vortos\Backup\Tests\Unit\Runtime;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use PHPUnit\Framework\TestCase;
use Vortos\Backup\Domain\BackupKind;
use Vortos\Backup\Domain\DatabaseEngine;
use Vortos\Backup\Event\BackupEvent;
use Vortos\Backup\Event\BackupEventSinkInterface;
use Vortos\Backup\Runtime\BackupLifecycleRunnerInterface;
use Vortos\Backup\Runtime\LifecycleOutcome;
use Vortos\Backup\Runtime\BackupWorker;
use Vortos\Backup\Runtime\InMemoryScheduleStateStore;
use Vortos\Backup\Runtime\ScheduleState;
use Vortos\Backup\Schedule\BackupSchedule;
use Vortos\Backup\Schedule\BackupScheduleType;

final class BackupWorkerTest extends TestCase
{
    public function test_fires_a_due_schedule_and_rebases_watermark(): void
    {
        $runner = new RecordingLifecycleRunner();
        $state = $this->warmStore('nightly', '2024-01-01 00:00:00');
        $worker = new BackupWorker(
            [$this->schedule('0 */6 * * *')],
            $runner,
            $state,
            $this->clock('2024-01-01 06:00:00'),
        );

        $log = $worker->tick($this->at('2024-01-01 06:00:00'));

        $this->assertCount(1, $runner->executed);
        $this->assertStringContainsString('fired', $log[0]['result']);
        // Re-based: not due again at the same minute.
        $again = $worker->tick($this->at('2024-01-01 06:00:00'));
        $this->assertSame([], $again);
        $this->assertCount(1, $runner->executed, 'must not double-fire within the same window');
    }

    /** RC-10: the stranded archive timer is woken on the tick, before any schedule, and a healthy one logs nothing. */
    public function test_each_tick_wakes_a_stranded_archive_timer_before_the_schedules(): void
    {
        $checkpoints = new \ArrayObject();
        $waker = static function (string $lastCheckpoint) use ($checkpoints): \Vortos\Backup\Pitr\CheckpointerWaker {
            $timers = new class ($lastCheckpoint) implements \Vortos\Backup\Pitr\CheckpointerTimersReaderInterface {
                public function __construct(private string $lastCheckpoint) {}

                public function read(): \Vortos\Backup\Pitr\CheckpointerTimers
                {
                    return new \Vortos\Backup\Pitr\CheckpointerTimers(true, 60, false, new DateTimeImmutable('2024-01-01 05:40:00 UTC'), new DateTimeImmutable($this->lastCheckpoint . ' UTC'));
                }
            };
            $archiver = new class implements \Vortos\Backup\DR\ArchiverStatusReaderInterface {
                public function read(): \Vortos\Backup\DR\ArchiverStatus
                {
                    return new \Vortos\Backup\DR\ArchiverStatus('000000010000000000000001', new DateTimeImmutable('2024-01-01 05:40:00 UTC'), null, null, '000000010000000000000002');
                }
            };
            $requester = new class ($checkpoints) implements \Vortos\Backup\Pitr\CheckpointRequesterInterface {
                public function __construct(private \ArrayObject $checkpoints) {}

                public function checkpoint(): void
                {
                    $this->checkpoints->append('CHECKPOINT');
                }
            };

            return new \Vortos\Backup\Pitr\CheckpointerWaker($timers, $archiver, $requester);
        };

        $stranded = new BackupWorker([$this->schedule('0 */6 * * *')], new RecordingLifecycleRunner(), $this->warmStore('nightly', '2024-01-01 00:00:00'), $this->clock('2024-01-01 06:00:00'), checkpointerWaker: $waker('2024-01-01 05:39:59'));
        $log = $stranded->tick($this->at('2024-01-01 06:00:00'));

        self::assertSame('archive-timeout-keeper', $log[0]['schedule']);
        self::assertStringContainsString('CHECKPOINT issued', $log[0]['result']);
        self::assertStringContainsString('fired', $log[1]['result'], 'the schedules still run in the same tick');
        self::assertCount(1, $checkpoints);

        $awake = new BackupWorker([], new RecordingLifecycleRunner(), new InMemoryScheduleStateStore(), $this->clock('2024-01-01 06:00:00'), checkpointerWaker: $waker('2024-01-01 05:45:00'));
        self::assertSame([], $awake->tick($this->at('2024-01-01 06:00:00')), 'an awake checkpointer is not reported every tick');
        self::assertCount(1, $checkpoints);
    }

    public function test_not_fired_before_due(): void
    {
        $runner = new RecordingLifecycleRunner();
        $worker = new BackupWorker(
            [$this->schedule('0 */6 * * *')],
            $runner,
            $this->warmStore('nightly', '2024-01-01 00:00:00'),
            $this->clock('2024-01-01 05:30:00'),
        );

        $worker->tick($this->at('2024-01-01 05:30:00'));

        $this->assertCount(0, $runner->executed);
    }

    /**
     * REGRESSION (prod incident 2026-07-07 → 07-22): a worker with no watermark must fire once and
     * establish one. Deriving a baseline from "now" instead made `nextDueAfter()` permanently future,
     * so the worker ticked silently for 15 days and took zero backups. Every pre-existing test in this
     * file passed `startedAt` explicitly, which is exactly why the cold path was never exercised.
     */
    public function test_cold_start_with_no_watermark_fires_immediately(): void
    {
        $runner = new RecordingLifecycleRunner();
        $state = new InMemoryScheduleStateStore();
        $worker = new BackupWorker(
            [$this->schedule('0 */6 * * *')],
            $runner,
            $state,
            // Deliberately a time that is NOT a cron occurrence: due-ness must come from the absent
            // watermark, not from happening to land on the cron minute.
            $this->clock('2024-01-01 03:17:00'),
        );

        $log = $worker->tick($this->at('2024-01-01 03:17:00'));

        $this->assertCount(1, $runner->executed, 'a cold start must run, not wait for the next cron');
        $this->assertStringContainsString('fired', $log[0]['result']);
        $this->assertEquals(
            $this->at('2024-01-01 03:17:00'),
            $state->get('nightly')->lastFiredAt,
            'the cold-start run must persist a watermark so the next tick is warm',
        );
    }

    /**
     * The deadlock itself: tick repeatedly on a cold store and assert it does not stay silent. Under
     * the old `$state->lastFiredAt ?? $now` baseline this loops forever with zero executions.
     */
    public function test_cold_start_does_not_deadlock_across_repeated_ticks(): void
    {
        $runner = new RecordingLifecycleRunner();
        $worker = new BackupWorker(
            [$this->schedule('0 */6 * * *')],
            $runner,
            new InMemoryScheduleStateStore(),
            $this->clock('2024-01-01 03:17:00'),
        );

        $t = $this->at('2024-01-01 03:17:00');
        for ($i = 0; $i < 20; $i++) {
            $worker->tick($t);
            $t = $t->modify('+30 seconds'); // the production tick interval
        }

        $this->assertCount(1, $runner->executed, 'exactly one cold-start run, then re-based and quiet');
    }

    /** A lost watermark (ephemeral state store) degrades to one extra run per restart — never silence. */
    public function test_lost_watermark_reruns_once_rather_than_going_silent(): void
    {
        $runner = new RecordingLifecycleRunner();
        $schedule = [$this->schedule('0 */6 * * *')];

        $w1 = new BackupWorker($schedule, $runner, new InMemoryScheduleStateStore(), $this->clock('2024-01-01 03:17:00'));
        $w1->tick($this->at('2024-01-01 03:17:00'));

        // "Container recreated": brand-new (empty) store, as if var/ was discarded.
        $w2 = new BackupWorker($schedule, $runner, new InMemoryScheduleStateStore(), $this->clock('2024-01-01 03:20:00'));
        $w2->tick($this->at('2024-01-01 03:20:00'));

        $this->assertCount(2, $runner->executed);
    }

    public function test_restart_does_not_double_fire_via_persisted_watermark(): void
    {
        $runner = new RecordingLifecycleRunner();
        $state = $this->warmStore('nightly', '2024-01-01 00:00:00'); // shared across "restarts"

        $w1 = new BackupWorker([$this->schedule('0 */6 * * *')], $runner, $state, $this->clock('2024-01-01 06:00:00'));
        $w1->tick($this->at('2024-01-01 06:00:00'));

        // "Restart": new worker, same store, same minute — must not re-fire.
        $w2 = new BackupWorker([$this->schedule('0 */6 * * *')], $runner, $state, $this->clock('2024-01-01 06:00:00'));
        $w2->tick($this->at('2024-01-01 06:00:00'));

        $this->assertCount(1, $runner->executed);
    }

    /**
     * A lost single-flight race must not consume the occurrence.
     *
     * This is the bug that cost production four days of logical backups. The base-backup program and
     * the worker's logical dump share one lock scope and both start with the container, so the dump
     * reliably loses the race on a cold start. That skip was reported as a completed occurrence, the
     * watermark advanced, and a six-hourly schedule then waited a full six hours — having backed up
     * nothing. Nothing failed, so nothing retried and no alarm had anything to fire on.
     */
    public function test_a_skipped_occurrence_does_not_advance_the_watermark(): void
    {
        $runner = new RecordingLifecycleRunner(skipTimes: 1);
        $state  = $this->warmStore('nightly', '2024-01-01 05:00:00');
        $worker = new BackupWorker(
            [$this->schedule('0 */6 * * *')],
            $runner,
            $state,
            $this->clock('2024-01-01 06:00:00'),
        );

        $log = $worker->tick($this->at('2024-01-01 06:00:00'));
        $this->assertStringContainsString('skipped', $log[0]['result']);
        $this->assertSame([], $runner->executed, 'Nothing was backed up.');

        // Still due on the very next tick — the occurrence is owed, not spent. Under the old
        // behaviour this returned nothing until midday.
        $log = $worker->tick($this->at('2024-01-01 06:00:30'));
        $this->assertStringContainsString('fired', $log[0]['result']);
        $this->assertSame(['nightly'], $runner->executed);
    }

    /** A skip is not a failure: it must not consume the retry budget or raise a dead-man alert. */
    public function test_a_skipped_occurrence_is_not_counted_as_a_failure(): void
    {
        $runner = new RecordingLifecycleRunner(skipTimes: 5);
        $events = new RecordingEventSink();
        $state  = $this->warmStore('nightly', '2024-01-01 05:00:00');
        $worker = new BackupWorker(
            [$this->schedule('0 */6 * * *')],
            $runner,
            $state,
            $this->clock('2024-01-01 06:00:00'),
            events: $events,
            maxRetries: 3,
        );

        foreach (['06:00:00', '06:00:30', '06:01:00', '06:01:30', '06:02:00'] as $t) {
            $log = $worker->tick($this->at('2024-01-01 ' . $t));
            $this->assertStringContainsString('skipped', $log[0]['result']);
        }

        $this->assertSame([], $events->events, 'A held lock is not a broken backup — no alert.');
        $this->assertSame(5, $runner->calls, 'Every tick retried rather than backing off.');
    }

    public function test_failure_backs_off_then_retries(): void
    {
        $runner = new RecordingLifecycleRunner(failTimes: 1);
        $state = $this->warmStore('nightly', '2024-01-01 05:00:00');
        $worker = new BackupWorker(
            [$this->schedule('0 * * * *')],
            $runner,
            $state,
            $this->clock('2024-01-01 06:00:00'),
            baseBackoffSeconds: 30,
        );

        // First tick: fails, schedules a retry.
        $log = $worker->tick($this->at('2024-01-01 06:00:00'));
        $this->assertStringContainsString('failed (attempt 1', $log[0]['result']);

        // Within the backoff window: skipped.
        $this->assertSame([], $worker->tick($this->at('2024-01-01 06:00:10')));

        // After backoff: retried and succeeds.
        $log = $worker->tick($this->at('2024-01-01 06:00:40'));
        $this->assertStringContainsString('fired', $log[0]['result']);
        $this->assertSame(2, $runner->calls);
    }

    public function test_exhausted_retries_emit_a_failure_alert_and_give_up(): void
    {
        $runner = new RecordingLifecycleRunner(failTimes: 100);
        $events = new RecordingEventSink();
        $worker = new BackupWorker(
            [$this->schedule('0 * * * *')],
            $runner,
            $this->warmStore('nightly', '2024-01-01 05:00:00'),
            $this->clock('2024-01-01 06:00:00'),
            events: $events,
            maxRetries: 3,
            baseBackoffSeconds: 1,
        );

        // Drive ticks past the backoff windows until retries exhaust.
        $t = $this->at('2024-01-01 06:00:00');
        for ($i = 0; $i < 3; $i++) {
            $worker->tick($t);
            $t = $t->modify('+10 minutes');
        }

        $this->assertNotEmpty($events->events);
        $this->assertSame(BackupEvent::TYPE_FAILED, $events->events[array_key_last($events->events)]->type);
    }

    /**
     * 2026-11-15: a full landed, a later step failed, the retry took a second full. Every attempt at one
     * occurrence names that occurrence, so the runner can see the backup is already there; and each
     * failure's reason is kept in the database, because the logs that held it are kept for 14 days.
     */
    public function test_every_attempt_names_the_same_occurrence_and_each_failure_is_recorded(): void
    {
        $runner = new RecordingLifecycleRunner(failTimes: 2);
        $failures = new RecordingFailureLog();
        $worker = new BackupWorker(
            [$this->schedule('30 2 * * 0')],
            $runner,
            $this->warmStore('nightly', '2026-11-08 02:30:00'),
            $this->clock('2026-11-15 02:30:00'),
            maxRetries: 5,
            baseBackoffSeconds: 1,
            failures: $failures,
        );

        $t = $this->at('2026-11-15 02:30:00');
        for ($i = 0; $i < 3; $i++) {
            $worker->tick($t);
            $t = $t->modify('+5 minutes');
        }

        self::assertSame(3, $runner->calls);
        self::assertSame(
            ['2026-11-15 02:30', '2026-11-15 02:30', '2026-11-15 02:30'],
            array_map(static fn (?DateTimeImmutable $o): string => $o?->format('Y-m-d H:i') ?? 'none', $runner->occurrences),
        );
        self::assertCount(2, $failures->rows);
        self::assertSame([1, 2], array_map(static fn ($f): int => $f->attempt, $failures->rows));
        self::assertSame('boom', $failures->rows[0]->error);
        self::assertSame('2026-11-15 02:30', $failures->rows[0]->occurrence?->format('Y-m-d H:i'));
        self::assertFalse($failures->rows[1]->gaveUp);
    }

    public function test_the_attempt_that_exhausts_the_retries_is_recorded_as_given_up(): void
    {
        $failures = new RecordingFailureLog();
        $worker = new BackupWorker([$this->schedule('0 */6 * * *')], new RecordingLifecycleRunner(failTimes: 99), $this->warmStore('nightly', '2024-01-01 00:00:00'), $this->clock('2024-01-01 06:00:00'), maxRetries: 2, baseBackoffSeconds: 1, failures: $failures);

        $worker->tick($this->at('2024-01-01 06:00:00'));
        $worker->tick($this->at('2024-01-01 06:10:00'));

        self::assertSame([false, true], array_map(static fn ($f): bool => $f->gaveUp, $failures->rows));
    }

    public function test_a_failure_log_that_cannot_write_never_stops_the_worker(): void
    {
        $log = new class implements \Vortos\Backup\Runtime\BackupRunFailureLogInterface {
            public function record(\Vortos\Backup\Runtime\BackupRunFailure $failure): void { throw new \RuntimeException('database down'); }
            public function recent(int $limit, ?DateTimeImmutable $since = null): array { return []; }
        };
        $worker = new BackupWorker([$this->schedule('0 */6 * * *')], new RecordingLifecycleRunner(failTimes: 1), $this->warmStore('nightly', '2024-01-01 00:00:00'), $this->clock('2024-01-01 06:00:00'), failures: $log);

        $result = $worker->tick($this->at('2024-01-01 06:00:00'));

        self::assertStringContainsString('failed (attempt 1', $result[0]['result']);
    }

    public function test_a_cold_start_has_no_occurrence_to_name(): void
    {
        $runner = new RecordingLifecycleRunner();
        (new BackupWorker([$this->schedule('0 */6 * * *')], $runner, new InMemoryScheduleStateStore(), $this->clock('2024-01-01 06:00:00')))->tick($this->at('2024-01-01 06:00:00'));

        self::assertSame([null], $runner->occurrences);
    }

    /** A store already carrying a watermark — i.e. the warm path, where cron timing governs. */
    private function warmStore(string $scheduleName, string $lastFiredAt): InMemoryScheduleStateStore
    {
        $store = new InMemoryScheduleStateStore();
        $store->put($scheduleName, new ScheduleState(lastFiredAt: $this->at($lastFiredAt)));

        return $store;
    }

    private function schedule(string $cron): BackupSchedule
    {
        return new BackupSchedule('nightly', DatabaseEngine::Postgres, BackupKind::LogicalFull, 'production', $cron, BackupScheduleType::Backup);
    }

    private function clock(string $s): ClockInterface
    {
        return new class($this->at($s)) implements ClockInterface {
            public function __construct(private readonly DateTimeImmutable $now) {}
            public function now(): DateTimeImmutable { return $this->now; }
        };
    }

    private function at(string $s): DateTimeImmutable
    {
        return new DateTimeImmutable($s, new DateTimeZone('UTC'));
    }
}

final class RecordingLifecycleRunner implements BackupLifecycleRunnerInterface
{
    /** @var list<string> */
    public array $executed = [];
    public int $calls = 0;
    /** @var list<?DateTimeImmutable> the occurrence each call was for */
    public array $occurrences = [];

    /** @param int $skipTimes leading occurrences that lose the single-flight race and do no work */
    public function __construct(private int $failTimes = 0, private int $skipTimes = 0) {}

    public function execute(BackupSchedule $schedule, ?DateTimeImmutable $occurrence = null): LifecycleOutcome
    {
        $this->calls++;
        $this->occurrences[] = $occurrence;
        if ($this->failTimes > 0) {
            $this->failTimes--;
            throw new \RuntimeException('boom');
        }
        if ($this->skipTimes > 0) {
            $this->skipTimes--;

            return LifecycleOutcome::skipped('skipped: lock held');
        }
        $this->executed[] = $schedule->name;

        return LifecycleOutcome::completed('ok');
    }
}

final class RecordingFailureLog implements \Vortos\Backup\Runtime\BackupRunFailureLogInterface
{
    /** @var list<\Vortos\Backup\Runtime\BackupRunFailure> */
    public array $rows = [];

    public function record(\Vortos\Backup\Runtime\BackupRunFailure $failure): void
    {
        $this->rows[] = $failure;
    }

    public function recent(int $limit, ?DateTimeImmutable $since = null): array
    {
        return array_reverse($this->rows);
    }
}

final class RecordingEventSink implements BackupEventSinkInterface
{
    /** @var list<BackupEvent> */
    public array $events = [];

    public function emit(BackupEvent $event): void
    {
        $this->events[] = $event;
    }
}
