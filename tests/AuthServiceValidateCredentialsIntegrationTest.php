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

use Auth\Exceptions\AuthenticationException;
use Auth\Exceptions\AuthenticationInvalidPasswordAttemptException;
use Auth\Exceptions\UnverifiedEmailMemberException;
use Auth\Repositories\IUserRepository;
use Auth\User;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use App\Jobs\AddUserAction;
use App\Mail\UserLockedEmail;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Utils\Services\IAuthService;
use Utils\Services\IServerConfigurationService;
use Utils\Services\UtilsServiceCatalog;

/**
 * Class AuthServiceValidateCredentialsIntegrationTest
 * Exercises AuthService::validateCredentials() against the real database and
 * security-checkpoint stack to verify that failed attempts increment the
 * user's login_failed_attempt counter (via LockUserCounterMeasure) and that
 * no session is established on either success or failure.
 */
final class AuthServiceValidateCredentialsIntegrationTest extends OpenStackIDBaseTestCase
{
    // CustomAuthProvider looks up users via IUserRepository::getByEmailOrName(),
    // which currently matches only on the email column — so login uses the email
    // as the "username".
    private const SEEDED_USERNAME = 'sebastian@tipit.net';
    private const SEEDED_PASSWORD = '1Qaz2wsx!9';

    private IAuthService $auth_service;

    private ?Connection $holder = null;

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        $this->auth_service = $this->app[UtilsServiceCatalog::AuthenticationService];
        Mail::fake();
        Config::set('mail.support_email', 'support@test.com');
    }

    protected function tearDown(): void
    {
        if ($this->holder !== null) {
            try {
                if ($this->holder->transactionLevel() > 0) {
                    $this->holder->rollBack();
                }
            } finally {
                DB::purge('failed_attempts_lock_holder');
                $this->holder = null;
            }
        }
        parent::tearDown();
    }

    /**
     * A failed validateCredentials() call must:
     *  - throw AuthenticationException,
     *  - NOT establish a session (Auth::check() stays false),
     *  - trigger LockUserCounterMeasure so the user's login_failed_attempt counter increments.
     */
    public function testFailedAttempt_incrementsLoginFailedAttemptCounter(): void
    {
        $initial_attempts = $this->getLoginFailedAttempt(self::SEEDED_USERNAME);
        $this->assertFalse(Auth::check(), 'precondition: no authenticated user');

        $threw = false;
        try {
            $this->auth_service->validateCredentials(self::SEEDED_USERNAME, 'wrong-password');
        } catch (AuthenticationException $ex) {
            $threw = true;
        }

        $this->assertTrue($threw, 'Expected AuthenticationException on wrong password');
        $this->assertFalse(Auth::check(), 'No session should be established after a failed attempt');

        $new_attempts = $this->getLoginFailedAttempt(self::SEEDED_USERNAME);
        $this->assertSame(
            $initial_attempts + 1,
            $new_attempts,
            'login_failed_attempt counter must increment via LockUserCounterMeasure'
        );
    }

    /**
     * A successful validateCredentials() call must return the user without
     * establishing a session — Auth::check() must remain false afterwards.
     */
    public function testSuccessfulValidation_doesNotEstablishSession(): void
    {
        $this->assertFalse(Auth::check(), 'precondition: no authenticated user');

        $user = $this->auth_service->validateCredentials(
            self::SEEDED_USERNAME,
            self::SEEDED_PASSWORD
        );

        $this->assertInstanceOf(User::class, $user);
        $this->assertFalse(
            Auth::check(),
            'validateCredentials() must NOT call Auth::login() on success'
        );
    }

    /**
     * Parallel attempts read the counter from an entity another request already changed. The counter must be
     * read from the row under a lock, so the stored value goes up by one from what is stored, not from what the
     * entity in memory holds.
     */
    public function testFailedAttempt_countsFromTheStoredCounterNotFromAStaleEntity(): void
    {
        $stale_user = EntityManager::getRepository(User::class)->getByEmailOrName(self::SEEDED_USERNAME);
        $this->assertSame(0, $stale_user->getLoginFailedAttempt(), 'precondition: the entity holds counter 0');
        DB::table('users')->where('id', $stale_user->getId())->update(['login_failed_attempt' => 5]);

        $this->failOnce();

        $this->assertSame(6, $this->storedUser()->login_failed_attempt);
    }

    /**
     * MaxFailed.Login.Attempts is the number of failed attempts that lock the account: the attempt before it
     * leaves the account open, the attempt that reaches it locks it.
     */
    public function testFailedAttempt_theAttemptBeforeTheMaximumLeavesTheAccountActive(): void
    {
        $max = $this->maxFailedAttempts();
        DB::table('users')->where('email', self::SEEDED_USERNAME)->update(['login_failed_attempt' => $max - 2]);
        EntityManager::clear(); // the threshold, not a stale entity, is under test here

        $this->failOnce();

        $user = $this->storedUser();
        $this->assertSame($max - 1, $user->login_failed_attempt);
        $this->assertSame(1, intval($user->active), 'the account must stay active below the maximum');
    }

    public function testFailedAttempt_theAttemptThatReachesTheMaximumLocksTheAccount(): void
    {
        $max = $this->maxFailedAttempts();
        DB::table('users')->where('email', self::SEEDED_USERNAME)->update(['login_failed_attempt' => $max - 1]);
        EntityManager::clear(); // the threshold, not a stale entity, is under test here

        $this->failOnce();

        $user = $this->storedUser();
        $this->assertSame($max, $user->login_failed_attempt);
        $this->assertSame(0, intval($user->active), 'the attempt that reaches the maximum must lock the account');
        Mail::assertQueued(UserLockedEmail::class, 1);
    }

    /**
     * Attempts that were already in flight when a parallel one locked the account still reach the counter-measure
     * (they read the account while it was active). They must not lock it a second time: one lock, one mail.
     */
    public function testFailedAttempt_anAttemptInFlightWhenTheAccountWasLockedDoesNotLockItAgain(): void
    {
        Queue::fake();
        $max = $this->maxFailedAttempts();
        $in_flight = EntityManager::getRepository(User::class)->getByEmailOrName(self::SEEDED_USERNAME);
        $this->assertTrue($in_flight->isActive(), 'precondition: the attempt read the account while it was active');
        DB::table('users')->where('id', $in_flight->getId())->update(['login_failed_attempt' => $max, 'active' => 0]);

        $this->failOnce();

        $user = $this->storedUser();
        $this->assertSame(0, intval($user->active));
        $this->assertSame($max, $user->login_failed_attempt, 'a locked account is not counted');
        Mail::assertNotQueued(UserLockedEmail::class);
        $this->assertSame([], $this->queuedUserActions(''), 'no user action for an attempt on a locked account');
    }

    /**
     * A deadlock (a retryable database error) found while the attempt is recorded must not lose the attempt:
     * the transaction that records it is retried, and the attempt is stored once.
     */
    public function testFailedAttempt_aDeadlockWhileRecordingTheAttemptIsRetriedAndCountedOnce(): void
    {
        Queue::fake();
        $deadlock = $this->raiseADeadlockOnceWhenTheUserFieldIsStored('login_failed_attempt');

        $thrown = $this->failOnce();

        $this->assertTrue($deadlock->raised, 'precondition: the deadlock was raised while the counter was stored');
        $this->assertNotNull($thrown, 'the caller must still get the wrong password error');
        $this->assertInstanceOf(AuthenticationException::class, $thrown, 'the caller must get the wrong password error, got ' . get_class($thrown));
        $this->assertSame(1, $this->storedUser()->login_failed_attempt, 'the attempt must be counted once after the retry');
        $this->assertSame(
            1,
            DB::table('user_exceptions_trail')->where('exception_type', AuthenticationInvalidPasswordAttemptException::class)->count(),
            'the attempt must leave one trail row after the retry'
        );
        $this->assertSame(['Login failed attempt (1).'], $this->queuedUserActions('Login failed attempt'), 'the retry must not repeat the user action');
    }

    /**
     * The same when the deadlock is found while the account is locked: the retried transaction locks it once,
     * with one mail and one "locked" user action.
     */
    public function testFailedAttempt_aDeadlockWhileLockingTheAccountIsRetriedAndLocksItOnce(): void
    {
        Queue::fake();
        $max = $this->maxFailedAttempts();
        DB::table('users')->where('email', self::SEEDED_USERNAME)->update(['login_failed_attempt' => $max - 1]);
        EntityManager::clear();
        $deadlock = $this->raiseADeadlockOnceWhenTheUserFieldIsStored('active');

        $this->failOnce();

        $this->assertTrue($deadlock->raised, 'precondition: the deadlock was raised while the lock was stored');
        $user = $this->storedUser();
        $this->assertSame($max, $user->login_failed_attempt, 'the attempt must be counted once after the retry');
        $this->assertSame(0, intval($user->active));
        Mail::assertQueued(UserLockedEmail::class, 1);
        $this->assertCount(1, $this->queuedUserActions('Locked due to too many failed login attempts'));
        $this->assertCount(1, $this->queuedUserActions('Login failed attempt'));
        $this->assertSame(['User Locked.'], $this->queuedUserActions('User Locked'));
    }

    /**
     * An error the transaction service does not retry, found while the attempt is recorded: the tracking unit is
     * rolled back as a whole (no counter, no trail row), the caller still gets the wrong password error, and the
     * user can be read again right after it, as the sign-in page does to render that error.
     */
    public function testFailedAttempt_whenRecordingItFailsTheCallerStillGetsTheWrongPasswordError(): void
    {
        $failure = $this->failWhenTheUserFieldIsStored(
            'login_failed_attempt',
            fn() => new \RuntimeException('the attempt can not be stored'),
            false
        );

        $thrown = $this->failOnce();

        $this->assertTrue($failure->raised, 'precondition: storing the counter failed');
        $this->assertInstanceOf(AuthenticationException::class, $thrown, 'the caller must get the wrong password error');
        $this->assertSame(0, $this->storedUser()->login_failed_attempt);
        $this->assertSame(
            0,
            DB::table('user_exceptions_trail')->where('exception_type', AuthenticationInvalidPasswordAttemptException::class)->count(),
            'the trail row belongs to the same unit as the counter'
        );
        $this->assertInstanceOf(User::class, $this->auth_service->getUserByUsername(self::SEEDED_USERNAME));
    }

    /**
     * The counter is read under a row lock: while a failed attempt holds the users row, a second connection can
     * not lock it. Without that lock parallel attempts read the same value and overwrite each other.
     */
    public function testFailedAttempt_theUsersRowIsLockedWhileTheCounterIsRead(): void
    {
        $user_id = $this->storedUser()->id;
        $primary = EntityManager::getConnection();
        $primary->beginTransaction();
        try {
            $this->assertInstanceOf(User::class, $this->app[IUserRepository::class]->getByIdExclusiveLock($user_id));

            Config::set('database.connections.failed_attempt_probe', Config::get('database.connections.openstackid'));
            $probe = DB::connection('failed_attempt_probe');
            $probe->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $probe->beginTransaction();
            try {
                $probe->selectOne('SELECT id FROM users WHERE id = ? FOR UPDATE', [$user_id]);
                $this->fail('a second connection must not lock a users row held by getByIdExclusiveLock()');
            } catch (\Illuminate\Database\QueryException $ex) {
                $this->assertStringContainsStringIgnoringCase('lock wait timeout', $ex->getMessage());
            } finally {
                $probe->rollBack();
                DB::purge('failed_attempt_probe');
            }
        } finally {
            $primary->rollBack();
        }
    }

    /**
     * Parallel wrong passwords for one user, one process each, the way simultaneous sign-in requests reach the
     * service: every attempt is counted. Without the row lock in UserService::updateFailedLoginAttempts they all
     * read the same counter and store the same value.
     */
    public function testFailedAttempt_parallelAttemptsBelowTheMaximumAreAllCounted(): void
    {
        $max = $this->maxFailedAttempts();

        $results = $this->failInParallel($max - 1);

        $user = $this->storedUser();
        $this->assertSame($max - 1, intval($user->login_failed_attempt), 'every parallel attempt must be counted');
        $this->assertSame(1, intval($user->active), 'the account must stay active below the maximum');
        $this->assertSame(0, array_sum(array_column($results, 'lock_mails')));
    }

    public function testFailedAttempt_parallelAttemptsThatReachTheMaximumLockTheAccountOnce(): void
    {
        $max = $this->maxFailedAttempts();

        $results = $this->failInParallel($max);

        $user = $this->storedUser();
        $this->assertSame($max, intval($user->login_failed_attempt), 'every parallel attempt must be counted');
        $this->assertSame(0, intval($user->active), 'the attempt that reaches the maximum must lock the account');
        $this->assertSame(1, array_sum(array_column($results, 'lock_mails')), 'one lock, one mail');
    }

    /**
     * An account whose e-mail is not verified keeps its own error: the caller gets UnverifiedEmailMemberException
     * and not the wrong password error, the attempt is not counted, and it leaves its trail row.
     */
    public function testUnverifiedAccount_theCallerGetsTheUnverifiedEmailError(): void
    {
        DB::table('users')->where('email', self::SEEDED_USERNAME)->update(['email_verified' => 0]);
        EntityManager::clear();

        $thrown = $this->failOnce();

        $this->assertInstanceOf(UnverifiedEmailMemberException::class, $thrown);
        $this->assertSame(0, $this->storedUser()->login_failed_attempt, 'an unverified account is not counted');
        $this->assertSame(
            1,
            DB::table('user_exceptions_trail')->where('exception_type', UnverifiedEmailMemberException::class)->count()
        );
    }

    /**
     * Makes the first flush that stores a change of the given User field fail with a deadlock, as MySQL does
     * when it picks the transaction as the victim. Later flushes go through.
     */
    private function raiseADeadlockOnceWhenTheUserFieldIsStored(string $field): object
    {
        return $this->failWhenTheUserFieldIsStored(
            $field,
            fn() => new DeadlockException(
                new class('Deadlock found when trying to get lock; try restarting transaction', '40001', 1213) extends \Exception implements DriverException {
                    public function __construct(string $message, private ?string $sqlState, int $code)
                    {
                        parent::__construct($message, $code);
                    }

                    public function getSQLState(): ?string
                    {
                        return $this->sqlState;
                    }
                },
                null
            ),
            true
        );
    }

    /**
     * Makes a flush that stores a change of the given User field fail with the error $error builds: only the
     * first such flush when $once, every one otherwise. The returned object tells whether it was raised.
     */
    private function failWhenTheUserFieldIsStored(string $field, \Closure $error, bool $once): object
    {
        $state = new \stdClass();
        $state->raised = false;
        EntityManager::getEventManager()->addEventListener(Events::onFlush, new class($state, $field, $error, $once) {
            public function __construct(private object $state, private string $field, private \Closure $error, private bool $once)
            {
            }

            public function onFlush(OnFlushEventArgs $args): void
            {
                if ($this->once && $this->state->raised) return;
                $uow = $args->getObjectManager()->getUnitOfWork();
                foreach ($uow->getScheduledEntityUpdates() as $entity) {
                    if (!$entity instanceof User) continue;
                    if (!array_key_exists($this->field, $uow->getEntityChangeSet($entity))) continue;
                    $this->state->raised = true;
                    throw ($this->error)();
                }
            }
        });
        return $state;
    }

    /**
     * @return string[] the texts of the queued user actions that start with $prefix
     */
    private function queuedUserActions(string $prefix): array
    {
        $action = new \ReflectionProperty(AddUserAction::class, 'action');
        return Queue::pushed(AddUserAction::class)
            ->map(fn(AddUserAction $job) => $action->getValue($job))
            ->filter(fn(string $text) => str_starts_with($text, $prefix))
            ->values()
            ->all();
    }

    private function maxFailedAttempts(): int
    {
        return intval($this->app[IServerConfigurationService::class]->getConfigValue('MaxFailed.Login.Attempts'));
    }

    private function storedUser(): object
    {
        return DB::table('users')->where('email', self::SEEDED_USERNAME)->first();
    }

    /**
     * Submits $attempts wrong passwords at once, each from its own process (tests/support/FailedLoginAttemptWorker.php).
     * The users row is held on a second connection while the processes start, so they all wait on it, and they
     * are released together.
     *
     * @return array<int,array{error:?string,lock_mails:int}> what each process got
     */
    private function failInParallel(int $attempts): array
    {
        Config::set('database.connections.failed_attempts_lock_holder', Config::get('database.connections.openstackid'));
        $this->holder = DB::connection('failed_attempts_lock_holder');
        $this->holder->beginTransaction();
        $this->holder->selectOne('SELECT id FROM users WHERE id = ? FOR UPDATE', [$this->storedUser()->id]);

        $workers = [];
        for ($i = 0; $i < $attempts; $i++) {
            $proc = proc_open(
                [PHP_BINARY, base_path('tests/support/FailedLoginAttemptWorker.php'), self::SEEDED_USERNAME],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                array_merge(getenv(), ['APP_ENV' => 'testing', 'XDEBUG_MODE' => 'off'])
            );
            $this->assertIsResource($proc, 'could not start the worker process');
            $workers[] = ['proc' => $proc, 'pipes' => $pipes];
        }
        // let every process reach (and wait on) the users row
        sleep(3);
        $this->holder->commit();

        $results = [];
        foreach ($workers as $worker) {
            $stdout = stream_get_contents($worker['pipes'][1]);
            $stderr = stream_get_contents($worker['pipes'][2]);
            fclose($worker['pipes'][1]);
            fclose($worker['pipes'][2]);
            proc_close($worker['proc']);

            $lines = array_values(array_filter(array_map('trim', explode(PHP_EOL, $stdout))));
            $result = $lines ? json_decode(end($lines), true) : null;
            $this->assertIsArray($result, "worker produced no result. stdout: {$stdout} stderr: {$stderr}");
            $this->assertTrue(
                is_a(strval($result['error']), AuthenticationException::class, true),
                'every caller must get the wrong password error, got ' . json_encode($result)
            );
            $results[] = $result;
        }
        return $results;
    }

    /**
     * Submits one wrong password and returns what the caller got (null when it got nothing).
     */
    private function failOnce(): ?\Throwable
    {
        try {
            $this->auth_service->validateCredentials(self::SEEDED_USERNAME, 'wrong-password');
        } catch (\Throwable $ex) {
            return $ex;
        }
        return null;
    }

    private function getLoginFailedAttempt(string $username): int
    {
        // Clear Doctrine's identity map so we read fresh state from the DB,
        // not a cached in-memory entity from a prior transaction.
        EntityManager::clear();
        $repo = EntityManager::getRepository(User::class);
        /** @var IUserRepository $repo */
        $user = $repo->getByEmailOrName($username);
        $this->assertInstanceOf(User::class, $user, "Seeded user {$username} not found");
        return $user->getLoginFailedAttempt();
    }
}
