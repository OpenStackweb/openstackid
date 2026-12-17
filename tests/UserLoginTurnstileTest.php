<?php
namespace Tests;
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

use App\Services\Auth\ILoginCaptchaGateService;
use Auth\User;
use LaravelDoctrine\ORM\Facades\EntityManager;
use RyanChandler\LaravelCloudflareTurnstile\Facades\Turnstile;

/**
 * Class UserLoginTurnstileTest
 *
 * Covers Cloudflare Turnstile in UserController::postLogin(). The captcha is required once
 * any server-side counter (ILoginCaptchaGateService) reaches the threshold:
 *  - this session's failed logins;
 *  - the client IP's, so a new session does not start again from zero;
 *  - the submitted username's, counted whether or not the account exists.
 * A counter sent in the request body is ignored.
 */
final class UserLoginTurnstileTest extends BrowserKitTestCase
{
    private const LOGIN_URL = '/auth/login';
    // Matches ServerConfigurationService::DefaultMaxFailedLoginAttempts2ShowCaptcha
    private const CAPTCHA_THRESHOLD = 3;
    // A seeded account and its seed password (as in TwoFactorLoginFlowTest), for the tests that
    // need a known account or an accepted password: TEST_USER_* need not match the seeded data.
    private const SEEDED_EMAIL    = 'sebastian@tipit.net';
    private const SEEDED_PASSWORD = '1Qaz2wsx!9';

    private ?string $testEmail = null;
    private ?string $testPassword = null;

    /**
     * This test's client address. The IP and username counters live in the cache for the
     * window, so each test uses its own address and usernames to start from zero.
     */
    private string $clientIp;

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        // read into locals first: assigning null to the typed string properties would
        // throw a TypeError before the skip guard below can run
        $testEmail = env('TEST_USER_EMAIL');
        $testPassword = env('TEST_USER_PASSWORD');
        if (empty($testEmail) || empty($testPassword)) {
            $this->markTestSkipped('TEST_USER_EMAIL and TEST_USER_PASSWORD env vars are required.');
        }
        $this->testEmail = $testEmail;
        $this->testPassword = $testPassword;
        $this->clientIp = $this->randomClientIp();
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * A public address from the IPv6 documentation prefix (2001:db8::/32), so
     * getEdgeClientIpAddress() takes it as the client's, in a /64 no other test uses.
     */
    private function randomClientIp(): string
    {
        return $this->randomIpv6Slash64() . '::1';
    }

    /**
     * A /64 of the IPv6 documentation prefix, written as its first four groups: the IP
     * counter keeps an IPv6 address by its /64, so this is what no two tests may share.
     */
    private function randomIpv6Slash64(): string
    {
        return sprintf('2001:db8:%x:%x', random_int(0, 0xffff), random_int(0, 0xffff));
    }

    private function randomUnknownUsername(): string
    {
        return sprintf('nobody.%s@doesnotexist.example', bin2hex(random_bytes(6)));
    }

    private function liveSession()
    {
        return $this->app['session']->driver();
    }

    /**
     * A new session for the next request, as a client gets by dropping its cookie: the
     * in-memory store keeps the attributes between requests of a test otherwise.
     */
    private function startNewSession(): void
    {
        $this->liveSession()->flush();
    }

    private function getLoginPage(?string $ip = null): string
    {
        return $this->call('GET', self::LOGIN_URL, [], [], [], ['REMOTE_ADDR' => $ip ?? $this->clientIp])->getContent();
    }

    private function postLogin(array $overrides = [], ?string $ip = null)
    {
        // GET the login page first so the session (and its CSRF token) is established,
        // mirroring how a real browser submits the form.
        $this->getLoginPage($ip);

        return $this->call('POST', self::LOGIN_URL, array_merge([
            'username' => $this->testEmail,
            'password' => $this->testPassword,
            'flow' => 'password',
            '_token' => $this->liveSession()->token(),
        ], $overrides), [], [], ['REMOTE_ADDR' => $ip ?? $this->clientIp]);
    }

    /**
     * Wrong credentials for $username, $times times, each time from a fresh login page.
     */
    private function failLogins(string $username, int $times, ?string $ip = null): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->postLogin(['username' => $username, 'password' => 'wrong-password'], $ip);
        }
    }

    private function seedSessionCounter(int $attempts): void
    {
        $this->getLoginPage();
        $this->liveSession()->put(ILoginCaptchaGateService::FailedAttemptsSessionKey, $attempts);
    }

    private function fakeTurnstilePass(): void
    {
        Turnstile::fake(); // FakeClient defaults to shouldPass=true → returns SiteverifyResponse::success()
    }

    private function fakeTurnstileFail(): void
    {
        Turnstile::fake()->expired(); // FakeClient returns failure(['timeout-or-duplicate'])
    }

    /**
     * BrowserKitTesting's assertSessionHasErrors/assertSessionMissing target
     * $app['session.store'], which is a fresh Store singleton never populated by
     * the request's StartSession middleware ($app['session']->driver()). Use the
     * live session driver instead.
     */
    private function sessionHasValidationError(string $field): bool
    {
        $errors = $this->liveSession()->get('errors');
        return $errors !== null && $errors->has($field);
    }

    private function getTestUser(): User
    {
        return EntityManager::getRepository(User::class)
            ->findOneBy(['identifier' => 'sebastian.marcet']);
    }

    // -------------------------------------------------------------------------
    // 1. Only server-side counters decide the captcha
    // -------------------------------------------------------------------------

    public function testRequestSuppliedLoginAttemptsIsIgnored(): void
    {
        // a client claiming to be at the threshold does not make the captcha required...
        $this->postLogin([
            'username' => $this->randomUnknownUsername(),
            'password' => 'irrelevant',
            'login_attempts' => self::CAPTCHA_THRESHOLD,
        ]);

        $this->assertFalse(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'A login_attempts value in the request body must not require the captcha'
        );

        // ...and a client claiming zero does not skip it
        $this->seedSessionCounter(self::CAPTCHA_THRESHOLD);
        $this->postLogin([
            'username' => $this->randomUnknownUsername(),
            'password' => 'irrelevant',
            'login_attempts' => 0,
        ]);

        $this->assertTrue(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'login_attempts=0 in the request body must not skip the captcha'
        );
    }

    public function testNoFailuresNoCaptchaRequired(): void
    {
        $this->postLogin([
            'username' => $this->randomUnknownUsername(),
            'password' => 'irrelevant',
        ]);

        $this->assertFalse(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'Turnstile must not be required before any failed login'
        );
    }

    // -------------------------------------------------------------------------
    // 2. The three counters
    // -------------------------------------------------------------------------

    public function testUnknownUsernameFailuresCountTowardTheThreshold(): void
    {
        $this->failLogins($this->randomUnknownUsername(), self::CAPTCHA_THRESHOLD - 1);
        $this->postLogin();
        $this->assertFalse(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'Turnstile must not be required below the threshold'
        );

        $this->failLogins($this->randomUnknownUsername(), 1);
        $this->postLogin();
        $this->assertTrue(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'Failures for usernames that do not exist must count like any other'
        );
    }

    public function testNewSessionFromTheSameIpStillRequiresCaptcha(): void
    {
        $this->failLogins($this->randomUnknownUsername(), self::CAPTCHA_THRESHOLD);

        $this->startNewSession();
        $this->postLogin(['username' => $this->randomUnknownUsername(), 'password' => 'irrelevant']);

        $this->assertTrue(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'A new session must not reset the client IP counter'
        );
    }

    public function testNewAddressInTheSameIpv6Slash64StillRequiresCaptcha(): void
    {
        // one host takes a new address in its /64, a new session and a new username each time
        $slash64 = $this->randomIpv6Slash64();
        for ($i = 1; $i <= self::CAPTCHA_THRESHOLD; $i++) {
            $this->startNewSession();
            $this->failLogins($this->randomUnknownUsername(), 1, sprintf('%s::%x', $slash64, $i));
        }

        $this->startNewSession();
        $this->postLogin(
            ['username' => $this->randomUnknownUsername(), 'password' => 'irrelevant'],
            $slash64 . ':ffff:ffff:ffff:ffff'
        );

        $this->assertTrue(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'Addresses in one IPv6 /64 must share the client IP counter'
        );
    }

    public function testNewSessionFromAnotherIpStillRequiresCaptchaForTheSameUsername(): void
    {
        $username = $this->randomUnknownUsername();
        $this->failLogins($username, self::CAPTCHA_THRESHOLD);

        $this->startNewSession();
        $this->postLogin(['username' => $username, 'password' => 'irrelevant'], $this->randomClientIp());
        $this->assertTrue(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'Rotating session and IP must not reset the username counter'
        );

        $this->startNewSession();
        $this->postLogin(['username' => $this->randomUnknownUsername(), 'password' => 'irrelevant'], $this->randomClientIp());
        $this->assertFalse(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'Another username from another IP in a new session starts from zero'
        );
    }

    public function testCaptchaRequiredForUnknownUsernameWhenSessionAtThreshold(): void
    {
        // same answer for a registered account and for one that does not exist
        $this->seedSessionCounter(self::CAPTCHA_THRESHOLD);
        $this->postLogin(['password' => 'irrelevant']);
        $this->assertTrue(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'Turnstile must be required for a registered username at the threshold'
        );

        $this->seedSessionCounter(self::CAPTCHA_THRESHOLD);
        $this->postLogin(['username' => $this->randomUnknownUsername(), 'password' => 'irrelevant']);
        $this->assertTrue(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'Turnstile must be required for an unknown username at the threshold'
        );
    }

    public function testSuccessfulLoginClearsSessionCounter(): void
    {
        $this->fakeTurnstilePass();
        $this->seedSessionCounter(self::CAPTCHA_THRESHOLD);

        $this->postLogin([
            'username' => self::SEEDED_EMAIL,
            'password' => self::SEEDED_PASSWORD,
            'cf-turnstile-response' => 'dummy-token-accepted-by-mock',
        ]);

        $this->assertFalse(
            $this->liveSession()->has(ILoginCaptchaGateService::FailedAttemptsSessionKey),
            'A correct password must clear the session counter'
        );
    }

    // -------------------------------------------------------------------------
    // 3. What the login form is told
    // -------------------------------------------------------------------------

    public function testFailedLoginFlashesTheAccountCountAndTheCaptchaCountSeparately(): void
    {
        // the seeded account: getTestUser() loads it, and it starts with no failed logins
        $this->postLogin(['username' => self::SEEDED_EMAIL, 'password' => 'wrong-password']);

        // the lockout warning keeps using the account's own failed logins
        $this->assertSame(1, $this->getTestUser()->getLoginFailedAttempt());
        $this->assertSame(1, $this->liveSession()->get('login_attempts'));
        $this->assertSame(1, $this->liveSession()->get(ILoginCaptchaGateService::CaptchaAttemptsSessionKey));
    }

    public function testLoginScreenEmitsCaptchaConfigAfterAFailedLogin(): void
    {
        $this->failLogins($this->randomUnknownUsername(), self::CAPTCHA_THRESHOLD);

        // errorLogin() flashes the counters; the redirect renders login.blade.php with them
        $html = $this->getLoginPage();

        $this->assertStringContainsString('captchaPublicKey', $html);
        $this->assertStringContainsString('config.maxLoginAttempts2ShowCaptcha = ' . self::CAPTCHA_THRESHOLD, $html);
        $this->assertStringContainsString('config.captchaAttempts = ' . self::CAPTCHA_THRESHOLD, $html);
    }

    public function testLoginScreenEmitsCaptchaConfigOnAFreshVisitWhenTheIpIsAtThreshold(): void
    {
        $this->failLogins($this->randomUnknownUsername(), self::CAPTCHA_THRESHOLD);
        // a visit that does not follow a failed POST: nothing flashed, new session
        $this->startNewSession();

        $html = $this->getLoginPage();

        $this->assertStringContainsString('config.maxLoginAttempts2ShowCaptcha = ' . self::CAPTCHA_THRESHOLD, $html);
        $this->assertStringContainsString('config.captchaAttempts = ' . self::CAPTCHA_THRESHOLD, $html);
    }

    public function testLoginScreenOmitsCaptchaConfigWithoutFailures(): void
    {
        $html = $this->getLoginPage();

        $this->assertStringNotContainsString('config.captchaAttempts', $html);
    }

    // -------------------------------------------------------------------------
    // 4. The captcha token itself, once required
    // -------------------------------------------------------------------------

    public function testMissingTurnstileResponseFailsValidationWhenAtThreshold(): void
    {
        $this->seedSessionCounter(self::CAPTCHA_THRESHOLD);

        $this->postLogin(); // no cf-turnstile-response

        $this->assertTrue(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'Expected a validation error for cf-turnstile-response when the session is at threshold'
        );
    }

    public function testLoginAtThresholdWithValidTokenPassesValidation(): void
    {
        $this->fakeTurnstilePass();
        $this->seedSessionCounter(self::CAPTCHA_THRESHOLD);

        $this->postLogin(['cf-turnstile-response' => 'dummy-token-accepted-by-mock']);

        $this->assertFalse(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'A valid Turnstile token must clear the captcha validation rule'
        );
    }

    public function testExpiredTurnstileTokenFailsValidation(): void
    {
        // Cloudflare API returns success=false (expired / already-used token)
        $this->fakeTurnstileFail();
        $this->seedSessionCounter(self::CAPTCHA_THRESHOLD);

        $this->postLogin(['cf-turnstile-response' => 'expired-or-invalid-token']);

        $this->assertTrue(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'An expired or invalid Turnstile token must produce a validation error'
        );
    }

    public function testUnsolvedCaptchaEmptyTokenFailsValidation(): void
    {
        $this->seedSessionCounter(self::CAPTCHA_THRESHOLD);

        // Empty string triggers the 'required' rule before any Cloudflare call
        $this->postLogin(['cf-turnstile-response' => '']);

        $this->assertTrue(
            $this->sessionHasValidationError('cf-turnstile-response'),
            'An empty Turnstile response must be rejected by the required rule'
        );
    }
}
