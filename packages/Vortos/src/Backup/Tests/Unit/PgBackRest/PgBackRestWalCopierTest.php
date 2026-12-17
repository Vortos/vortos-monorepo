<?php

declare(strict_types=1);

namespace Vortos\Backup\Tests\Unit\PgBackRest;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Vortos\Backup\Drill\Container\ExecResult;
use Vortos\Backup\Event\BackupEvent;
use Vortos\Backup\Event\BackupEventSeverity;
use Vortos\Backup\PgBackRest\PgBackRestBackupType;
use Vortos\Backup\PgBackRest\PgBackRestClient;
use Vortos\Backup\PgBackRest\PgBackRestOffsite;
use Vortos\Backup\PgBackRest\PgBackRestRepository;
use Vortos\Backup\PgBackRest\PgBackRestRepositoryRole;
use Vortos\Backup\PgBackRest\PgBackRestWalCopier;
use Vortos\Backup\Tests\Support\CollectingEventSink;
use Vortos\Backup\Tests\Support\FakePgBackRestExecutor;

/**
 * The off-site copy is fed from the primary's archive, so an off-site outage can never stall the server's
 * archiving. These pin the order, the no-skip rule, the re-sync after failure, and the lag alarm.
 */
final class PgBackRestWalCopierTest extends TestCase
{
    private const SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private FakePgBackRestExecutor $executor;
    /** @var array<string, array<string, list<string>>> repo => directory => names ('/' suffix: a path) */
    private array $repos;
    /** @var list<string> files whose push fails */
    private array $failPush = [];
    private bool $offsiteUnreachable = false;
    private CollectingEventSink $events;

    protected function setUp(): void
    {
        $this->events = new CollectingEventSink();
        $this->repos = [
            '1' => [
                'archive/sqoura' => ['18-1/', 'archive.info'],
                'archive/sqoura/18-1' => ['0000000100000000/', '0000000100000001/', '00000002.history'],
                'archive/sqoura/18-1/0000000100000000' => [self::seg('0000000100000000000007FE'), self::seg('0000000100000000000007FF')],
                'archive/sqoura/18-1/0000000100000001' => [
                    self::seg('000000010000000100000000'),
                    '000000010000000100000000.00000028.backup',
                    self::seg('000000010000000100000001'),
                    '000000010000000100000002.partial-' . self::SHA . '.zst',
                ],
            ],
            '2' => [
                'archive/sqoura' => ['18-1/'],
                'archive/sqoura/18-1' => ['0000000100000000/'],
                'archive/sqoura/18-1/0000000100000000' => [self::seg('0000000100000000000007FE')],
            ],
        ];
        $this->executor = new FakePgBackRestExecutor();
        $this->executor->responder = function (array $arguments): ?ExecResult {
            if ($arguments[0] === 'repo-ls') {
                $repo = substr($arguments[1], \strlen('--repo='));
                if ($repo === '2' && $this->offsiteUnreachable) {
                    return new ExecResult(1, '', 'ERROR: [104]: HTTP 403 transaction cap exceeded');
                }
                $entries = ['.' => ['type' => 'path']];
                foreach ($this->repos[$repo][$arguments[3]] ?? [] as $name) {
                    $entries[rtrim($name, '/')] = ['type' => str_ends_with($name, '/') ? 'path' : 'file'];
                }

                return new ExecResult(0, (string) json_encode($entries), '');
            }
            if (\in_array('archive-push', $arguments, true)) {
                $file = basename((string) end($arguments));
                if ($this->offsiteUnreachable || \in_array($file, $this->failPush, true)) {
                    return new ExecResult(1, '', 'ERROR: [039]: HTTP 403 transaction cap exceeded');
                }
            }

            return null;
        };
    }

    public function testItCopiesWhatTheOffsiteCopyLacksInOrderHistoryFirst(): void
    {
        $result = $this->copier()->tick(new DateTimeImmutable('2026-12-17 10:00:00'));

        self::assertTrue($result->succeeded());
        self::assertSame(4, $result->copied);
        self::assertSame(0, $result->pending);
        self::assertSame(
            ['00000002.history', '0000000100000000000007FF', '000000010000000100000000', '000000010000000100000001'],
            $this->pushed(),
            'histories first, then every newer segment oldest first; never the backup label or the partial',
        );
    }

    public function testEachFileIsFetchedFromThePrimaryAndPushedWithTheOffsiteOnlyConfigThenRemoved(): void
    {
        $this->repos['1']['archive/sqoura/18-1'] = ['0000000100000000/'];
        $this->copier()->tick(new DateTimeImmutable('2026-12-17 10:00:00'));

        $spooled = '/var/spool/pgbackrest/offsite-copy/0000000100000000000007FF';
        self::assertContains(['--no-archive-async', '--repo=1', 'archive-get', '0000000100000000000007FF', $spooled], $this->executor->calls);
        self::assertContains(['--config=/etc/pgbackrest/offsite-copy.conf', '--no-archive-async', 'archive-push', $spooled], $this->executor->calls);
        self::assertSame([$spooled], $this->executor->removed);
    }

    public function testAFailedPushStopsThereSoNothingIsSkippedAndTheNextTickResumes(): void
    {
        $copier = $this->copier();
        $this->failPush = ['000000010000000100000000'];

        $first = $copier->tick(new DateTimeImmutable('2026-12-17 10:00:00'));
        self::assertFalse($first->succeeded());
        self::assertSame(2, $first->copied);
        self::assertSame(['00000002.history', '0000000100000000000007FF', '000000010000000100000000'], $this->pushed());

        // The off-site copy is re-read after a failure; what reached it is not copied again.
        $this->repos['2']['archive/sqoura/18-1'] = ['0000000100000000/', '00000002.history'];
        $this->repos['2']['archive/sqoura/18-1/0000000100000000'][] = self::seg('0000000100000000000007FF');
        $this->failPush = [];
        $this->executor->calls = [];

        $second = $copier->tick(new DateTimeImmutable('2026-12-17 10:00:30'));
        self::assertTrue($second->succeeded());
        self::assertSame(['000000010000000100000000', '000000010000000100000001'], $this->pushed());
    }

    public function testAnUnreachableOffsiteRepositoryWarnsAfterAnHourAndPagesAfterADayOnce(): void
    {
        $this->offsiteUnreachable = true;
        $copier = $this->copier();
        $start = new DateTimeImmutable('2026-12-17 00:00:00');

        self::assertFalse($copier->tick($start)->succeeded());
        $copier->tick($start->modify('+59 minutes'));
        self::assertSame([], $this->events->events);

        $copier->tick($start->modify('+61 minutes'));
        $copier->tick($start->modify('+2 hours'));
        self::assertCount(1, $this->events->events);
        self::assertSame(BackupEvent::TYPE_OFFSITE_WAL_LAGGING, $this->events->events[0]->type);
        self::assertSame(BackupEventSeverity::Warning, $this->events->events[0]->severity);

        $copier->tick($start->modify('+25 hours'));
        self::assertCount(2, $this->events->events);
        self::assertSame(BackupEventSeverity::Critical, $this->events->events[1]->severity);

        // Caught up: re-armed, so the next outage is announced again.
        $this->offsiteUnreachable = false;
        self::assertTrue($copier->tick($start->modify('+26 hours'))->succeeded());
        $this->offsiteUnreachable = true;
        $this->repos['1']['archive/sqoura/18-1/0000000100000001'][] = self::seg('000000010000000100000002');
        $copier->tick($start->modify('+27 hours'));
        $copier->tick($start->modify('+28 hours + 1 minute'));
        self::assertCount(3, $this->events->events);
    }

    public function testSegmentNamesCompareAsStringsNotNumbers(): void
    {
        // All-digit names PHP would compare as numbers; the copy must still find the one after.
        $this->repos['1']['archive/sqoura/18-1'] = ['0000000100000000/'];
        $this->repos['1']['archive/sqoura/18-1/0000000100000000'] = [self::seg('000000010000000000000099'), self::seg('0000000100000000000000A0'), self::seg('000000010000000000000100')];
        $this->repos['2']['archive/sqoura/18-1/0000000100000000'] = [self::seg('000000010000000000000099')];

        $this->copier()->tick(new DateTimeImmutable('2026-12-17 10:00:00'));

        self::assertSame(['0000000100000000000000A0', '000000010000000000000100'], $this->pushed());
    }

    public function testAnEmptyOffsiteArchiveIsFilledFromTheStart(): void
    {
        $this->repos['2'] = ['archive/sqoura' => []];

        $result = $this->copier()->tick(new DateTimeImmutable('2026-12-17 10:00:00'));

        self::assertSame(5, $result->copied);
        self::assertSame('0000000100000000000007FE', $this->pushed()[1]);
    }

    public function testItRefusesARepositoryWhoseOffsiteCopyIsNotFedByCopy(): void
    {
        $this->expectException(\LogicException::class);

        new PgBackRestWalCopier(new PgBackRestClient($this->executor, self::repository(copied: false)), 'production');
    }

    public function testCheckUsesTheArchiveCommandsConfigAndAnOffsiteBackupWaitsLongerForItsWal(): void
    {
        $client = new PgBackRestClient($this->executor, self::repository());
        $client->check();
        $client->backup(PgBackRestBackupType::Full, PgBackRestRepositoryRole::Offsite);
        $client->backup(PgBackRestBackupType::Full, PgBackRestRepositoryRole::Primary);

        self::assertSame(['--config=/etc/pgbackrest/archive-primary.conf', 'check'], $this->executor->calls[0]);
        self::assertSame(['backup', '--repo=2', '--type=full', '--archive-timeout=' . PgBackRestClient::COPIED_WAL_ARCHIVE_TIMEOUT_SECONDS], $this->executor->calls[1]);
        self::assertSame(['backup', '--repo=1', '--type=full'], $this->executor->calls[2]);
    }

    public function testTheTwoConfigsAreDeclaredTogetherOrNotAtAll(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PgBackRestOffsite(2, 'sqoura-pgbackrest-offsite', 'https://s3.us-west-004.backblazeb2.com', 'us-west-004', 28, walCopyConfig: '/etc/pgbackrest/offsite-copy.conf');
    }

    private function copier(): PgBackRestWalCopier
    {
        return new PgBackRestWalCopier(new PgBackRestClient($this->executor, self::repository()), 'production', $this->events);
    }

    /** @return list<string> */
    private function pushed(): array
    {
        $files = [];
        foreach ($this->executor->calls as $call) {
            if (\in_array('archive-push', $call, true)) {
                $files[] = basename((string) end($call));
            }
        }

        return $files;
    }

    private static function seg(string $name): string
    {
        return $name . '-' . self::SHA . '.zst';
    }

    private static function repository(bool $copied = true): PgBackRestRepository
    {
        return new PgBackRestRepository(
            'sqoura',
            'write_db',
            '/opt/vortos/pgbackrest.env',
            offsite: new PgBackRestOffsite(
                2,
                'sqoura-pgbackrest-offsite',
                'https://s3.us-west-004.backblazeb2.com',
                'us-west-004',
                28,
                walCopyConfig: $copied ? '/etc/pgbackrest/offsite-copy.conf' : null,
                primaryArchiveConfig: $copied ? '/etc/pgbackrest/archive-primary.conf' : null,
            ),
        );
    }
}
