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

    public function registerFailedAttempt(?string $username): int
    {
        $window_seconds = $this->windowSeconds();

        $session_attempts = (int)Session::get(self::FailedAttemptsSessionKey, 0) + 1;
        Session::put(self::FailedAttemptsSessionKey, $session_attempts);

        // RateLimiter::increment() is an atomic INCR on the cache store, and its window starts
        // at the first failure and does not slide (same as TwoFactorRateLimitService).
        $attempts = max($session_attempts, RateLimiter::increment($this->ipKey(), $window_seconds));

        $username_key = $this->usernameKey($username);
        if (!is_null($username_key)) {
            $attempts = max($attempts, RateLimiter::increment($username_key, $window_seconds));
        }

        return $attempts;
    }

    public function clear(?string $username): void
    {
        Session::forget(self::FailedAttemptsSessionKey);

        $username_key = $this->usernameKey($username);
        if (!is_null($username_key)) {
            RateLimiter::clear($username_key);
        }
    }

    private function windowSeconds(): int
    {
        return max(1, (int)Config::get('auth.login_captcha.window_minutes', 15)) * 60;
    }

    private function ipKey(): string
    {
        return self::CacheKeyPrefix . 'ip:' . $this->ip_helper->getEdgeClientIpAddress();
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
