<?php
namespace Tests\unit;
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

use App\Http\Utils\IUserIPHelperProvider;
use App\Services\Auth\LoginCaptchaGateService;
use Tests\TestCase;

/**
 * Class LoginCaptchaGateServiceTest
 * @package Tests\unit
 */
final class LoginCaptchaGateServiceTest extends TestCase
{
    /**
     * The client address the gate sees; each test picks its own, the cache outlives a test.
     */
    private string $client_ip = '';

    private LoginCaptchaGateService $gate;

    protected function setUp(): void
    {
        parent::setUp();
        $ip_helper = new class($this) implements IUserIPHelperProvider {
            public function __construct(private LoginCaptchaGateServiceTest $test) {}
            public function getCurrentUserIpAddress(): string { return $this->test->clientIp(); }
            public function getEdgeClientIpAddress(): string { return $this->test->clientIp(); }
        };
        $this->gate = new LoginCaptchaGateService($ip_helper);
        $this->startNewSession();
    }

    public function clientIp(): string
    {
        return $this->client_ip;
    }

    private function startNewSession(): void
    {
        $this->app['session']->driver()->flush();
    }

    private static function randomIpv6Slash64(): string
    {
        return sprintf('2001:db8:%x:%x', random_int(0, 0xffff), random_int(0, 0xffff));
    }

    private static function randomUsername(): string
    {
        return sprintf('nobody.%s@doesnotexist.example', bin2hex(random_bytes(6)));
    }

    /**
     * A failed login from $ip, in a new session, for a username no other attempt uses.
     */
    private function failFrom(string $ip): void
    {
        $this->client_ip = $ip;
        $this->startNewSession();
        $username = self::randomUsername();
        $this->gate->reserveAttempt($username);
        $this->gate->registerFailedAttempt($username);
    }

    private function attemptsFrom(string $ip): int
    {
        $this->client_ip = $ip;
        $this->startNewSession();
        return $this->gate->getFailedAttempts(null);
    }

    public function testAddressesInOneIpv6Slash64ShareTheCounter(): void
    {
        $slash64 = self::randomIpv6Slash64();
        $this->failFrom($slash64 . '::1');
        $this->failFrom($slash64 . ':1:2:3:4');

        $this->assertSame(2, $this->attemptsFrom($slash64 . ':ffff:ffff:ffff:ffff'));
    }

    public function testAnotherIpv6Slash64HasItsOwnCounter(): void
    {
        $this->failFrom(self::randomIpv6Slash64() . '::1');

        $this->assertSame(0, $this->attemptsFrom(self::randomIpv6Slash64() . '::1'));
    }

    public function testIpv4AddressesAreCountedOneByOne(): void
    {
        $ip = sprintf('198.51.100.%d', random_int(1, 253));
        $this->failFrom($ip);

        $this->assertSame(1, $this->attemptsFrom($ip));
        $next = long2ip(ip2long($ip) + 1);
        $this->assertSame(0, $this->attemptsFrom($next));
    }

    public function testAnIpv4MappedAddressCountsAsItsIpv4Address(): void
    {
        $ip = sprintf('203.0.113.%d', random_int(1, 253));
        $this->failFrom('::ffff:' . $ip);

        $this->assertSame(1, $this->attemptsFrom($ip));
        // by its /64 every IPv4-mapped address would share one counter
        $this->assertSame(0, $this->attemptsFrom('::ffff:' . long2ip(ip2long($ip) + 1)));
    }

    public function testAttemptsReservedAtTheSameTimeGetDifferentCounts(): void
    {
        $this->client_ip = self::randomIpv6Slash64() . '::1';
        $counts = [];
        // three logins from three sessions, none of them finished yet
        for ($i = 0; $i < 3; $i++) {
            $this->startNewSession();
            $counts[] = $this->gate->reserveAttempt(self::randomUsername());
        }

        $this->assertSame([0, 1, 2], $counts);
    }

    public function testAFailedAttemptIsCountedOnce(): void
    {
        $this->client_ip = self::randomIpv6Slash64() . '::1';
        $username = self::randomUsername();

        $this->assertSame(0, $this->gate->reserveAttempt($username));
        $this->assertSame(1, $this->gate->registerFailedAttempt($username));
        $this->assertSame(1, $this->gate->getFailedAttempts($username));
    }

    public function testAReleasedAttemptLeavesTheCountersAsTheyWere(): void
    {
        $this->client_ip = self::randomIpv6Slash64() . '::1';
        $username = self::randomUsername();
        $this->gate->reserveAttempt($username);
        $this->gate->registerFailedAttempt($username);

        $this->startNewSession();
        $this->gate->reserveAttempt($username);
        $this->gate->releaseAttempt($username);

        $this->assertSame(1, $this->gate->getFailedAttempts($username));
        $this->startNewSession();
        $this->assertSame(1, $this->gate->getFailedAttempts(null), 'the IP counter');
    }

    public function testASuccessfulLoginClearsTheUsernameButKeepsTheIpFailures(): void
    {
        $this->client_ip = self::randomIpv6Slash64() . '::1';
        $username = self::randomUsername();
        for ($i = 0; $i < 2; $i++) {
            $this->gate->reserveAttempt($username);
            $this->gate->registerFailedAttempt($username);
        }

        $this->gate->reserveAttempt($username);
        $this->gate->registerSuccessfulLogin($username);

        // the session counter is cleared and the IP counter is back to its two failures
        $this->assertSame(2, $this->gate->getFailedAttempts(null));
        // from another address, only the username counter counts: it is cleared
        $this->client_ip = self::randomIpv6Slash64() . '::1';
        $this->assertSame(0, $this->gate->getFailedAttempts($username));
    }
}
