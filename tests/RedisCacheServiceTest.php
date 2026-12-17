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

use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Services\Utils\RedisCacheService;

/**
 * Class RedisCacheServiceTest
 * @package Tests
 */
final class RedisCacheServiceTest extends TestCase
{
    const Key = 'redis-cache-service-test';

    protected function setUp(): void
    {
        parent::setUp();
        Redis::purge();
        Redis::enableEvents();
        Redis::connection()->del(self::Key);
    }

    protected function tearDown(): void
    {
        Redis::connection()->del(self::Key);
        parent::tearDown();
    }

    public function testAddSingleValueKeepsTheFirstValue(): void
    {
        $service = new RedisCacheService();

        $this->assertSame(1, $service->addSingleValue(self::Key, 'first', 240));
        $this->assertSame(0, $service->addSingleValue(self::Key, 'second', 900));

        $this->assertSame('first', $service->getSingleValue(self::Key));
        $this->assertEqualsWithDelta(240, $service->ttl(self::Key), 2);
    }

    public function testAddSingleValueWithoutTimeToLiveDoesNotExpire(): void
    {
        $service = new RedisCacheService();

        $this->assertSame(1, $service->addSingleValue(self::Key, 'first'));
        $this->assertSame(0, $service->addSingleValue(self::Key, 'second'));

        $this->assertSame('first', $service->getSingleValue(self::Key));
        $this->assertSame(-1, $service->ttl(self::Key));
    }

    public function testAddSingleValueExpiresEvenIfTheProcessStopsAfterTheFirstCommand(): void
    {
        $stop = true;
        Redis::connection()->listen(function () use (&$stop) {
            if (!$stop) return;
            $stop = false;
            throw new RuntimeException('process stopped');
        });
        $service = new RedisCacheService();

        try {
            $service->addSingleValue(self::Key, 'first', 240);
            $this->fail('the process was not stopped');
        } catch (RuntimeException $ex) {
            $this->assertSame('process stopped', $ex->getMessage());
        }

        $this->assertSame('first', $service->getSingleValue(self::Key));
        $this->assertEqualsWithDelta(240, $service->ttl(self::Key), 2);
    }
}
