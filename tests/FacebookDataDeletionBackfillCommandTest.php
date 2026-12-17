<?php namespace Tests;
/**
 * Copyright 2026 OpenStack Foundation
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 * http://www.apache.org/licenses/LICENSE-2.0
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 **/
use App\Console\Commands\FacebookDataDeletionBackfill;
use App\Services\Auth\IFacebookDataDeletionService;
use Auth\User;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LaravelDoctrine\ORM\Facades\EntityManager;

/**
 * Class FacebookDataDeletionBackfillCommandTest
 * @package Tests
 */
final class FacebookDataDeletionBackfillCommandTest extends BrowserKitTestCase
{
    const Command = 'idp:facebook-data-deletion-backfill';

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        DB::table('facebook_deletion_requests')->delete();
    }

    private function linkSeededUserToFacebook(string $asid, string $identifier = 'sebastian.marcet'): User
    {
        $user_repository = EntityManager::getRepository(User::class);
        $user = $user_repository->findOneBy(["identifier" => $identifier]);
        $user->setExternalId($asid);
        $user->setExternalProvider('facebook');
        $user->setExternalPic('https://graph.facebook.com/pic.jpg');
        EntityManager::persist($user);
        EntityManager::flush();
        return $user;
    }

    /**
     * Reads the columns through Laravel's own connection, not through Doctrine:
     * a user the service changed in memory but never committed must not pass.
     */
    private function assertUnlinked(User $user): void
    {
        $row = DB::table('users')->where('id', $user->getId())->first(['external_id', 'external_provider', 'external_pic']);
        $this->assertNull($row->external_id);
        $this->assertNull($row->external_provider);
        $this->assertNull($row->external_pic);
    }

    private function writeCsvFixture(array $lines): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fb_deletion_csv_');
        file_put_contents($path, implode("\n", $lines) . "\n");
        return $path;
    }

    public function testBackfillUnlinksMatchedAndRecordsUnmatched(): void
    {
        $matched_asid = '555000111';
        $unmatched_asid = '555000222';
        $user = $this->linkSeededUserToFacebook($matched_asid);

        $csv_path = $this->writeCsvFixture([$matched_asid, $unmatched_asid, '']);

        $exit_code = Artisan::call(self::Command, ['path' => $csv_path]);

        $this->assertSame(0, $exit_code);
        // the counters report the status of each request, which on a re-run can
        // come from an earlier run: "completed", not "matched" in this run
        $this->assertStringContainsString('1 completed, 1 not found, 1 skipped blank lines', Artisan::output());

        $this->assertUnlinked($user);

        $matched_row = DB::table('facebook_deletion_requests')->where('external_id', $matched_asid)->first();
        $this->assertSame('completed', $matched_row->status);

        $unmatched_row = DB::table('facebook_deletion_requests')->where('external_id', $unmatched_asid)->first();
        $this->assertSame('not_found', $unmatched_row->status);

        unlink($csv_path);
    }

    public function testBackfillIsIdempotentAcrossRuns(): void
    {
        $asid = '555000333';
        $csv_path = $this->writeCsvFixture([$asid]);

        Artisan::call(self::Command, ['path' => $csv_path]);
        Artisan::call(self::Command, ['path' => $csv_path]);

        $count = DB::table('facebook_deletion_requests')->where('external_id', $asid)->count();
        $this->assertSame(1, $count);

        unlink($csv_path);
    }

    public function testDoesNotLogExternalId(): void
    {
        $log = Log::spy();
        $asid = '555000444';
        $csv_path = $this->writeCsvFixture([$asid]);

        Artisan::call(self::Command, ['path' => $csv_path]);

        $log->shouldNotHaveReceived('debug', function (string $message) use ($asid) {
            return str_contains($message, $asid);
        });

        unlink($csv_path);
    }

    public function testTwoAccountsWithTheSameFacebookIdDoNotStopTheBackfill(): void
    {
        $asid = '555000555';
        $later_asid = '555000556';
        $first = $this->linkSeededUserToFacebook($asid);
        $second = $this->linkSeededUserToFacebook($asid, '2');
        $csv_path = $this->writeCsvFixture([$asid, $later_asid]);

        $exit_code = Artisan::call(self::Command, ['path' => $csv_path]);

        $this->assertSame(0, $exit_code);
        $this->assertUnlinked($first);
        $this->assertUnlinked($second);
        $this->assertSame(1, DB::table('facebook_deletion_requests')->where('external_id', $later_asid)->count());

        unlink($csv_path);
    }

    public function testProcessedUsersDoNotStayInMemoryForTheRestOfTheFile(): void
    {
        $this->linkSeededUserToFacebook('555000771');
        $this->linkSeededUserToFacebook('555000772', '2');
        $csv_path = $this->writeCsvFixture(['555000771', '555000772', '555000773']);
        EntityManager::clear();

        $exit_code = Artisan::call(self::Command, ['path' => $csv_path]);

        $this->assertSame(0, $exit_code);
        // every flush walks the whole unit of work: if the users of earlier lines
        // stayed managed, memory and flush time would grow with the file
        $this->assertSame(0, EntityManager::getUnitOfWork()->size());

        unlink($csv_path);
    }

    public function testNonNumericLinesAreReportedAndNotRecorded(): void
    {
        // a header row, a stray value and an id with extra columns
        $csv_path = $this->writeCsvFixture(['user_id', '555000666', 'abc', '"555000667","2026-01-01"']);

        $exit_code = Artisan::call(self::Command, ['path' => $csv_path]);
        $output = Artisan::output();

        $this->assertNotSame(0, $exit_code);
        $this->assertStringContainsString('2 invalid', $output);
        $this->assertSame(1, DB::table('facebook_deletion_requests')->where('external_id', '555000666')->count());
        $this->assertSame(1, DB::table('facebook_deletion_requests')->where('external_id', '555000667')->count());
        $this->assertSame(0, DB::table('facebook_deletion_requests')->whereIn('external_id', ['user_id', 'abc'])->count());

        unlink($csv_path);
    }

    public function testFailingIdIsReportedAndTheRestStillRun(): void
    {
        $service = $this->createMock(IFacebookDataDeletionService::class);
        $processed = [];
        $service->method('processDeletionRequest')->willReturnCallback(function (string $external_id) use (&$processed) {
            if ($external_id === '555000771') throw new \RuntimeException('db is down');
            $processed[] = $external_id;
            return ['status' => 'completed', 'confirmation_code' => 'x', 'url' => 'x'];
        });
        $csv_path = $this->writeCsvFixture(['555000771', '555000772']);

        // built by hand: the console kernel already resolved the registered
        // command with the real service while the test was being set up
        $command = new FacebookDataDeletionBackfill($service);
        $command->setLaravel($this->app);
        $output = new BufferedOutput();
        $exit_code = $command->run(new ArrayInput(['path' => $csv_path]), $output);

        $this->assertNotSame(0, $exit_code);
        $this->assertSame(['555000772'], $processed);
        $this->assertStringContainsString('1 failed', $output->fetch());

        unlink($csv_path);
    }

    public function testUnreadablePathReturnsNonZeroExitCode(): void
    {
        $exit_code = Artisan::call(self::Command, ['path' => '/no/such/file.csv']);

        $this->assertNotSame(0, $exit_code);
    }

    public function testFopenFailureAfterReadableCheckReturnsNonZeroExitCode(): void
    {
        stream_wrapper_register('fbfailtest', FacebookDataDeletionBackfillFailingStreamWrapper::class);

        try {
            $exit_code = Artisan::call(self::Command, ['path' => 'fbfailtest://fake.csv']);
            $this->assertNotSame(0, $exit_code);
        } finally {
            stream_wrapper_unregister('fbfailtest');
        }
    }
}

/**
 * Reports the path as readable (url_stat succeeds) but fails to open it
 * (stream_open returns false) - reproduces the fopen()-fails-after-
 * is_readable()-passes gap without depending on real filesystem races.
 */
final class FacebookDataDeletionBackfillFailingStreamWrapper
{
    public $context;

    public function url_stat(string $path, int $flags)
    {
        return [
            'dev' => 0, 'ino' => 0, 'mode' => 0100644, 'nlink' => 1,
            'uid' => 0, 'gid' => 0, 'rdev' => 0, 'size' => 0,
            'atime' => 0, 'mtime' => 0, 'ctime' => 0, 'blksize' => -1, 'blocks' => -1,
        ];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        return false;
    }
}
