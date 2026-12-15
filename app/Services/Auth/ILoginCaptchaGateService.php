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
 *  - the client IP's failures, so a new session does not start again from zero;
 *  - the failures for the submitted username, counted the same whether or not the account
 *    exists, so the captcha does not reveal which usernames are registered.
 * The IP and username counters expire after a fixed window (auth.login_captcha.window_minutes).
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
     * Flashed for the login form: the count getFailedAttempts() returned, which decides whether
     * it shows the captcha (login_attempts stays the account's own count, for the lockout warning).
     */
    const CaptchaAttemptsSessionKey = 'captcha_attempts';

    /**
     * @param string|null $username the submitted username, when there is one
     * @return int the failed attempts that count toward the captcha threshold
     */
    public function getFailedAttempts(?string $username): int;

    /**
     * Records a failed login on the three counters.
     * @param string|null $username the submitted username, when there is one
     * @return int the failed attempts after this one, as getFailedAttempts() would return them
     */
    public function registerFailedAttempt(?string $username): int;

    /**
     * Clears this session's counter and the username's after a successful authentication.
     * The IP counter is left to expire: a login that succeeds does not give the address
     * captcha-free attempts against other accounts.
     * @param string|null $username
     * @return void
     */
    public function clear(?string $username): void;
}
