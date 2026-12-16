<?php namespace App\Services\Auth;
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
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;

/**
 * Class LoginCaptchaGateService
 * @package App\Services\Auth
 */
final class LoginCaptchaGateService implements ILoginCaptchaGateService
{
    private const CacheKeyPrefix = 'login_captcha:';

    /**
     * @var IUserIPHelperProvider
     */
    private $ip_helper;

    public function __construct(IUserIPHelperProvider $ip_helper)
    {
        $this->ip_helper = $ip_helper;
    }

    public function getFailedAttempts(?string $username): int
    {
        $attempts = max(
            (int)Session::get(self::FailedAttemptsSessionKey, 0),
            (int)RateLimiter::attempts($this->ipKey())
        );

        $username_key = $this->usernameKey($username);
        if (!is_null($username_key)) {
            $attempts = max($attempts, (int)RateLimiter::attempts($username_key));
        }

        return $attempts;
    }

    public function reserveAttempt(?string $username): int
    {
        $window_seconds = $this->windowSeconds();

        // RateLimiter::increment() is an atomic INCR on the cache store, so attempts that run
        // at the same time get different counts. Its window starts at the first attempt and
        // does not slide (same as TwoFactorRateLimitService).
        $attempts = max(
            (int)Session::get(self::FailedAttemptsSessionKey, 0),
            RateLimiter::increment($this->ipKey(), $window_seconds) - 1
        );

        $username_key = $this->usernameKey($username);
        if (!is_null($username_key)) {
            $attempts = max($attempts, RateLimiter::increment($username_key, $window_seconds) - 1);
        }

        return $attempts;
    }

    public function registerFailedAttempt(?string $username): int
    {
        // the IP and username counters already hold this attempt (reserveAttempt())
        Session::put(self::FailedAttemptsSessionKey, (int)Session::get(self::FailedAttemptsSessionKey, 0) + 1);

        return $this->getFailedAttempts($username);
    }

    public function registerSuccessfulLogin(?string $username): void
    {
        Session::forget(self::FailedAttemptsSessionKey);
        $this->takeBack($this->ipKey());

        $username_key = $this->usernameKey($username);
        if (!is_null($username_key)) {
            RateLimiter::clear($username_key);
        }
    }

    public function releaseAttempt(?string $username): void
    {
        $this->takeBack($this->ipKey());

        $username_key = $this->usernameKey($username);
        if (!is_null($username_key)) {
            $this->takeBack($username_key);
        }
    }

    /**
     * Takes one reserved attempt back off a counter. When the window ended after the
     * reservation, the counter is gone and stays so: decrementing would start the next window
     * at -1.
     */
    private function takeBack(string $key): void
    {
        if ((int)RateLimiter::attempts($key) > 0) {
            RateLimiter::decrement($key, $this->windowSeconds());
        }
    }

    private function windowSeconds(): int
    {
        return max(1, (int)Config::get('auth.login_captcha.window_minutes', 15)) * 60;
    }

    private function ipKey(): string
    {
        return self::CacheKeyPrefix . 'ip:' . self::clientBucket($this->ip_helper->getEdgeClientIpAddress());
    }

    /**
     * The address the IP counter is kept for. One IPv6 host usually holds a whole /64 and can
     * pick a new address in it for every request, so an IPv6 address counts by its /64. An
     * IPv4-mapped address (::ffff:a.b.c.d) counts as its IPv4 address: by /64 all of them
     * would share one counter.
     * @param string $ip
     * @return string
     */
    private static function clientBucket(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) return $ip;

        $packed = inet_pton($ip);
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /**
     * Hashed, so the cache does not hold the submitted usernames.
     * @param string|null $username
     * @return string|null
     */
    private function usernameKey(?string $username): ?string
    {
        $username = mb_strtolower(trim((string)$username));
        if ($username === '') return null;
        return self::CacheKeyPrefix . 'username:' . hash('sha256', $username);
    }
}
