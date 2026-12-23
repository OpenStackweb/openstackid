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
use Auth\Repositories\IUserRepository;
use Auth\User;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        $this->auth_service = $this->app[UtilsServiceCatalog::AuthenticationService];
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
    }

    /**
     * A deadlock (a retryable database error) found while the attempt is recorded must not lose the attempt:
     * the transaction that records it is retried, and the attempt is stored once.
     */
    public function testFailedAttempt_aDeadlockWhileRecordingTheAttemptIsRetriedAndCountedOnce(): void
    {
        $fired = false;
        EntityManager::getEventManager()->addEventListener(Events::onFlush, new class($fired) {
            private $fired;

            public function __construct(&$fired)
            {
                $this->fired = &$fired;
            }

            public function onFlush(OnFlushEventArgs $args): void
            {
                if ($this->fired) return;
                $uow = $args->getObjectManager()->getUnitOfWork();
                foreach ($uow->getScheduledEntityUpdates() as $entity) {
                    if (!$entity instanceof User) continue;
                    if (!array_key_exists('login_failed_attempt', $uow->getEntityChangeSet($entity))) continue;
                    $this->fired = true;
                    throw new DeadlockException(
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
                    );
                }
            }
        });

        $thrown = $this->failOnce();

        $this->assertTrue($fired, 'precondition: the deadlock was raised while the counter was stored');
        $this->assertNotNull($thrown, 'the caller must still get the wrong password error');
        $this->assertInstanceOf(AuthenticationException::class, $thrown, 'the caller must get the wrong password error, got ' . get_class($thrown));
        $this->assertSame(1, $this->storedUser()->login_failed_attempt, 'the attempt must be counted once after the retry');
        $this->assertSame(
            1,
            DB::table('user_exceptions_trail')->where('exception_type', AuthenticationInvalidPasswordAttemptException::class)->count(),
            'the attempt must leave one trail row after the retry'
        );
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
