<?php

namespace App\Services\Auth;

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

use Auth\Exceptions\TwoFactorRateLimitedException;
use Auth\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;
use models\exceptions\ValidationException;

/**
 * Class TwoFactorRateLimitService
 * @package App\Services\Auth
 */
final class TwoFactorRateLimitService implements ITwoFactorRateLimitService
{
    public function isRateLimited(string $action, string|int $subject): bool
    {
        [$maxAttempts, ] = $this->limitsFor($action);
        return RateLimiter::tooManyAttempts($this->cacheKey($action, $subject), $maxAttempts);
    }

    public function increment(string $action, string|int $subject): void
    {
        [, $windowSeconds] = $this->limitsFor($action);

        // Fixed window: RateLimiter::hit() sets a companion "resets at" timer
        // key once (only if absent) and bumps the counter while preserving
        // that timer, so the window starts at the first hit and does not
        // slide - same semantics the previous hand-rolled Cache::add()+
        // increment() had, but this also gives us availableIn() for
        // Retry-After without a driver-specific TTL query.
        RateLimiter::hit($this->cacheKey($action, $subject), $windowSeconds);
    }

    public function consume(string $action, string|int $subject): int
    {
        [, $windowSeconds] = $this->limitsFor($action);

        // Same fixed-window semantics as increment(); increment() on the
        // limiter returns the post-increment count from the cache store's
        // atomic INCR (Redis in every deployed environment).
        return RateLimiter::increment($this->cacheKey($action, $subject), $windowSeconds);
    }

    public function refund(string $action, string|int $subject): void
    {
        [, $windowSeconds] = $this->limitsFor($action);
        RateLimiter::decrement($this->cacheKey($action, $subject), $windowSeconds);
    }

    public function getLimit(string $action): int
    {
        [$maxAttempts, ] = $this->limitsFor($action);
        return $maxAttempts;
    }

    public function getWindowSeconds(string $action): int
    {
        [, $windowSeconds] = $this->limitsFor($action);
        return $windowSeconds;
    }

    public function getRetryAfterSeconds(string $action, string|int $subject): int
    {
        return RateLimiter::availableIn($this->cacheKey($action, $subject));
    }

    public function confirmPassword(User $user, ?int $subject, ?string $password): void
    {
        $action = self::ActionPasswordConfirm;

        if (!is_null($subject)) {
            $attempts = $this->consume($action, $subject);
            if ($attempts > $this->getLimit($action)) {
                // the rejected request must not keep its reservation
                $this->refund($action, $subject);
                throw new TwoFactorRateLimitedException(
                    $this->getRetryAfterSeconds($action, $subject),
                    $this->getLimit($action),
                    self::RATE_LIMIT_MESSAGE
                );
            }
        }

        if (is_null($password))
            throw new ValidationException("current_password is needed.");

        if (!$user->checkPassword(trim($password)))
            throw new ValidationException("current_password is not correct.");

        if (!is_null($subject))
            $this->refund($action, $subject);
    }

    /**
     * @param string $action
     * @return array{0:int,1:int} [maxAttempts, windowSeconds]
     */
    private function limitsFor(string $action): array
    {
        if ($action === self::ActionResend) {
            return [
                (int) Config::get('two_factor.rate_limit.max_otp_requests', 5),
                (int) Config::get('two_factor.rate_limit.otp_window_minutes', 15) * 60,
            ];
        }

        if ($action === self::ActionOtp) {
            return [
                (int) Config::get('two_factor.rate_limit.max_otp_email_requests', 5),
                (int) Config::get('two_factor.rate_limit.otp_email_window_minutes', 15) * 60,
            ];
        }

        if ($action === self::ActionEnroll) {
            return [
                (int) Config::get('two_factor.rate_limit.max_enroll_requests', 5),
                (int) Config::get('two_factor.rate_limit.enroll_window_minutes', 15) * 60,
            ];
        }

        if ($action === self::ActionPasswordConfirm) {
            return [
                (int) Config::get('two_factor.rate_limit.max_password_confirm_attempts', 5),
                (int) Config::get('two_factor.rate_limit.password_confirm_window_minutes', 15) * 60,
            ];
        }

        return [
            (int) Config::get('two_factor.rate_limit.max_attempts', 3),
            (int) Config::get('two_factor.rate_limit.window_seconds', 900),
        ];
    }

    /**
     * @param string $action
     * @param string|int $subject a user id for session-keyed actions, or a raw
     *                            (already-canonicalized) subject string for ActionOtp
     * @return string
     */
    private function cacheKey(string $action, string|int $subject): string
    {
        return sprintf('%s%s:%s', self::RATE_LIMIT_CACHE_KEY_PREFIX, $action, $subject);
    }
}
