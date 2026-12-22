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

use Auth\UserSessionsInvalidation;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use Utils\Services\ICacheService;

/**
 * Class UserSessionsInvalidationTest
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
     * session.lifetime is an idle timeout: a session that requests a public route (/oauth2/check-session) is
     * renewed without going through the check, so the marker of a lock must never expire. The logout cutoff
     * only has to outlive the id_tokens, so it keeps its expiration.
     */
    public function testTheMarkerOfALockDoesNotExpireButTheLogoutCutoffDoes(): void
    {
        $cache = Mockery::mock(ICacheService::class);
        // exactly two arguments: no ttl
        $cache->shouldReceive('setSingleValue')
            ->once()
            ->with(UserSessionsInvalidation::lockedAtKey(self::UserId), Mockery::type('string'));
        $cache->shouldReceive('setSingleValue')
            ->once()
            ->with(UserSessionsInvalidation::loggedOutAtKey(self::UserId), Mockery::type('string'), Mockery::on(fn($ttl) => is_int($ttl) && $ttl > 0));

        UserSessionsInvalidation::mark($cache, self::UserId);
    }

    private function cacheWithMarker(?string $locked_at): ICacheService
    {
        $cache = Mockery::mock(ICacheService::class);
        $cache->shouldReceive('getSingleValue')
            ->with(UserSessionsInvalidation::lockedAtKey(self::UserId))
            ->andReturn($locked_at);
        return $cache;
    }

    public function testASessionStampedBeforeOrAtTheLockIsInvalidated(): void
    {
        $cache = $this->cacheWithMarker('1000.500000');
        $this->assertTrue(UserSessionsInvalidation::isInvalidated($cache, self::UserId, 999.9));
        $this->assertTrue(UserSessionsInvalidation::isInvalidated($cache, self::UserId, 1000.5));
    }

    public function testASessionStampedAfterTheLockIsNot(): void
    {
        $cache = $this->cacheWithMarker('1000.500000');
        $this->assertFalse(UserSessionsInvalidation::isInvalidated($cache, self::UserId, 1000.6));
    }

    public function testASessionWithoutStampPredatesTheMarker(): void
    {
        $cache = $this->cacheWithMarker('1000.500000');
        $this->assertTrue(UserSessionsInvalidation::isInvalidated($cache, self::UserId, null));
    }

    public function testNothingIsInvalidatedWithoutAMarker(): void
    {
        $cache = $this->cacheWithMarker(null);
        $this->assertFalse(UserSessionsInvalidation::isInvalidated($cache, self::UserId, null));
        $this->assertFalse(UserSessionsInvalidation::isInvalidated($cache, self::UserId, 1.0));
    }
}
