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

/**
 * Interface ILoginCaptchaGateService
 *
 * Counts the failed logins that decide when the login form requires a captcha. The count
 * is the highest of three counters, all written by the server:
 *  - this session's failures;
 *  - the client IP's failures, so a new session does not start again from zero (an IPv6
 *    address counts by its /64, which one host can pick new addresses from);
 *  - the failures for the submitted username, counted the same whether or not the account
 *    exists, so the captcha does not reveal which usernames are registered.
 * The IP and username counters expire after a fixed window (auth.login_captcha.window_minutes).
 *
 * A login attempt is counted on the IP and username counters before its credentials are
 * checked (reserveAttempt()), so attempts that run at the same time each see their own
 * count. The caller then ends it with exactly one of registerFailedAttempt(),
 * registerSuccessfulLogin() or releaseAttempt().
 *
 * @package App\Services\Auth
 */
interface ILoginCaptchaGateService
{
    /**
     * This session's failed logins.
     */
    const FailedAttemptsSessionKey = 'captcha_failed_attempts';

    /**
     * Flashed for the login form: the count that decides whether it shows the captcha
     * (login_attempts stays the account's own count, for the lockout warning).
     */
    const CaptchaAttemptsSessionKey = 'captcha_attempts';

    /**
     * For the login form: the attempts counted so far, without counting a new one.
     * @param string|null $username the username, when it is known
     * @return int the attempts that count toward the captcha threshold
     */
    public function getFailedAttempts(?string $username): int;

    /**
     * Counts a login attempt on the IP and username counters before its credentials are
     * checked. Each counter takes one atomic increment, so two attempts never get the same count.
     * @param string|null $username the submitted username, when there is one
     * @return int the attempts counted before this one: the captcha is required when it
     * reaches the threshold
     */
    public function reserveAttempt(?string $username): int;

    /**
     * The reserved attempt failed: it stays on the IP and username counters and is added to
     * this session's.
     * @param string|null $username the username the attempt was reserved for
     * @return int the attempts including this one, as getFailedAttempts() would return them
     */
    public function registerFailedAttempt(?string $username): int;

    /**
     * The reserved attempt passed the credential check: clears this session's counter and the
     * username's, and takes the attempt back off the IP counter. The IP's failures stay until
     * the window ends: a login that succeeds does not give the address captcha-free attempts
     * against other accounts.
     * @param string|null $username the username the attempt was reserved for
     * @return void
     */
    public function registerSuccessfulLogin(?string $username): void;

    /**
     * The reserved attempt did not reach a credential check (a validation error) or ended in an
     * error: takes it back off the IP and username counters.
     * @param string|null $username the username the attempt was reserved for
     * @return void
     */
    public function releaseAttempt(?string $username): void;
}
