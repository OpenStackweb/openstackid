<?php namespace Tests\unit;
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

use Auth\User;
use Auth\UserSessionsInvalidation;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Utils\Services\ICacheService;

/**
 * Class UserSessionsInvalidationTest
 * The instants of a lock live in the user (sessions_invalid_before, tokens_revoked_before): these tests
 * need no database.
 * @package Tests\unit
 */
final class UserSessionsInvalidationTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const UserId = 7;

    protected function setUp(): void
    {
        parent::setUp();
        $container = new Container();
        $container->instance('config', new Repository(['session' => ['lifetime' => 120]]));
        $container->instance('events', new \Illuminate\Events\Dispatcher($container));
        Container::setInstance($container);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    /**
     * @param int|null $sessions_invalid_before
     * @param int|null $tokens_revoked_before
     * @return User a user that was locked at the given instants (unix time in microseconds)
     */
    private function userLockedAt(?int $sessions_invalid_before, ?int $tokens_revoked_before = null): User
    {
        $user = (new \ReflectionClass(User::class))->newInstanceWithoutConstructor();
        foreach (['sessions_invalid_before' => $sessions_invalid_before, 'tokens_revoked_before' => $tokens_revoked_before] as $name => $value)
            (new ReflectionProperty(User::class, $name))->setValue($user, $value);
        return $user;
    }

    // -------------------------------------------------------------------------
    // sessions: the epoch of a session against the one of the user
    // -------------------------------------------------------------------------

    public function testAUserNeverLockedHasEpochZeroAndItsSessionsAreValid(): void
    {
        $user = $this->userLockedAt(null);
        $this->assertSame(0, UserSessionsInvalidation::epochOf($user));
        // signed in with the stamp of today, or before the stamp existed
        $this->assertFalse(UserSessionsInvalidation::isInvalidated($user, 0));
        $this->assertFalse(UserSessionsInvalidation::isInvalidated($user, null));
    }

    public function testASessionOfBeforeALockIsInvalidatedWithOrWithoutStamp(): void
    {
        $user = $this->userLockedAt(1766361234567891);
        $this->assertTrue(UserSessionsInvalidation::isInvalidated($user, 0));
        $this->assertTrue(UserSessionsInvalidation::isInvalidated($user, null));
        $this->assertTrue(UserSessionsInvalidation::isInvalidated($user, 1766361000000000));
    }

    public function testASessionThatSignedInAfterTheLockHasItsEpochAndIsValid(): void
    {
        $user = $this->userLockedAt(1766361234567891);
        $epoch = UserSessionsInvalidation::epochOf($user);
        $this->assertSame(1766361234567891, $epoch);
        $this->assertFalse(UserSessionsInvalidation::isInvalidated($user, $epoch));
        // the session serializer may hand it back as a string
        $this->assertFalse(UserSessionsInvalidation::isInvalidated($user, (string)$epoch));
    }

    public function testASecondLockEndsTheSessionsOfTheFirstEpoch(): void
    {
        $first = 1766361234567891;
        $second = $first + 5000000;
        $this->assertTrue(UserSessionsInvalidation::isInvalidated($this->userLockedAt($second), $first));
    }

    // -------------------------------------------------------------------------
    // the instants of the lock: never go back
    // -------------------------------------------------------------------------

    public function testADeactivationAlwaysMovesTheEpochForwardWhateverTheClockDoes(): void
    {
        // a previous lock stamped by a node whose clock is ahead of this one
        $future = intval(microtime(true) * 1000000) + 3600 * 1000000;
        $user = $this->userLockedAt($future);
        (new ReflectionProperty(User::class, 'active'))->setValue($user, true);

        $user->deActivate();

        $this->assertTrue(UserSessionsInvalidation::isInvalidated($user, $future), 'the sessions of the previous epoch are over');
    }

    public function testTheInstantOfTheTokensRevocationNeverGoesBack(): void
    {
        $future = intval(microtime(true) * 1000000) + 3600 * 1000000;
        $user = $this->userLockedAt(null, $future);
        $this->assertSame($future, $user->markTokensRevoked(), 'a later lock moves it forward, a clock that went back does not');
        $this->assertSame($future, $user->getTokensRevokedBefore());
    }

    public function testTheInstantOfTheTokensRevocationIsNow(): void
    {
        $before = intval(microtime(true) * 1000000);
        $user = $this->userLockedAt(null);
        $instant = $user->markTokensRevoked();
        $after = intval(microtime(true) * 1000000);
        $this->assertGreaterThanOrEqual($before, $instant);
        $this->assertLessThanOrEqual($after, $instant);
    }

    public function testTheCutoffOfTheJobIsTheInstantWithMicroseconds(): void
    {
        $user = $this->userLockedAt(null, 1766361234567891);
        $date = $user->getTokensRevokedBeforeDate();
        $this->assertInstanceOf(DateTimeImmutable::class, $date);
        $this->assertSame('1766361234.567891', $date->format('U.u'));
        $this->assertNull($this->userLockedAt(null)->getTokensRevokedBeforeDate());
    }

    // -------------------------------------------------------------------------
    // grants (refresh tokens, authorization codes) against the lock that revoked the tokens
    // -------------------------------------------------------------------------

    public function testAGrantCreatedAtOrBeforeALockThatRevokedTheTokensCannotBeRedeemed(): void
    {
        $user = $this->userLockedAt(1766361234567891, 1766361234567891);
        // created_at has a resolution of one second: the second of the lock counts as before it
        $this->assertTrue($user->hasLockRevokedGrantsCreatedAt(DateTimeImmutable::createFromFormat('U', '1766361234')));
        $this->assertTrue($user->hasLockRevokedGrantsCreatedAt(DateTimeImmutable::createFromFormat('U', '1766361000')));
        $this->assertFalse($user->hasLockRevokedGrantsCreatedAt(DateTimeImmutable::createFromFormat('U', '1766361235')));
    }

    public function testNoGrantIsRevokedByAUserThatWasNeverLockedOrWasLockedWithoutRevoking(): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->assertFalse($this->userLockedAt(null)->hasLockRevokedGrantsCreatedAt($now));
        // the automatic lock ends the sessions but revokes nothing
        $this->assertFalse($this->userLockedAt(1766361234567891, null)->hasLockRevokedGrantsCreatedAt(new DateTimeImmutable('@1766361000')));
    }

    // -------------------------------------------------------------------------
    // the logout cutoff, the part kept in the cache
    // -------------------------------------------------------------------------

    public function testTheLogoutCutoffIsWrittenWithAnExpiration(): void
    {
        $cache = Mockery::mock(ICacheService::class);
        $cache->shouldReceive('setSingleValue')
            ->once()
            ->with(UserSessionsInvalidation::loggedOutAtKey(self::UserId), Mockery::type('string'), Mockery::on(fn($ttl) => is_int($ttl) && $ttl > 0));

        UserSessionsInvalidation::markLoggedOut($cache, self::UserId);
    }
}
