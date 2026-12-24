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

use RyanChandler\LaravelCloudflareTurnstile\Facades\Turnstile;
use App\libs\Auth\Factories\UserFactory;
use App\libs\Auth\Models\TwoFactorAuditLog;
use App\libs\Auth\Models\UserRecoveryCode;
use App\libs\Auth\Models\UserTrustedDevice;
use App\Mail\OAuth2PasswordlessOTPMail;
use App\Services\Auth\IDeviceTrustService;
use App\Services\Auth\IRecoveryCodeService;
use App\Services\Auth\ITwoFactorAuditService;
use App\Services\Auth\ITwoFactorRateLimitService;
use Auth\AuthHelper;
use Exception;
use Auth\Exceptions\AuthenticationException;
use Models\OAuth2\OAuth2OTP;
use OAuth2\Repositories\IClientRepository;
use OAuth2\Services\ITokenService;
use Auth\MFAConstants;
use Auth\User;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Session;
use App\libs\OAuth2\Repositories\IOAuth2OTPRepository;
use Auth\Repositories\IUserRecoveryCodeRepository;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Models\OAuth2\Client;
use OAuth2\OAuth2Protocol;
use OAuth2\Requests\OAuth2RequestMemento;
use OAuth2\Services\IMementoOAuth2SerializerService;
use Services\OAuth2\PrincipalService;
use Strategies\ILoginStrategy;
use Strategies\MFA\IMFAChallengeStrategy;
use Strategies\MFA\MFAChallengeStrategyFactory;
use Strategies\MFA\MFAPendingState;
use Illuminate\Support\Facades\URL;
use Utils\Services\IAuthService;
use Laravel\Socialite\Contracts\Provider as SocialiteProviderContract;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\Concerns\RememberedAccountsCookie;

/**
 * Integration tests for the MFA-gated password login flow wired into UserController.
 *
 * @package Tests
 */
final class TwoFactorLoginFlowTest extends OpenStackIDBaseTestCase
{
    use RememberedAccountsCookie;

    // Seeded super-admin (member of an enforced 2FA group, email verified, email_otp).
    private const ADMIN_EMAIL    = 'sebastian@tipit.net';
    private const SEED_PASSWORD  = '1Qaz2wsx!9';

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        Session::start();
        $this->flushRateLimitCounters();
    }

    protected function tearDown(): void
    {
        $this->flushRateLimitCounters();
        parent::tearDown();
    }

    private function flushRateLimitCounters(): void
    {
        $admin = EntityManager::getRepository(User::class)->getByEmailOrName(self::ADMIN_EMAIL);
        if ($admin) {
            $userId = $admin->getId();
            $prefix = ITwoFactorRateLimitService::RATE_LIMIT_CACHE_KEY_PREFIX;
            foreach (['verify', 'recovery', 'resend', 'enroll'] as $action) {
                Cache::forget("{$prefix}{$action}:{$userId}");
                // RateLimiter::hit() also writes a companion ":timer" key holding
                // the window's reset timestamp - must be cleared too, or a stale
                // timer from an earlier test leaks into a later one for this
                // same fixed subject (self::ADMIN_EMAIL's user id).
                Cache::forget("{$prefix}{$action}:{$userId}:timer");
            }
        }

        if ($admin) {
            $this->app->make(ITwoFactorRateLimitService::class)
                ->clear(ITwoFactorRateLimitService::ActionPasswordConfirm, $admin->getId());
        }

        // otp is keyed by the (lowercased) submitted email, not a user id -
        // clear every literal email this test class submits to that action.
        $otpPrefix = ITwoFactorRateLimitService::RATE_LIMIT_CACHE_KEY_PREFIX . ITwoFactorRateLimitService::ActionOtp . ':';
        foreach ([self::ADMIN_EMAIL, 'someone-else@example.com'] as $email) {
            Cache::forget($otpPrefix . strtolower($email));
            Cache::forget($otpPrefix . strtolower($email) . ':timer');
        }
    }

    // -------------------------------------------------------------------------
    // postLogin gate
    // -------------------------------------------------------------------------

    public function testAdminLoginTriggersMFAChallenge(): void
    {
        $response = $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        // The password flow submits as a native form POST, so the challenge
        // is delivered via the same redirect+session-flash mechanism as every
        // other login outcome (errorLogin()), not a live JSON response -
        // see testAdminLoginPersistsUIStateForRefreshResilience for the
        // session-state assertions the redirected page relies on.
        $this->assertResponseStatus(302, 'must redirect back to the login screen, same as errorLogin(), not return JSON');
        $this->assertFalse(Auth::check(), 'no session must be established when a challenge is required');

        $admin = $this->user(self::ADMIN_EMAIL);
        $this->assertGreaterThan(0, $this->countAudit($admin->getId(), TwoFactorAuditLog::EventChallengeIssued));
    }

    public function testAdminLoginPersistsUIStateForRefreshResilience(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        $this->assertSame('2fa', Session::get('flow'), 'a refresh mid-challenge must restore the 2FA screen, not the password form');
        $this->assertNotNull(Session::get('otp_length'));
        $this->assertNotNull(Session::get('otp_lifetime'));
        $this->assertNotNull(Session::get('otp_issued_at'), 'the issuance timestamp must be restorable so a refresh can seed the countdown with the REMAINING lifetime');
        $this->assertSame(User::MFAMethod_OTP, Session::get('mfa_method'), 'a refresh must restore the screen for the method actually challenged, not a hardcoded default');
        $this->assertSame(ILoginStrategy::MFA_REQUIRED, Session::get('error_code'), 'must match what DisplayResponseJsonStrategy sends native clients in its JSON body');
    }

    public function testRefreshMidChallengeSeedsCountdownWithRemainingLifetime(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        $lifetime = intval(Session::get('otp_lifetime'));
        $this->assertGreaterThan(0, $lifetime);

        // Simulate a refresh 100 seconds into the challenge.
        Session::put('otp_issued_at', time() - 100);

        $response = $this->action('GET', 'UserController@getLogin');
        $this->assertResponseOk();

        $this->assertSame(
            1,
            preg_match('/config\.otpLifetime = (\d+);/', $response->getContent(), $matches),
            'the login page must seed the countdown from session state'
        );
        $remaining = intval($matches[1]);
        // The countdown must be seeded with the REMAINING lifetime (~lifetime - 100),
        // not restart at the full TTL - otherwise the UI overstates how long the
        // code is valid and lets the user burn rate-limited attempts on a
        // server-expired code. +/-2s tolerance for clock ticks between requests.
        $this->assertLessThanOrEqual($lifetime - 98, $remaining);
        $this->assertGreaterThanOrEqual($lifetime - 102, $remaining);
    }

    public function testSuccessfulVerificationClearsUIState(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        $this->verify($code);

        $this->assertNull(Session::get('flow'), 'completed challenge must not leave the 2FA screen re-derivable from a stale refresh');
        $this->assertNull(Session::get('otp_length'));
        $this->assertNull(Session::get('otp_lifetime'));
        $this->assertNull(Session::get('otp_issued_at'));
        $this->assertNull(Session::get('mfa_method'));
        $this->assertNull(Session::get('error_code'));
        // Identity/display fields written by postLogin()'s challengeRequired()
        // payload must not survive a completed login either - otherwise a
        // later visitor on the same browser session inherits this identity.
        $this->assertNull(Session::get('username'));
        $this->assertNull(Session::get('user_fullname'));
        $this->assertNull(Session::get('user_pic'));
        $this->assertNull(Session::get('user_verified'));
        $this->assertNull(Session::get('user_is_active'));
    }

    public function testNonAdminWithoutMFALogsInNormally(): void
    {
        $email = $this->createPlainUser();

        $response = $this->postLogin($email, self::SEED_PASSWORD);

        $this->assertResponseStatus(302);
        $this->assertTrue(Auth::check(), 'a non-MFA user must get an authenticated session');
    }

    public function testPasswordLoginNoLongerHitsTheChallengeAfterTheUserDisabledTwoFactor(): void
    {
        $email = $this->createPlainUser();
        $user = $this->user($email);
        $recovery = $this->app->make(IRecoveryCodeService::class);
        $recovery->enableTwoFactorAndGenerateCodes($user, User::MFAMethod_OTP);

        // control: enrolled, the password alone does not log in
        $this->postLogin($email, self::SEED_PASSWORD);
        $this->assertFalse(Auth::check());
        $this->assertSame('2fa', Session::get('flow'));
        $this->resetLogin();

        $recovery->disableTwoFactor($user, self::SEED_PASSWORD, $user);

        $this->postLogin($email, self::SEED_PASSWORD);

        $this->assertResponseStatus(302);
        $this->assertTrue(Auth::check(), 'with 2FA off the password alone must log the user in');
        $this->assertNotSame('2fa', Session::get('flow'), 'no 2FA screen must be pending');
    }

    public function testGroupEnforcedUserIsStillChallengedAfterARefusedDisable(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);

        try {
            $this->app->make(IRecoveryCodeService::class)->disableTwoFactor($admin, self::SEED_PASSWORD, $admin);
            $this->fail('a group-enforced user must not be able to disable 2FA');
        } catch (\models\exceptions\ValidationException $ex) {
        }

        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        $this->assertFalse(Auth::check(), 'enforcement does not depend on the stored flag');
        $this->assertSame('2fa', Session::get('flow'));
    }

    // -------------------------------------------------------------------------
    // passwordless (flow=otp) login: a single-use code is an accepted single
    // factor for every user, the ones who require 2FA included. The second
    // factor is required only on password and social sign-in
    // (SDS idp-mfa.md §7.1 / Open Question #3).
    // -------------------------------------------------------------------------

    public function testEnforcedUserLogsInViaPasswordlessLoginWithoutChallenge(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $this->assertTrue($admin->shouldRequire2FA(), 'precondition: the account under test requires 2FA');
        $challenges_before = $this->countAudit($admin->getId(), TwoFactorAuditLog::EventChallengeIssued);

        $this->emitOTP(self::ADMIN_EMAIL);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        $signed_in_from = time();
        $this->postLoginOTP(self::ADMIN_EMAIL, $code);

        $this->assertTrue(Auth::check(), 'a valid single-use code must sign in a user who requires 2FA');
        $this->assertSame($admin->getId(), (int) Auth::id());
        $this->assertSame($admin->getId(), (int) Session::get(PrincipalService::UserIdParam), 'the principal must be registered');
        $this->assertGreaterThanOrEqual($signed_in_from, (int) Session::get(PrincipalService::AuthTimeParam), 'max_age needs a real auth_time');
        $this->assertSame([$admin->getId()], $this->responseAccountIds(), 'the web sign-in must remember the account');
        $this->assertNull(Session::get('flash_notice'), 'no rejection may be flashed');
        $this->assertNull(Session::get('flow'), 'neither the OTP screen nor a 2FA challenge may stay pending');
        $this->assertSame(
            $challenges_before,
            $this->countAudit($admin->getId(), TwoFactorAuditLog::EventChallengeIssued),
            'a single-use code sign-in must not issue a 2FA challenge'
        );

        EntityManager::clear();
        $this->assertEmpty(
            App::make(IOAuth2OTPRepository::class)->getByUserNameNotRedeemed(self::ADMIN_EMAIL),
            'the single-use code must be consumed by the sign-in'
        );
    }

    public function testInvalidOtpAgainstEnforcedUserDoesNotLeakMFAStatus(): void
    {
        // An invalid single-use code must be rejected the same way for an
        // account that requires 2FA and for one that does not: any difference
        // tells who has MFA to someone who never proved control of the inbox -
        // an account-enumeration oracle.
        //
        // Enumeration is about DISTINGUISHABILITY, not about one phrase: merely
        // asserting the absence of "two-factor authentication" would still pass
        // if some future enforced-only branch leaked a *differently* worded
        // message. So the enforced account's rejection is compared byte-for-byte
        // against a non-enforced control driven through the same endpoint with
        // the same bad code.
        $control_email = $this->createPlainUser();

        $this->emitOTP(self::ADMIN_EMAIL);
        $this->postLoginOTP(self::ADMIN_EMAIL, 'not-the-real-code');

        $this->assertFalse(Auth::check(), 'an invalid code must never authenticate');
        $this->assertResponseStatus(302);
        $enforced_notice = Session::get('flash_notice');
        $this->assertNotNull($enforced_notice, 'the enforced account must get a flashed rejection');

        // Cleared so the control's assertion cannot silently read the enforced
        // account's leftover flash and compare a value against itself.
        Session::forget('flash_notice');

        $this->emitOTP($control_email);
        $this->postLoginOTP($control_email, 'not-the-real-code');

        $this->assertFalse(Auth::check(), 'an invalid code must never authenticate the control account either');
        $this->assertResponseStatus(302);
        $control_notice = Session::get('flash_notice');
        $this->assertNotNull($control_notice, 'the control account must get a flashed rejection');

        $this->assertSame(
            $control_notice,
            $enforced_notice,
            'an invalid code must produce an identical rejection for an enforced and a non-enforced account - any difference is an enumeration oracle'
        );
        $this->assertStringNotContainsString(
            'two-factor authentication',
            $enforced_notice,
            'an invalid code must not leak that the account is MFA-enforced'
        );
    }

    public function testThreeWrongGuessesInvalidateTheSingleUseCode(): void
    {
        $this->emitOTP(self::ADMIN_EMAIL);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        for ($i = 0; $i < 3; $i++) {
            $this->postLoginOTP(self::ADMIN_EMAIL, 'wrong' . $i);
        }
        Session::forget('flash_notice');
        // three failed logins also reach the login captcha threshold: solve it, so the
        // rejection comes from the dead code and not from a missing captcha
        Turnstile::fake();
        $this->postLoginOTP(self::ADMIN_EMAIL, $code, ['cf-turnstile-response' => 'dummy-token-accepted-by-mock']);

        $this->assertFalse(Auth::check(), 'a code guessed at three times must be dead');
        $this->assertStringContainsString('not valid', (string) Session::get('flash_notice'));
    }

    public function testTheRightCodeStillSignsInAfterTwoWrongGuesses(): void
    {
        $this->emitOTP(self::ADMIN_EMAIL);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        $this->postLoginOTP(self::ADMIN_EMAIL, 'wrong0');
        $this->postLoginOTP(self::ADMIN_EMAIL, 'wrong1');
        $this->postLoginOTP(self::ADMIN_EMAIL, $code);

        $this->assertTrue(Auth::check(), 'the third attempt is still within the cap');
    }

    public function testRejectedRedemptionsOfTheRightCodeStillCount(): void
    {
        $this->emitOTP(self::ADMIN_EMAIL);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);
        $redeem = function (?string $scope) use ($code): string {
            try {
                App::make(IAuthService::class)->loginWithOTP(
                    OAuth2OTP::fromParams(self::ADMIN_EMAIL, OAuth2Protocol::OAuth2PasswordlessConnectionEmail, $code, $scope)
                );
                return '';
            } catch (Exception $ex) {
                return $ex->getMessage();
            }
        };

        for ($i = 0; $i < 3; $i++) {
            $this->assertStringContainsString('escalates', $redeem('openid not-granted'));
        }

        $this->assertStringContainsString('not valid', $redeem(null));
        $this->assertFalse(Auth::check());
    }

    public function testAValueThatMatchesASpentCodeStillCountsAgainstTheFreshOne(): void
    {
        $this->emitOTP(self::ADMIN_EMAIL);
        $spent = $this->latestOtpCode(self::ADMIN_EMAIL);
        for ($i = 0; $i < 3; $i++) {
            $this->postLoginOTP(self::ADMIN_EMAIL, 'wrong' . $i);
        }
        $this->emitOTP(self::ADMIN_EMAIL);
        $fresh = $this->newestOtpCode(self::ADMIN_EMAIL);
        $this->assertNotSame($spent, $fresh);

        // three failed logins also reach the login captcha threshold: solve it, so the
        // following posts reach the code check
        Turnstile::fake();
        $captcha = ['cf-turnstile-response' => 'dummy-token-accepted-by-mock'];
        // the spent code still matches by value: those guesses must not be free
        for ($i = 0; $i < 3; $i++) {
            $this->postLoginOTP(self::ADMIN_EMAIL, $spent, $captcha);
        }
        Session::forget('flash_notice');
        $this->postLoginOTP(self::ADMIN_EMAIL, $fresh, $captcha);

        $this->assertFalse(Auth::check(), 'guesses that matched a spent code must count against the fresh one');
        $this->assertStringContainsString('not valid', (string) Session::get('flash_notice'));
    }

    public function testAGuessWithNoClientCannotHitACodeIssuedToAClient(): void
    {
        $client = EntityManager::getRepository(Client::class)->findAll()[0];
        $client_id = $client->getClientId();
        $code = App::make(ITokenService::class)->createOTPFromPayload([
            'connection' => OAuth2Protocol::OAuth2PasswordlessConnectionEmail,
            'send'       => OAuth2Protocol::OAuth2PasswordlessSendCode,
            'email'      => self::ADMIN_EMAIL,
            'scope'      => 'openid',
        ], $client)->getValue();

        Session::forget('flash_notice');
        // the right value, from a login page with no OAuth2 request in the session
        $this->postLoginOTP(self::ADMIN_EMAIL, $code);

        $this->assertStringContainsString('Non existent', (string) Session::get('flash_notice'), 'a hit must be indistinguishable from a miss');
        $this->assertSame(0, (int) DB::table('oauth2_otp')->where('value', $code)->value('redeemed_attempts'));
        $this->assertFalse(Auth::check());
    }

    public function testACodeIssuedToAClientIsStoredWhenItsTransactionIsRetried(): void
    {
        $client = EntityManager::getRepository(Client::class)->findAll()[0];

        $state = $this->deadlockOnceOnTheNextCodeInsert();

        $code = App::make(ITokenService::class)->createOTPFromPayload([
            'connection' => OAuth2Protocol::OAuth2PasswordlessConnectionEmail,
            'send'       => OAuth2Protocol::OAuth2PasswordlessSendCode,
            'email'      => self::ADMIN_EMAIL,
            'scope'      => 'openid',
        ], $client)->getValue();

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, DB::table('oauth2_otp')->where('value', $code)->count(), 'the code was sent but never stored');
    }

    public function testA2FAChallengeIssuedToAClientIsStoredWhenItsTransactionIsRetried(): void
    {
        $client = EntityManager::getRepository(Client::class)->findAll()[0];
        $admin = $this->user(self::ADMIN_EMAIL);
        $before = DB::table('oauth2_otp')->count();
        $state = $this->deadlockOnceOnTheNextCodeInsert();

        // the sign-in path: the code is created in a transaction nested in the one of issueMFAChallenge()
        App::make(IAuthService::class)->issueMFAChallenge(
            $admin,
            MFAChallengeStrategyFactory::create(User::MFAMethod_OTP),
            $client
        );

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame($before + 1, DB::table('oauth2_otp')->count(), 'the challenge was issued but its code was never stored');
    }

    /**
     * A deadlock, once, on the flush that stores the next code: the outermost transaction runs again.
     */
    private function deadlockOnceOnTheNextCodeInsert(): \stdClass
    {
        $state = new \stdClass();
        $state->raised = false;
        \LaravelDoctrine\ORM\Facades\Registry::getManager('model')->getEventManager()->addEventListener(
            \Doctrine\ORM\Events::onFlush,
            new class($state) {
                public function __construct(private object $state)
                {
                }

                public function onFlush(\Doctrine\ORM\Event\OnFlushEventArgs $args): void
                {
                    if ($this->state->raised) return;
                    foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
                        if (!$entity instanceof OAuth2OTP) continue;
                        $this->state->raised = true;
                        throw new \Doctrine\DBAL\Exception\DeadlockException(
                            new class('Deadlock found when trying to get lock; try restarting transaction', 1213) extends \Exception implements \Doctrine\DBAL\Driver\Exception {
                                public function getSQLState(): ?string
                                {
                                    return '40001';
                                }
                            },
                            null
                        );
                    }
                }
            }
        );

        return $state;
    }

    public function testA2FACodeIssuedToAClientIsFoundWithNoClient(): void
    {
        $client = EntityManager::getRepository(Client::class)->findAll()[0];
        $code = App::make(ITokenService::class)->createOTPFromPayload([
            'connection' => OAuth2Protocol::OAuth2PasswordlessConnectionEmail,
            'send'       => OAuth2Protocol::OAuth2PasswordlessSendCode,
            'email'      => self::ADMIN_EMAIL,
        ], $client, null, OAuth2OTP::PurposeMFA)->getValue();

        $found = App::make(IOAuth2OTPRepository::class)->getByValueConnectionAndUserName(
            $code,
            OAuth2Protocol::OAuth2PasswordlessConnectionEmail,
            self::ADMIN_EMAIL,
            null,
            OAuth2OTP::PurposeMFA
        );

        $this->assertNotNull($found, 'the 2FA verification must still find its code when the pending request is gone');
    }

    public function testAMissWithNoClientDoesNotSpendACodeIssuedToAClient(): void
    {
        $client = EntityManager::getRepository(Client::class)->findAll()[0];
        $client_id = $client->getClientId();
        $code = App::make(ITokenService::class)->createOTPFromPayload([
            'connection' => OAuth2Protocol::OAuth2PasswordlessConnectionEmail,
            'send'       => OAuth2Protocol::OAuth2PasswordlessSendCode,
            'email'      => self::ADMIN_EMAIL,
            'scope'      => 'openid',
        ], $client)->getValue();

        // the login page with no OAuth2 request in the session names no client
        for ($i = 0; $i < 3; $i++) {
            $this->postLoginOTP(self::ADMIN_EMAIL, 'wrong' . $i);
        }

        App::make(IAuthService::class)->loginWithOTP(
            OAuth2OTP::fromParams(self::ADMIN_EMAIL, OAuth2Protocol::OAuth2PasswordlessConnectionEmail, $code, 'openid'),
            App::make(IClientRepository::class)->getClientById($client_id)
        );

        $this->assertTrue(Auth::check(), 'misses with no client must not spend a code issued to a client');
    }

    public function testAMissWithAClientDoesNotSpendACodeIssuedToNoClient(): void
    {
        $this->emitOTP(self::ADMIN_EMAIL);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);
        $client = EntityManager::getRepository(Client::class)->findAll()[0];
        $client_id = $client->getClientId();

        for ($i = 0; $i < 3; $i++) {
            $this->redeemPasswordless(
                OAuth2Protocol::OAuth2PasswordlessConnectionEmail,
                'wrong' . $i,
                App::make(IClientRepository::class)->getClientById($client_id)
            );
        }
        $this->postLoginOTP(self::ADMIN_EMAIL, $code);

        $this->assertTrue(Auth::check(), 'misses naming a client must not spend a code issued to no client');
    }

    public function testPasswordlessMissesDoNotSpendAPendingMfaCode(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $mfa_code = $this->latestOtpCode(self::ADMIN_EMAIL);

        // what postLogin(flow=otp) does in another browser with no OAuth2 memento
        for ($i = 0; $i < 3; $i++) {
            $this->redeemPasswordless(OAuth2Protocol::OAuth2PasswordlessConnectionEmail, 'wrong' . $i);
        }
        $this->verify($mfa_code);

        $this->assertTrue(Auth::check(), 'misses on the passwordless path must not spend the MFA code');
    }

    public function testAnMfaCodeCannotSignInAsAPasswordlessCode(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $mfa_code = $this->latestOtpCode(self::ADMIN_EMAIL);

        $this->redeemPasswordless(OAuth2Protocol::OAuth2PasswordlessConnectionEmail, $mfa_code);

        $this->assertFalse(Auth::check(), 'the second factor alone must not sign in');
    }

    public function testWrongGuessesDoNotKillAnInlineCode(): void
    {
        $client = EntityManager::getRepository(Client::class)->findAll()[0];
        $code = App::make(ITokenService::class)->createOTPFromPayload([
            'connection' => OAuth2Protocol::OAuth2PasswordlessConnectionInline,
            'send'       => OAuth2Protocol::OAuth2PasswordlessSendCode,
            'email'      => self::ADMIN_EMAIL,
            'scope'      => 'openid',
        ], $client)->getValue();
        $redeem = fn (string $value) => $this->redeemPasswordless(
            OAuth2Protocol::OAuth2PasswordlessConnectionInline,
            $value,
            App::make(IClientRepository::class)->getClientById($client->getClientId())
        );

        for ($i = 0; $i < 3; $i++) {
            $redeem('wrong' . $i);
        }
        $redeem($code);

        $this->assertTrue(Auth::check(), 'an inline code is a reusable credential, outside the attempt cap');
    }

    private function redeemPasswordless(string $connection, string $value, ?Client $client = null): void
    {
        try {
            App::make(IAuthService::class)->loginWithOTP(
                OAuth2OTP::fromParams(self::ADMIN_EMAIL, $connection, $value),
                $client
            );
        } catch (AuthenticationException $ex) {
            // a rejected code is the expected outcome of the wrong ones
        }
    }

    public function testNonEnforcedUserStillLogsInViaPasswordlessLogin(): void
    {
        $email = $this->createPlainUser();
        $this->emitOTP($email);
        $code = $this->latestOtpCode($email);

        $this->postLoginOTP($email, $code);

        $this->assertTrue(Auth::check(), 'passwordless login must keep working unchanged for non-enforced users');
    }

    // -------------------------------------------------------------------------
    // social login must apply the local MFA policy on return from the
    // provider, same as the password flow (as of 2026-09-23) - social login
    // stays primary authentication (never rejected outright), but an
    // enforced user must be challenged, not silently logged in.
    // -------------------------------------------------------------------------

    public function testEnforcedUserSocialLoginTriggersMFAChallenge(): void
    {
        $this->socialLoginAs(self::ADMIN_EMAIL);

        $this->assertFalse(Auth::check(), 'social login must not authenticate an enforced-2FA user without a challenge');
        $this->assertResponseStatus(302, 'must reuse challengeRequired(), the same as the password flow');
        $this->assertSame(
            IAuthService::AuthenticationFlowMFA,
            Session::get('flow'),
            'the login page must be told to render the 2FA screen, not silently drop the user back to the social buttons'
        );

        $admin = $this->user(self::ADMIN_EMAIL);
        $this->assertGreaterThan(0, $this->countAudit($admin->getId(), TwoFactorAuditLog::EventChallengeIssued));
    }

    public function testEnforcedUserCanCompleteSocialLoginViaMFAChallenge(): void
    {
        $this->socialLoginAs(self::ADMIN_EMAIL);
        $this->assertFalse(Auth::check(), 'precondition: the challenge must still be pending before verification');
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        $this->verify($code);

        $this->assertTrue(Auth::check(), 'the social-triggered challenge must be completable through the unchanged verify2FA() endpoint');
    }

    public function testNonEnforcedUserStillLogsInViaSocialLogin(): void
    {
        $email = $this->createPlainUser();

        $this->socialLoginAs($email);

        $this->assertTrue(Auth::check(), 'social login must keep working immediately for non-enforced users');
    }

    // -------------------------------------------------------------------------
    // Remembered accounts (idp_acc): only deliberate, completed sign-ins record
    // -------------------------------------------------------------------------

    public function testSocialLoginRecordsAccountInRememberedAccountsCookie(): void
    {
        $email = $this->createPlainUser();

        $this->socialLoginAs($email);

        $this->assertSame([$this->user($email)->getId()], $this->responseAccountIds());
    }

    public function testSocialLoginOfANewUserRecordsTheCreatedAccount(): void
    {
        $email = 'social.new.' . uniqid() . '@test.invalid';

        $this->socialLoginAs($email);

        $this->assertTrue(Auth::check(), 'the callback must create and sign in the new user');
        $this->assertSame([$this->user($email)->getId()], $this->responseAccountIds());
    }

    public function testPendingChallengeDoesNotRecordAccountUntilTheSecondFactorPasses(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $this->assertNull($this->responseAccountIds(), 'a pending 2FA challenge is not a sign-in yet');
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        $this->verify($code);

        $this->assertTrue(Auth::check());
        $this->assertSame([$this->user(self::ADMIN_EMAIL)->getId()], $this->responseAccountIds());
    }

    public function testPasswordlessOtpLoginRecordsAccountInRememberedAccountsCookie(): void
    {
        $email = $this->createPlainUser();
        $this->emitOTP($email);
        $code = $this->latestOtpCode($email);

        $this->postLoginOTP($email, $code);

        $this->assertTrue(Auth::check());
        $this->assertSame([$this->user($email)->getId()], $this->responseAccountIds());
    }

    public function testEnforcedUserCanUseSocialLoginWhenTwoFactorGloballyDisabled(): void
    {
        // Kill-switch (SDS idp-mfa.md §10.1): with 2FA globally disabled, the
        // social-login challenge must NOT fire, matching the passwordless
        // kill-switch behaviour above.
        Config::set('two_factor.enabled', false);

        $this->socialLoginAs(self::ADMIN_EMAIL);

        $this->assertTrue(
            Auth::check(),
            'with the kill-switch off, social login must not be blocked for an enforced admin'
        );
    }

    public function testEnforcedUserSocialLoginFromOIDCRequestWithProviderReachesMFAScreen(): void
    {
        // Regression: relying parties (event-site) send the OIDC request with
        // provider=facebook so the IDP skips its own login screen and dispatches
        // straight to the provider. After the social callback issued the
        // challenge and bounced back to /login, OAuth2LoginStrategy::getLogin()
        // dispatched to the provider AGAIN (the memento still carries the
        // provider), so the 2FA screen was never rendered: provider -> callback
        // -> new OTP -> provider ... until the resend rate-limit turned the
        // whole login into social_login_error.
        $this->startOIDCAuthorizationRequest(['provider' => 'facebook']);

        $response = $this->action('GET', 'UserController@getLogin');
        $this->assertResponseStatus(302);
        $this->assertSame(
            route('social_login', ['provider' => 'facebook']),
            $response->getTargetUrl(),
            'with no challenge pending, the provider named in the request must still be dispatched directly'
        );

        $response = $this->socialLoginAs(self::ADMIN_EMAIL);
        $this->assertResponseStatus(302);
        $this->assertFalse(Auth::check(), 'social login must not authenticate an enforced-2FA user without a challenge');
        $this->assertSame(URL::action('UserController@getLogin'), $response->getTargetUrl());

        $response = $this->action('GET', 'UserController@getLogin');
        $this->assertResponseStatus(
            200,
            'with a challenge pending, the login page must render so login.js can show the 2FA screen, not bounce back to the provider'
        );
        $this->assertStringContainsString(
            sprintf("config.flow = '%s'", IAuthService::AuthenticationFlowMFA),
            $response->getContent(),
            'the rendered login page must tell login.js to open the 2FA screen'
        );

        $response = $this->verify($this->latestOtpCode(self::ADMIN_EMAIL));
        $this->assertResponseStatus(200);
        $this->assertTrue(Auth::check(), 'the social-triggered challenge must be completable through verify2FA()');
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(
            URL::action('OAuth2\OAuth2ProviderController@auth'),
            $payload['redirect_url'] ?? null,
            'after verification the user must resume the relying party request'
        );
    }

    // -------------------------------------------------------------------------
    // passwordless (flow=otp) refresh-resilience
    // -------------------------------------------------------------------------

    public function testEmitOtpPersistsSessionStateForRefreshResilience(): void
    {
        $this->emitOTP(self::ADMIN_EMAIL);

        $this->assertSame('otp', Session::get('flow'), 'a refresh mid-code-entry must restore the OTP screen, not the email form');
        $this->assertTrue(Session::get('user_verified'));
        $this->assertNotNull(Session::get('otp_length'));
        $this->assertNotNull(Session::get('otp_lifetime'));
        $this->assertNotNull(Session::get('otp_issued_at'), 'the issuance timestamp must be restorable so a refresh can seed the countdown with the REMAINING lifetime');
        $this->assertSame(self::ADMIN_EMAIL, Session::get('username'));

        $admin = $this->user(self::ADMIN_EMAIL);
        $this->assertSame($admin->getFullName(), Session::get('user_fullname'));
        $this->assertSame($admin->getPic(), Session::get('user_pic'));
        $this->assertSame(1, Session::get('user_is_active'));
    }

    public function testEmitOtpForNewUserStillPersistsRefreshState(): void
    {
        // No createPlainUser() call - this email has no existing User row.
        // AuthService::loginWithOTP() auto-registers new users at redemption
        // time, so emitOTP() must not silently skip the refresh-restoration
        // state just because the identity lookup comes up empty.
        $email = 'never.seen.' . uniqid() . '@test.invalid';

        $this->emitOTP($email);

        $this->assertSame('otp', Session::get('flow'));
        $this->assertTrue(Session::get('user_verified'), 'user_verified must persist even when no User row exists yet');
        $this->assertNotNull(Session::get('otp_length'));
        $this->assertNotNull(Session::get('otp_lifetime'));
        $this->assertNotNull(Session::get('otp_issued_at'));
        $this->assertSame($email, Session::get('username'));

        // login.js's emitOtpAction() falls back to the submitted email as the
        // chip's display name when there's no real full name yet (login.js:165-167) -
        // the persisted session state must match that same fallback, or the
        // identity chip (visible right after opting into OTP) vanishes on refresh
        // instead of being restored identically.
        $this->assertSame($email, Session::get('user_fullname'), 'must fall back to the submitted email, matching emitOtpAction()\'s client-side fallback');
        $this->assertNull(Session::get('user_pic'), 'no picture to persist for a not-yet-registered user');
        $this->assertNull(Session::get('user_is_active'), 'no active-status to persist for a not-yet-registered user');
    }

    public function testSuccessfulPasswordlessLoginClearsOtpSessionState(): void
    {
        $email = $this->createPlainUser();
        $this->emitOTP($email);
        $code = $this->latestOtpCode($email);

        $this->postLoginOTP($email, $code);

        $this->assertTrue(Auth::check(), 'sanity check: the login itself must have succeeded');

        // A completed passwordless login must not leave the OTP screen
        // restorable on a later refresh - otherwise a subsequent unrelated
        // visitor on the same browser session inherits this identity.
        $this->assertNull(Session::get('flow'));
        $this->assertNull(Session::get('user_verified'));
        $this->assertNull(Session::get('otp_length'));
        $this->assertNull(Session::get('otp_lifetime'));
        $this->assertNull(Session::get('otp_issued_at'));
        $this->assertNull(Session::get('username'));
        $this->assertNull(Session::get('user_fullname'));
        $this->assertNull(Session::get('user_pic'));
        $this->assertNull(Session::get('user_is_active'));
    }

    // -------------------------------------------------------------------------
    // resetLogin (login SPA "Cancel") / cancelLogin (abort sign-in)
    // -------------------------------------------------------------------------

    public function testCancelClearsUIStateAndPendingChallenge(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        $this->resetLogin();

        $this->assertNull(Session::get('flow'), 'cancel must not leave a stale 2FA screen restorable on refresh');
        $this->assertNull(Session::get('mfa_method'));
        $this->assertNull(Session::get('otp_length'));
        $this->assertNull(Session::get('otp_lifetime'));
        $this->assertNull(Session::get('otp_issued_at'));
        // Identity/display fields written by postLogin()'s challengeRequired()
        // payload must not survive cancel either - otherwise a later visitor
        // on the same browser session inherits the cancelled attempt's identity.
        $this->assertNull(Session::get('username'));
        $this->assertNull(Session::get('user_fullname'));
        $this->assertNull(Session::get('user_pic'));
        $this->assertNull(Session::get('user_verified'));
        $this->assertNull(Session::get('user_is_active'));

        // The strongest proof: the OTP issued before cancel must no longer
        // complete a login. If pending state survived cancel, this would
        // succeed with a 302 despite the user having explicitly cancelled.
        $response = $this->verify($code);
        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_SESSION_EXPIRED, $payload['error_code']);
        $this->assertFalse(Auth::check(), 'a cancelled challenge must never establish a session');
    }

    public function testCancelClearsPasswordlessOtpSessionState(): void
    {
        // Server-side proof for the client fix in login.js's handleDelete()
        // (widened to call the reset endpoint for the OTP flow, not just MFA):
        // resetLogin() unconditionally clears the same key set emitOTP()
        // writes, so a refresh after "sign in using a different e-mail" must
        // not resurrect the abandoned OTP screen.
        $email = $this->createPlainUser();
        $this->emitOTP($email);

        $this->resetLogin();

        $this->assertNull(Session::get('flow'), 'cancel must not leave a stale OTP screen restorable on refresh');
        $this->assertNull(Session::get('user_verified'));
        $this->assertNull(Session::get('otp_length'));
        $this->assertNull(Session::get('otp_lifetime'));
        $this->assertNull(Session::get('otp_issued_at'));
        $this->assertNull(Session::get('username'));
        $this->assertNull(Session::get('user_fullname'));
        $this->assertNull(Session::get('user_pic'));
        $this->assertNull(Session::get('user_is_active'));
    }

    public function testResetDuringOIDCChallengePreservesOAuth2Request(): void
    {
        // Regression: the login SPA's "Cancel" used to hit cancelLogin(), which
        // delegates to OAuth2LoginStrategy::cancelLogin() - the grant then forgets
        // the memento, so re-logging in landed on the profile instead of
        // resuming the relying party's request.
        $this->startOIDCFlowUpToChallenge();

        $this->resetLogin();

        $this->assertResponseStatus(200);
        $this->assertTrue(
            App::make(IMementoOAuth2SerializerService::class)->exists(),
            'cancel must only reset the login screen, not abort the pending OIDC request'
        );

        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $response = $this->verify($this->latestOtpCode(self::ADMIN_EMAIL));

        $this->assertResponseStatus(200);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(URL::action('OAuth2\OAuth2ProviderController@auth'), $payload['redirect_url'] ?? null);

        $this->completeConsentAndGetAuthCode();
    }

    public function testResetDuringPasswordlessOTPPreservesOAuth2Request(): void
    {
        // Same regression through login.js's handleDelete(), which calls the
        // reset endpoint for the passwordless OTP screen ("sign in using a
        // different e-mail").
        $this->startOIDCAuthorizationRequest();
        $email = $this->createPlainUser();
        $this->emitOTP($email);

        $this->resetLogin();

        $this->assertResponseStatus(200);
        $this->assertTrue(
            App::make(IMementoOAuth2SerializerService::class)->exists(),
            'cancel must only reset the login screen, not abort the pending OIDC request'
        );

        $this->emitOTP($email);
        $response = $this->postLoginOTP($email, $this->latestOtpCode($email));

        $this->assertResponseStatus(302);
        $this->assertSame(URL::action('OAuth2\OAuth2ProviderController@auth'), $response->getTargetUrl());
    }

    public function testCancelLoginStillAbortsOIDCRequest(): void
    {
        // cancelLogin() keeps main's contract: it aborts the sign-in through the
        // login strategy, so the relying party gets access_denied and the memento
        // is gone. It must also invalidate the pending MFA challenge.
        $this->startOIDCFlowUpToChallenge();
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        $response = $this->action('GET', 'UserController@cancelLogin');
        $this->assertResponseStatus(302);
        $this->assertSame(URL::action('OAuth2\OAuth2ProviderController@auth'), $response->getTargetUrl());

        $response = $this->action('GET', 'OAuth2\OAuth2ProviderController@auth');
        $this->assertResponseStatus(302);
        $url = $response->getTargetUrl();
        $this->assertTrue(
            str_starts_with($url, self::OIDC_REDIRECT_URI),
            "an aborted sign-in must be answered on the client redirect_uri, got: {$url}"
        );
        parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
        $this->assertSame('access_denied', $query['error'] ?? null);
        $this->assertFalse(App::make(IMementoOAuth2SerializerService::class)->exists());

        $response = $this->verify($code);
        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_SESSION_EXPIRED, $payload['error_code']);
        $this->assertFalse(Auth::check());
    }

    // -------------------------------------------------------------------------
    // email delivery
    // -------------------------------------------------------------------------

    public function testMFAChallengeQueuesEmailWithCorrectOTPCode(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        $dbCode = $this->latestOtpCode(self::ADMIN_EMAIL);

        Mail::assertQueued(
            OAuth2PasswordlessOTPMail::class,
            function (OAuth2PasswordlessOTPMail $mail) use ($dbCode): bool {
                return $mail->email === self::ADMIN_EMAIL
                    && $mail->otp === $dbCode;
            }
        );
    }

    public function testResendMFAChallengeQueuesAdditionalEmail(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $this->resend();

        Mail::assertQueued(OAuth2PasswordlessOTPMail::class, 2);
    }

    // -------------------------------------------------------------------------
    // verify2FA
    // -------------------------------------------------------------------------

    public function testSuccessfulOTPVerificationCompletesLogin(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        $response = $this->verify($code);

        // verify2FA returns the post-login destination as JSON data (not a raw redirect)
        // so the caller's XHR never has to follow it itself - a real top-level navigation
        // to redirect_url is what actually completes any further hop, cross-origin included.
        $this->assertResponseStatus(200);
        $payload = json_decode($response->getContent(), true);
        $this->assertIsString($payload['redirect_url'] ?? null);
        $this->assertStringStartsWith('http', $payload['redirect_url']);
        $this->assertTrue(Auth::check());

        // Same recovery-codes standing as verify2FARecovery() so the login page can warn
        // about low codes after an email OTP sign-in (RecoveryCodesStatus::toArray()).
        $this->assertSame(0, $payload['recovery_codes_remaining'] ?? null);
        $this->assertSame((int) Config::get('auth.recovery_codes.count'), $payload['recovery_codes_total'] ?? null);
        $this->assertSame((int) Config::get('auth.recovery_codes.low_threshold'), $payload['recovery_codes_low_threshold'] ?? null);

        $admin = $this->user(self::ADMIN_EMAIL);
        $this->assertGreaterThan(0, $this->countAudit($admin->getId(), TwoFactorAuditLog::EventChallengeSucceeded));
    }

    public function testOTPVerificationReportsUnusedRecoveryCodesRemaining(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $this->createRecoveryCode($admin, 'UNUSEDCODEONE', false);
        $this->createRecoveryCode($admin, 'UNUSEDCODETWO', false);
        $this->createRecoveryCode($admin, 'BURNEDCODE', true);

        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $response = $this->verify($this->latestOtpCode(self::ADMIN_EMAIL));

        $this->assertResponseStatus(200);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(2, $payload['recovery_codes_remaining'] ?? null, 'used codes must not be counted');
    }

    public function testFailedOTPVerificationReturnsErrorAndIncrementsCounter(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $admin  = $this->user(self::ADMIN_EMAIL);
        $userId = $admin->getId();

        $response = $this->verify('000000-wrong');

        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_VERIFICATION_FAILED, $payload['error_code']);
        $this->assertFalse(Auth::check());

        $this->assertSame(1, (int) Cache::get('2fa_rate:verify:' . $userId, 0), 'verify counter must increment on failure');
        $this->assertGreaterThan(0, $this->countAudit($userId, TwoFactorAuditLog::EventChallengeFailed));
    }

    public function testSuccessfulVerificationDoesNotIncrementCounter(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $userId = $this->user(self::ADMIN_EMAIL)->getId();
        $code   = $this->latestOtpCode(self::ADMIN_EMAIL);

        $this->verify($code);

        $this->assertSame(0, (int) Cache::get('2fa_rate:verify:' . $userId, 0), 'success must NOT increment the verify counter');
    }

    public function testOTPVerificationRejectsWrongCode(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        // Confirm there is a real OTP issued, then send a wrong value.
        $this->latestOtpCode(self::ADMIN_EMAIL); // asserts an OTP exists
        $wrongCode = 'WRONG-CODE-THAT-DOES-NOT-EXIST';

        $response = $this->verify($wrongCode);

        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_VERIFICATION_FAILED, $payload['error_code'],
            'verifyChallenge must load the stored OTP and reject a non-matching value');
        $this->assertFalse(Auth::check());
    }

    public function testOTPCodeRejectsReuseAfterSuccessfulVerification(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        // First use — must succeed.
        $this->verify($code);
        $this->assertTrue(Auth::check(), 'first OTP use must establish a session');

        // Second use — OTP must be redeemed (committed by the AuthService tx).
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $response = $this->verify($code);

        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_VERIFICATION_FAILED, $payload['error_code'],
            'a reused OTP must be rejected because the redemption was committed by the AuthService transaction');
    }

    public function testRecoveryCodeRejectsReuseAfterTransactionCommit(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        // No "-" and all-uppercase: verifyRecoveryCode() now strips separators
        // and uppercases the submitted code before Hash::check() (real codes are
        // hashed dash-less and all-uppercase; the dash/case are display-only),
        // so a fixture hashed with lowercase uniqid() hex would never match its
        // own (normalized) submission.
        $plain = 'RECOVERYREUSETX' . strtoupper(uniqid());
        $this->createRecoveryCode($admin, $plain, false);

        // First use — must succeed.
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $this->recovery($plain);
        $this->assertTrue(Auth::check(), 'first recovery-code use must establish a session');

        // Second use — used_at marking must have been committed by the AuthService tx.
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $response = $this->recovery($plain);

        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_INVALID_RECOVERY, $payload['error_code'],
            'recovery code reuse must be rejected because used_at was committed via the AuthService transaction');
    }

    public function testOTPRedeemRollsBackOnMidTransactionFailure(): void
    {
        // Ticket CU-86ba2zc6p TESTS list: "OTP redeem is persisted only on
        // commit; a failure inside the verify transaction rolls back the
        // redeem." Wraps the REAL strategy so the OTP genuinely gets redeemed
        // mid-transaction, then injects a failure before the transaction
        // (AuthService::verifyMFAChallenge) can commit.
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);
        $admin = $this->user(self::ADMIN_EMAIL);

        $realStrategy = MFAChallengeStrategyFactory::create(User::MFAMethod_OTP);
        $faultyStrategy = new class($realStrategy) implements IMFAChallengeStrategy {
            public function __construct(private IMFAChallengeStrategy $inner)
            {
            }

            public function issueChallenge(User $user, ?Client $client, bool $remember): array
            {
                return $this->inner->issueChallenge($user, $client, $remember);
            }

            public function verifyChallenge(User $user, string $code, ?Client $client = null): void
            {
                $this->inner->verifyChallenge($user, $code, $client);
                throw new \RuntimeException('Simulated mid-transaction failure after redeem');
            }

            public function resendChallenge(User $user, ?Client $client, bool $remember): array
            {
                return $this->inner->resendChallenge($user, $client, $remember);
            }

            public function getPendingState(): ?MFAPendingState
            {
                return $this->inner->getPendingState();
            }

            public function clearPendingState(): void
            {
                $this->inner->clearPendingState();
            }

            public function verifyRecoveryCode(User $user, string $code): void
            {
                $this->inner->verifyRecoveryCode($user, $code);
            }
        };

        /** @var IAuthService $authService */
        $authService = App::make(IAuthService::class);

        try {
            $authService->verifyMFAChallenge($admin, $faultyStrategy, $code);
            $this->fail('Expected the simulated mid-transaction failure to propagate');
        } catch (\RuntimeException $ex) {
            $this->assertSame('Simulated mid-transaction failure after redeem', $ex->getMessage());
        }

        EntityManager::clear();
        /** @var IOAuth2OTPRepository $otpRepo */
        $otpRepo = App::make(IOAuth2OTPRepository::class);
        $otp = $otpRepo->getByValue($code);

        $this->assertNotNull($otp, 'the OTP row itself must still exist - only the redeem must roll back');
        $this->assertFalse(
            $otp->isRedeemed(),
            'a failure inside the verify transaction must roll back the OTP redeem, not persist it'
        );
    }

    // -------------------------------------------------------------------------
    // concurrency: pessimistic-lock proof for OTP / recovery-code redemption
    //
    // refreshExclusiveLock() (EmailOTPMFAChallengeStrategy::verifyChallenge,
    // AbstractMFAChallengeStrategy::verifyRecoveryCode) exists specifically to
    // close a check-then-redeem TOCTOU race between two concurrent requests.
    // testOTPCodeRejectsReuseAfterSuccessfulVerification / testRecoveryCodeRejects
    // ReuseAfterTransactionCommit above only prove SEQUENTIAL reuse is rejected.
    // These tests prove the row lock the production code acquires actually
    // blocks a second, independent physical DB connection while held.
    // -------------------------------------------------------------------------

    public function testOTPRedeemRowLockBlocksConcurrentConnection(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        /** @var IOAuth2OTPRepository $otpRepo */
        $otpRepo = App::make(IOAuth2OTPRepository::class);
        $otp = $otpRepo->getByValue($code);
        $this->assertNotNull($otp);

        $this->assertLockBlocksSecondConnection(
            'oauth2_otp',
            $otp->getId(),
            fn() => $otpRepo->refreshExclusiveLock($otp)
        );
    }

    public function testRecoveryCodeRowLockBlocksConcurrentConnection(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $plain = 'RECOVERYLOCK' . strtoupper(uniqid());
        $codeId = $this->createRecoveryCode($admin, $plain, false);

        /** @var IUserRecoveryCodeRepository $recoveryRepo */
        $recoveryRepo = App::make(IUserRecoveryCodeRepository::class);
        $recoveryCode = EntityManager::find(UserRecoveryCode::class, $codeId);
        $this->assertNotNull($recoveryCode);

        $this->assertLockBlocksSecondConnection(
            'user_recovery_codes',
            $codeId,
            fn() => $recoveryRepo->refreshExclusiveLock($recoveryCode)
        );
    }

    /**
     * Proves that a PESSIMISTIC_WRITE lock acquired via $acquireLock (the same
     * production method the MFA strategies call before redeeming) blocks a
     * genuinely separate, concurrent physical DB connection from also locking
     * that row - i.e. the fix actually closes the TOCTOU redemption race, not
     * just rejects a sequential re-submission.
     *
     * $table is always an internal literal supplied by this test file, never
     * external input, so interpolating it into the probe SQL below is safe.
     */
    private function assertLockBlocksSecondConnection(string $table, int $id, \Closure $acquireLock): void
    {
        $primary = EntityManager::getConnection();
        $primary->beginTransaction();

        try {
            $acquireLock();

            // Register a second connection under a distinct name so Laravel's
            // DatabaseManager opens an independent physical connection instead
            // of returning the already-cached primary one.
            Config::set('database.connections.mfa_lock_test_secondary', Config::get('database.connections.openstackid'));
            $secondary = DB::connection('mfa_lock_test_secondary');

            $primaryConnId   = (int) $primary->executeQuery('SELECT CONNECTION_ID()')->fetchOne();
            $secondaryConnId = (int) $secondary->selectOne('SELECT CONNECTION_ID() AS id')->id;
            $this->assertNotSame(
                $primaryConnId,
                $secondaryConnId,
                'test requires two independent physical DB connections to prove real lock contention'
            );

            $secondary->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $secondary->beginTransaction();

            try {
                $secondary->selectOne("SELECT id FROM {$table} WHERE id = ? FOR UPDATE", [$id]);
                $this->fail('a second connection must not be able to lock a row already held by refreshExclusiveLock()');
            } catch (\Illuminate\Database\QueryException $ex) {
                $this->assertStringContainsStringIgnoringCase(
                    'lock wait timeout',
                    $ex->getMessage(),
                    'the second connection must be blocked by the row lock, not fail for an unrelated reason'
                );
            } finally {
                $secondary->rollBack();
                DB::purge('mfa_lock_test_secondary');
            }
        } finally {
            $primary->rollBack();
        }
    }

    public function testExpiredMFASessionFails(): void
    {
        // No prior postLogin -> no pending state.
        $response = $this->verify('whatever');

        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_SESSION_EXPIRED, $payload['error_code']);
    }

    // -------------------------------------------------------------------------
    // session security (SDS idp-mfa.md §9.3: session fixation)
    //
    // Session-fixation protection itself is already provided by Laravel's
    // SessionGuard::login() (session->migrate(true), called via Auth::login()
    // inside loginUser()) - not something this branch needs to add. What
    // AuthServiceLoginUserTest and the test below actually cover is the
    // ordering bug this investigation found: PrincipalService::register()
    // must run AFTER Auth::login(), not before, or its op_browser_state hash
    // is computed from a session ID Auth::login() is about to invalidate.
    // -------------------------------------------------------------------------

    public function testCompletedMFALoginKeepsOPBrowserStateConsistentWithSessionId(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);
        $this->verify($code);

        // PrincipalService::register() hashes the session ID into
        // op_browser_state (OIDC Session Management). If it ran BEFORE
        // Auth::login()'s internal session->migrate(true), this would be a
        // hash of the id Auth::login() was about to invalidate instead.
        $this->assertSame(
            hash('sha256', Session::getId()),
            Session::get(PrincipalService::OPBrowserState),
            'op_browser_state must be derived from the post-regeneration session ID'
        );
    }

    // -------------------------------------------------------------------------
    // trusted device
    // -------------------------------------------------------------------------

    public function testTrustDeviceEnrollmentPersistsRecord(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $admin = $this->user(self::ADMIN_EMAIL);
        $code  = $this->latestOtpCode(self::ADMIN_EMAIL);

        $response = $this->verify($code, true);
        $this->assertResponseStatus(200);
        $payload = json_decode($response->getContent(), true);
        $this->assertIsString($payload['redirect_url'] ?? null);

        EntityManager::clear();
        $devices = EntityManager::getRepository(UserTrustedDevice::class)->findBy(['user' => $admin->getId()]);
        $this->assertNotEmpty($devices, 'a trusted-device record must be persisted');
        $this->assertGreaterThan(0, $this->countAudit($admin->getId(), TwoFactorAuditLog::EventDeviceTrusted));
    }

    public function testTrustedDeviceCookieBypassesMFA(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        // A trusted device skips the challenge only for a user who already holds an
        // acknowledged batch of recovery codes (SDS idp-mfa.md §4.2 step 4).
        $this->giveUserAcknowledgedBatch($admin);

        /** @var IDeviceTrustService $deviceTrust */
        $deviceTrust = App::make(IDeviceTrustService::class);
        $rawToken = $deviceTrust->trustDevice($admin, 'Mozilla/5.0 (test)', '127.0.0.1');

        // The device-trust cookie is excluded from encryption, so it is sent verbatim.
        $response = $this->postLogin(
            self::ADMIN_EMAIL,
            self::SEED_PASSWORD,
            [Config::get('two_factor.cookie_name') => $rawToken]
        );

        $this->assertResponseStatus(302);
        $this->assertTrue(Auth::check(), 'a valid trusted-device cookie must bypass MFA');
    }

    public function testTrustedDeviceCookieDoesNotBypassMFAWhenUserHasNoRecoveryCodes(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $this->assertSame(0, App::make(IRecoveryCodeService::class)->countUnusedRecoveryCodes($admin));

        $rawToken = App::make(IDeviceTrustService::class)->trustDevice($admin, 'Mozilla/5.0 (test)', '127.0.0.1');

        $this->postLogin(
            self::ADMIN_EMAIL,
            self::SEED_PASSWORD,
            [Config::get('two_factor.cookie_name') => $rawToken]
        );

        $this->assertFalse(Auth::check(), 'enrollment is required: the trusted device must not skip the challenge');
        $this->assertSame('2fa', Session::get('flow'), 'the 2FA screen must be shown');
    }

    public function testTrustedDeviceCookieDoesNotBypassMFAWhenBatchIsUnacknowledged(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        // Generated but never confirmed with "I've Saved These Codes".
        App::make(IRecoveryCodeService::class)->generateRecoveryCodes($admin);

        $rawToken = App::make(IDeviceTrustService::class)->trustDevice($admin, 'Mozilla/5.0 (test)', '127.0.0.1');

        $this->postLogin(
            self::ADMIN_EMAIL,
            self::SEED_PASSWORD,
            [Config::get('two_factor.cookie_name') => $rawToken]
        );

        $this->assertFalse(Auth::check(), 'an unacknowledged batch is not usable: the challenge must still be required');
        $this->assertSame('2fa', Session::get('flow'));
    }

    // -------------------------------------------------------------------------
    // Recovery-code enrollment right after a 2FA challenge (SDS idp-mfa.md §4.10.3)
    // -------------------------------------------------------------------------

    public function testVerify2FAWritesTheCompletionMarkerAndReportsEnrollmentRequired(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $this->assertNull(Session::get(MFAConstants::SESSION_KEY_COMPLETED_AT), 'no marker before the challenge is completed');
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        $response = $this->verify($code);

        $this->assertEquals(200, $response->getStatusCode());
        $payload = json_decode($response->getContent(), true);
        $this->assertTrue($payload['recovery_codes_enrollment_required']);
        $this->assertFalse($payload['recovery_codes_acknowledged']);
        $this->assertSame(0, $payload['recovery_codes_remaining']);
        $this->assertArrayHasKey('redirect_url', $payload);

        $marker = Session::get(MFAConstants::SESSION_KEY_COMPLETED_AT);
        $this->assertSame($admin->getId(), $marker['user_id']);
        $this->assertEqualsWithDelta(time(), $marker['at'], 5);
    }

    public function testFailedVerify2FADoesNotWriteTheCompletionMarker(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        $this->verify('000000');

        $this->assertNull(Session::get(MFAConstants::SESSION_KEY_COMPLETED_AT));
    }

    public function testVerify2FARotatesTheSessionCsrfTokenAndReturnsTheNewOne(): void
    {
        // Auth::login() regenerates the session id AND its CSRF token. The login page
        // was rendered with the old one, so verify2FA must hand over the current token
        // for the enroll / acknowledge calls that follow (VerifyCsrfToken is skipped in
        // unit tests, so what can be proven here is the token the response carries).
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $before = Session::token();
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        $response = $this->verify($code);

        $payload = json_decode($response->getContent(), true);
        $this->assertNotSame($before, Session::token(), 'sign-in rotates the token: the page-rendered one is stale');
        $this->assertSame(Session::token(), $payload['csrf_token']);
    }

    public function testVerify2FARecoveryReturnsTheCurrentCsrfToken(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $this->createRecoveryCode($admin, 'ONLYCODE', false);
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        $response = $this->recovery('ONLYCODE');

        $payload = json_decode($response->getContent(), true);
        $this->assertSame(Session::token(), $payload['csrf_token']);
    }

    public function testEnrollRightAfterVerify2FAReturnsABatchThenAcknowledgeCompletesIt(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $this->verify($this->latestOtpCode(self::ADMIN_EMAIL));

        $response = $this->enroll();

        $this->assertEquals(200, $response->getStatusCode());
        $batch = json_decode($response->getContent(), true);
        $this->assertCount((int)config('auth.recovery_codes.count', 10), $batch['recovery_codes']);
        $this->assertIsInt($batch['batch_id']);
        $this->assertFalse($batch['recovery_codes_acknowledged']);
        $this->assertTrue($batch['recovery_codes_enrollment_required']);

        $response = $this->acknowledge($batch['batch_id']);

        $this->assertEquals(200, $response->getStatusCode());
        $status = json_decode($response->getContent(), true);
        $this->assertTrue($status['recovery_codes_acknowledged']);
        $this->assertFalse($status['recovery_codes_enrollment_required']);
        $this->assertSame((int)config('auth.recovery_codes.count', 10), $status['recovery_codes_remaining']);

        EntityManager::clear();
        $this->assertNotNull(EntityManager::getRepository(User::class)->find($admin->getId())->getRecoveryCodesAcknowledgedAt());
        $this->assertSame(1, $this->countAudit($admin->getId(), TwoFactorAuditLog::EventRecoveryCodesAcknowledged));

        // Once acknowledged the batch is usable: enrollment is no longer required.
        $this->assertEquals(412, $this->enroll()->getStatusCode());
    }

    public function testEnrollAfterRecoveryCodeSignInThatExhaustedTheCodes(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $plain = 'LASTCODE';
        $this->createRecoveryCode($admin, $plain, false);
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        $response = $this->recovery($plain);

        $this->assertEquals(200, $response->getStatusCode());
        $payload = json_decode($response->getContent(), true);
        $this->assertTrue($payload['recovery_codes_enrollment_required']);
        $this->assertSame(0, $payload['recovery_codes_remaining']);

        $response = $this->enroll();

        $this->assertEquals(200, $response->getStatusCode());
        $batch = json_decode($response->getContent(), true);
        // The old (used) batch is replaced by the new one.
        $this->assertCount((int)config('auth.recovery_codes.count', 10), $batch['recovery_codes']);
    }

    public function testEnrollIsRejectedForASessionThatNeverPassedVerify(): void
    {
        $this->be($this->user(self::ADMIN_EMAIL));

        $response = $this->enroll();

        $this->assertEquals(412, $response->getStatusCode());
        $this->assertSame(0, App::make(IRecoveryCodeService::class)->countUnusedRecoveryCodes($this->user(self::ADMIN_EMAIL)));
    }

    public function testEnrollIsRejectedOutsideTheWindow(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $this->be($admin);
        $window = (int)config('two_factor.recovery_enrollment_window', 600);
        Session::put(MFAConstants::SESSION_KEY_COMPLETED_AT, ['user_id' => $admin->getId(), 'at' => time() - $window - 5]);

        $this->assertEquals(412, $this->enroll()->getStatusCode());
    }

    public function testEnrollIsRejectedWithAnotherUsersMarker(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $this->be($admin);
        Session::put(MFAConstants::SESSION_KEY_COMPLETED_AT, ['user_id' => $admin->getId() + 1000, 'at' => time()]);

        $this->assertEquals(412, $this->enroll()->getStatusCode());
    }

    public function testEnrollIsRejectedForAUserWhoDoesNotRequireEnrollment(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $this->giveUserAcknowledgedBatch($admin);
        $this->be($admin);
        Session::put(MFAConstants::SESSION_KEY_COMPLETED_AT, ['user_id' => $admin->getId(), 'at' => time()]);

        $this->assertEquals(412, $this->enroll()->getStatusCode());
    }

    public function testEnrollRateLimitIsKeyedByTheAuthenticatedUserAndAppliesRightAfterVerify2FA(): void
    {
        // verify2FA has already cleared the pending-user state: a limiter keyed by it
        // would resolve no subject and let every request through.
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $this->verify($this->latestOtpCode(self::ADMIN_EMAIL));
        $this->assertNull(Session::get(ITwoFactorRateLimitService::PENDING_USER_SESSION_KEY));

        $max = (int)config('two_factor.rate_limit.max_enroll_requests', 5);
        for ($i = 0; $i < $max; $i++) {
            $this->assertEquals(200, $this->enroll()->getStatusCode(), "request #" . ($i + 1) . " must be accepted");
        }

        $response = $this->enroll();

        $this->assertEquals(429, $response->getStatusCode());
        $this->assertSame((string)$max, $response->headers->get('X-RateLimit-Limit'));
    }

    public function testMissingCurrentPasswordNamesTheActionAndCountsAsAFailure(): void
    {
        $user = $this->enrolledPlainUser();
        $this->be($user);

        try {
            $response = $this->action('POST', 'Api\\UserApiController@regenerateRecoveryCodes', [], ['_token' => Session::token()]);
            $this->assertEquals(412, $response->getStatusCode());
            $this->assertStringContainsString(
                'current_password is needed to regenerate the recovery codes.',
                $response->getContent()
            );
            $this->assertSame(1, $this->passwordConfirmAttempts($user));

            $response = $this->action('POST', 'Api\\UserApiController@disableTwoFactor', [], ['_token' => Session::token()]);
            $this->assertEquals(412, $response->getStatusCode());
            $this->assertStringContainsString(
                'current_password is needed to disable two-factor authentication.',
                $response->getContent()
            );
            $this->assertSame(2, $this->passwordConfirmAttempts($user));
        } finally {
            $this->forgetPasswordConfirmCounter($user);
        }
    }

    public function testPasswordConfirmationRateLimitIsSharedByDisableAndRegenerateAndCountsOnlyFailures(): void
    {
        // a plain user with 2FA on: not enforced by group, so disable reaches the password check
        $user = $this->enrolledPlainUser();
        $this->be($user);
        $max = (int)config('two_factor.rate_limit.max_password_confirm_attempts', 5);

        try {
            // a successful confirmation gives its attempt back
            $this->assertEquals(200, $this->regenerate(self::SEED_PASSWORD)->getStatusCode());
            $this->assertSame(0, $this->passwordConfirmAttempts($user));

            // failures on either route draw from the same budget
            for ($i = 0; $i < $max; $i++) {
                $response = $i % 2 === 0
                    ? $this->regenerate('not-the-password')
                    : $this->disableTwoFactor('not-the-password');
                $this->assertEquals(412, $response->getStatusCode(), "attempt #" . ($i + 1) . " must reach the password check");
                $this->assertStringContainsString('current_password is not correct', $response->getContent());
            }

            // the right password no longer gets through, on either route
            $response = $this->regenerate(self::SEED_PASSWORD);
            $this->assertEquals(429, $response->getStatusCode());
            $this->assertSame((string)$max, $response->headers->get('X-RateLimit-Limit'));
            $this->assertEquals(429, $this->disableTwoFactor(self::SEED_PASSWORD)->getStatusCode());
        } finally {
            $this->forgetPasswordConfirmCounter($user);
        }
    }

    public function testRejectedRequestsOverThePasswordConfirmLimitGiveTheirReservationBack(): void
    {
        $user = $this->enrolledPlainUser();
        $this->be($user);
        $max = (int)config('two_factor.rate_limit.max_password_confirm_attempts', 5);

        try {
            for ($i = 0; $i < $max; $i++) {
                $this->assertEquals(412, $this->regenerate('not-the-password')->getStatusCode());
            }

            // rejected for being over the limit: none of them may stay charged
            for ($i = 0; $i < 3; $i++) {
                $this->assertEquals(429, $this->regenerate(self::SEED_PASSWORD)->getStatusCode());
                $this->assertEquals(429, $this->disableTwoFactor(self::SEED_PASSWORD)->getStatusCode());
            }

            $this->assertSame($max, $this->passwordConfirmAttempts($user), 'only the real failures stay on the counter');
        } finally {
            $this->forgetPasswordConfirmCounter($user);
        }
    }

    public function testDisableRefusalsThatAreNotAWrongPasswordDoNotCountAgainstThePasswordConfirmLimit(): void
    {
        $max = (int)config('two_factor.rate_limit.max_password_confirm_attempts', 5);

        // member of an enforced group: refused before any password is checked
        $admin = $this->user(self::ADMIN_EMAIL);
        $this->be($admin);
        for ($i = 0; $i <= $max; $i++) {
            $response = $this->disableTwoFactor('not-the-password');
            $this->assertEquals(412, $response->getStatusCode());
            $this->assertStringContainsString('cannot be turned off', $response->getContent());
        }
        $this->assertSame(0, $this->passwordConfirmAttempts($admin));
        $this->assertEquals(200, $this->regenerate(self::SEED_PASSWORD)->getStatusCode(), 'the user must not be locked out');

        // 2FA not enabled: same
        $plain = $this->user($this->createPlainUser());
        $this->be($plain);
        try {
            for ($i = 0; $i <= $max; $i++) {
                $response = $this->disableTwoFactor('not-the-password');
                $this->assertEquals(412, $response->getStatusCode());
                $this->assertStringContainsString('not enabled', $response->getContent());
            }
            $this->assertSame(0, $this->passwordConfirmAttempts($plain));
        } finally {
            $this->forgetPasswordConfirmCounter($plain);
        }
    }

    public function testAcknowledgeWithAnEarlierBatchIdIsRejectedAndLeavesTheColumnUnchanged(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $service = App::make(IRecoveryCodeService::class);
        $first = $service->generateRecoveryCodes($admin);
        $second = $service->generateRecoveryCodes($admin);
        $this->assertNotSame($first->getBatchId(), $second->getBatchId());
        $this->be($admin);

        $this->assertEquals(412, $this->acknowledge($first->getBatchId())->getStatusCode());

        EntityManager::clear();
        $this->assertNull(EntityManager::getRepository(User::class)->find($admin->getId())->getRecoveryCodesAcknowledgedAt());
        $this->assertSame(0, $this->countAudit($admin->getId(), TwoFactorAuditLog::EventRecoveryCodesAcknowledged));
    }

    public function testAcknowledgingTheCurrentBatchTwiceSucceedsAndWritesOneAuditRow(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $batch = App::make(IRecoveryCodeService::class)->generateRecoveryCodes($admin);
        $this->be($admin);

        $this->assertEquals(200, $this->acknowledge($batch->getBatchId())->getStatusCode());
        $this->assertEquals(200, $this->acknowledge($batch->getBatchId())->getStatusCode());

        $this->assertSame(1, $this->countAudit($admin->getId(), TwoFactorAuditLog::EventRecoveryCodesAcknowledged));
        EntityManager::clear();
        $entries = EntityManager::getRepository(TwoFactorAuditLog::class)
            ->findBy(['user' => $admin->getId(), 'event_type' => TwoFactorAuditLog::EventRecoveryCodesAcknowledged]);
        $this->assertSame(['batch_id' => $batch->getBatchId()], $entries[0]->getMetadata());
    }

    public function testAcknowledgeRequiresAnIntegerBatchId(): void
    {
        $this->be($this->user(self::ADMIN_EMAIL));

        $response = $this->action('POST', 'Api\\UserApiController@acknowledgeRecoveryCodes', [], [
            'batch_id' => 'abc',
            '_token'   => Session::token(),
        ]);

        $this->assertEquals(412, $response->getStatusCode());
    }

    public function testRegeneratingResetsTheAcknowledgmentAndTheGenerationAuditCarriesTheBatchId(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $service = App::make(IRecoveryCodeService::class);
        $first = $service->generateRecoveryCodes($admin);
        $service->acknowledgeRecoveryCodes($admin, $first->getBatchId());

        $second = $service->generateRecoveryCodes($admin);

        $this->assertGreaterThan($first->getBatchId(), $second->getBatchId());
        $this->assertSame($second->getBatchId(), $service->getCurrentBatchId($admin));
        $this->assertNull($admin->getRecoveryCodesAcknowledgedAt());
        $this->assertTrue($service->requiresRecoveryCodeEnrollment($admin));

        EntityManager::clear();
        $generated = EntityManager::getRepository(TwoFactorAuditLog::class)
            ->findBy(['user' => $admin->getId(), 'event_type' => TwoFactorAuditLog::EventRecoveryCodesGenerated]);
        $ids = array_map(fn($e) => $e->getMetadata()['batch_id'], $generated);
        sort($ids);
        $this->assertSame([$first->getBatchId(), $second->getBatchId()], $ids);
    }

    // -------------------------------------------------------------------------
    // Authenticate middleware: backurl and JSON requests
    // -------------------------------------------------------------------------

    public function testJsonRequestIgnoresTheSessionBackurl(): void
    {
        $this->be($this->user(self::ADMIN_EMAIL));
        Session::put('backurl', 'https://example.test/deep/link');

        $response = $this->action(
            'GET', 'Api\\UserActionApiController@getActionsByCurrentUser', [], [], [], [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']
        );

        $this->assertNotEquals(302, $response->getStatusCode(), 'an XHR must reach its controller, not be redirected to backurl');
        $this->assertSame('https://example.test/deep/link', Session::get('backurl'), 'backurl must stay for the real navigation');
    }

    public function testNonJsonRequestStillFollowsTheSessionBackurl(): void
    {
        $this->be($this->user(self::ADMIN_EMAIL));
        Session::put('backurl', 'https://example.test/deep/link');

        $response = $this->action('GET', 'Api\\UserActionApiController@getActionsByCurrentUser');

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertSame('https://example.test/deep/link', $response->headers->get('Location'));
        $this->assertNull(Session::get('backurl'));
    }

    private function enroll()
    {
        return $this->action('POST', 'Api\\UserApiController@enrollRecoveryCodes', [], ['_token' => Session::token()]);
    }

    private function regenerate(string $password)
    {
        return $this->action('POST', 'Api\\UserApiController@regenerateRecoveryCodes', [], [
            'current_password' => $password,
            '_token'           => Session::token(),
        ]);
    }

    private function disableTwoFactor(string $password)
    {
        return $this->action('POST', 'Api\\UserApiController@disableTwoFactor', [], [
            'current_password' => $password,
            '_token'           => Session::token(),
        ]);
    }

    private function acknowledge(int $batchId)
    {
        return $this->action('POST', 'Api\\UserApiController@acknowledgeRecoveryCodes', [], [
            'batch_id' => $batchId,
            '_token'   => Session::token(),
        ]);
    }

    private function giveUserAcknowledgedBatch(User $user): int
    {
        /** @var IRecoveryCodeService $service */
        $service = App::make(IRecoveryCodeService::class);
        $batch = $service->generateRecoveryCodes($user);
        $this->assertTrue($service->acknowledgeRecoveryCodes($user, $batch->getBatchId()));
        return $batch->getBatchId();
    }

    // -------------------------------------------------------------------------
    // post-verify transaction boundary (Task 5: device-trust atomic, audit best-effort)
    // -------------------------------------------------------------------------

    public function testAuditFailureDoesNotBlockLogin(): void
    {
        // Audit is best-effort: a failure emitting challenge_succeeded must NOT
        // 500 a user whose OTP is already redeemed and session established.
        $auditMock = \Mockery::mock(ITwoFactorAuditService::class);
        $auditMock->shouldReceive('log')
            ->andReturnUsing(function (User $user, string $eventType) {
                // Allow challenge_issued (postLogin) so the challenge is created;
                // blow up only on the post-success event.
                if ($eventType === TwoFactorAuditLog::EventChallengeSucceeded) {
                    throw new \Exception('audit sink unavailable');
                }
            });
        $this->app->instance(ITwoFactorAuditService::class, $auditMock);

        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        $response = $this->verify($code);

        $this->assertEquals(200, $response->getStatusCode(), 'a best-effort audit failure must not fail the login');
        $this->assertTrue(Auth::check(), 'session must be established despite the audit failure');
    }

    public function testRecoveryAuditFailureDoesNotBlockLogin(): void
    {
        // Audit is best-effort: a failure emitting recovery_used must NOT 500 a
        // user whose recovery code is already burned and session established.
        $admin = $this->user(self::ADMIN_EMAIL);
        $plain = 'RECOVERYAUDITFAIL' . strtoupper(uniqid());
        $this->createRecoveryCode($admin, $plain, false);

        $auditMock = \Mockery::mock(ITwoFactorAuditService::class);
        $auditMock->shouldReceive('log')
            ->andReturnUsing(function (User $user, string $eventType) {
                // Allow challenge_issued (postLogin) so the challenge is created;
                // blow up only on the post-success event.
                if ($eventType === TwoFactorAuditLog::EventRecoveryUsed) {
                    throw new \Exception('audit sink unavailable');
                }
            });
        $this->app->instance(ITwoFactorAuditService::class, $auditMock);

        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        $response = $this->recovery($plain);

        $this->assertEquals(200, $response->getStatusCode(), 'a best-effort audit failure must not fail the login');
        $this->assertTrue(Auth::check(), 'session must be established despite the audit failure');
    }

    public function testRecoveryCodesStatusFailureDoesNotBlockOTPLogin(): void
    {
        // The recovery-codes standing is best-effort: it is read after the OTP is
        // redeemed and the session established, so a failure must NOT 500 the
        // user - the response still carries redirect_url, just without the status.
        $this->failRecoveryCodesStatus();

        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $response = $this->verify($this->latestOtpCode(self::ADMIN_EMAIL));

        $this->assertEquals(200, $response->getStatusCode(), 'a recovery-codes status failure must not fail the login');
        $this->assertTrue(Auth::check(), 'session must be established despite the status failure');
        $payload = json_decode($response->getContent(), true);
        $this->assertStringStartsWith('http', $payload['redirect_url'] ?? '');
        $this->assertArrayNotHasKey('recovery_codes_remaining', $payload);
    }

    public function testRecoveryCodesStatusFailureDoesNotBlockRecoveryLogin(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $plain = 'RECOVERYSTATUSFAIL' . strtoupper(uniqid());
        $this->createRecoveryCode($admin, $plain, false);
        $this->failRecoveryCodesStatus();

        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $response = $this->recovery($plain);

        $this->assertEquals(200, $response->getStatusCode(), 'a recovery-codes status failure must not fail the login');
        $this->assertTrue(Auth::check(), 'session must be established despite the status failure');
        $payload = json_decode($response->getContent(), true);
        $this->assertStringStartsWith('http', $payload['redirect_url'] ?? '');
        $this->assertArrayNotHasKey('recovery_codes_remaining', $payload);
    }

    private function failRecoveryCodesStatus(): void
    {
        // Only getStatus() fails: the login flow itself also depends on this service
        // (e.g. MFAGateService::requiresRecoveryCodeEnrollment()), so every other
        // method passes through to the real implementation (final, so no partial mock).
        $real = $this->app->make(IRecoveryCodeService::class);
        $mock = \Mockery::mock(IRecoveryCodeService::class);
        foreach ((new \ReflectionClass(IRecoveryCodeService::class))->getMethods() as $method) {
            $name = $method->getName();
            if ($name === 'getStatus') continue;
            $mock->shouldReceive($name)->andReturnUsing(fn (...$args) => $real->{$name}(...$args));
        }
        $mock->shouldReceive('getStatus')->andThrow(new \RuntimeException('recovery codes store unavailable'));
        $this->app->instance(IRecoveryCodeService::class, $mock);
    }

    public function testDeviceTrustFailureDoesNotBlockLogin(): void
    {
        // Device-trust enrollment is best-effort: by the time it runs the OTP is
        // already redeemed and the session established, so a failure must NOT 500
        // the user (which would lock them out on retry against a now-burned OTP),
        // and the pending MFA state must still be cleared.
        $deviceTrustMock = \Mockery::mock(IDeviceTrustService::class);
        // Gate path: no cookie -> not trusted, so the challenge is still issued.
        $deviceTrustMock->shouldReceive('isDeviceTrusted')->andReturn(false);
        // Enrollment blows up AFTER the OTP has been redeemed and the session set.
        $deviceTrustMock->shouldReceive('trustDevice')
            ->andThrow(new \Exception('trusted-device store unavailable'));
        $this->app->instance(IDeviceTrustService::class, $deviceTrustMock);

        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        $response = $this->verify($code, true); // trust_device = true

        $this->assertEquals(200, $response->getStatusCode(), 'a best-effort device-trust failure must not fail the login');
        $this->assertTrue(Auth::check(), 'session must be established despite the device-trust failure');
        $this->assertNull(Session::get(MFAConstants::SESSION_KEY_PENDING_USER_ID), 'pending MFA state must be cleared even when device-trust enrollment fails');
    }

    // -------------------------------------------------------------------------
    // recovery codes
    // -------------------------------------------------------------------------

    public function testRecoveryCodeLoginSucceeds(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $plain = 'RECOVERYPLAIN123';
        $codeId = $this->createRecoveryCode($admin, $plain, false);

        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $response = $this->recovery($plain);

        $this->assertResponseStatus(200);
        $payload = json_decode($response->getContent(), true);
        $this->assertIsString($payload['redirect_url'] ?? null);
        $this->assertTrue(Auth::check());

        // Wire contract consumed by login.js's low-recovery-codes warning
        // (RecoveryCodesStatus::toArray()) - expected values come from config,
        // not from re-deriving the service's own math.
        $this->assertIsInt($payload['recovery_codes_remaining'] ?? null);
        $this->assertSame((int) Config::get('auth.recovery_codes.count'), $payload['recovery_codes_total'] ?? null);
        $this->assertSame((int) Config::get('auth.recovery_codes.low_threshold'), $payload['recovery_codes_low_threshold'] ?? null);

        EntityManager::clear();
        $code = EntityManager::find(UserRecoveryCode::class, $codeId);
        $this->assertTrue($code->isUsed(), 'the recovery code must be marked used');
        $this->assertGreaterThan(0, $this->countAudit($admin->getId(), TwoFactorAuditLog::EventRecoveryUsed));
    }

    public function testUsedRecoveryCodeFails(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $plain = 'RECOVERYUSED456';
        $this->createRecoveryCode($admin, $plain, true); // already used

        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $response = $this->recovery($plain);

        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_INVALID_RECOVERY, $payload['error_code']);
        $this->assertFalse(Auth::check());
    }

    public function testRecoveryWithStaleOAuth2ClientFailsBeforeBurningCode(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $plain = 'RECOVERYSTALE789';
        $codeId = $this->createRecoveryCode($admin, $plain, false);

        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        // A pending OAuth2 authorization request whose client no longer exists
        // (e.g. deleted mid-login). verify2FA() fails this via
        // resolveClientFromMemento() BEFORE redeeming the OTP; recovery must
        // apply the same guard instead of burning the single-use code and
        // establishing a session for a doomed authorization request.
        App::make(IMementoOAuth2SerializerService::class)->serialize(
            OAuth2RequestMemento::buildFromState([
                OAuth2Protocol::OAuth2Protocol_ResponseType => OAuth2Protocol::OAuth2Protocol_ResponseType_Code,
                OAuth2Protocol::OAuth2Protocol_ClientId     => 'stale-client-' . uniqid(),
                OAuth2Protocol::OAuth2Protocol_RedirectUri  => 'https://client.invalid/callback',
            ])
        );

        $response = $this->recovery($plain);

        $this->assertResponseStatus(412);
        $this->assertFalse(Auth::check(), 'no session must be established when the pending OAuth2 client cannot be resolved');

        EntityManager::clear();
        $code = EntityManager::find(UserRecoveryCode::class, $codeId);
        $this->assertFalse($code->isUsed(), 'the recovery code must NOT be burned when the pending OAuth2 request points at a non-existent client');
    }

    // -------------------------------------------------------------------------
    // branch coverage: validator 412s, vanished pending user, expired session,
    // stale OAuth2 client on verify2FA, audit failure on the FAILED-verify path
    // -------------------------------------------------------------------------

    public function testVerifyValidatorRejectsMalformedRequest(): void
    {
        $response = $this->action('POST', 'UserController@verify2FA', [
            'method' => 'bogus-method',
            '_token' => Session::token(),
        ]);

        $this->assertResponseStatus(412);
        $this->assertFalse(Auth::check());
    }

    public function testRecoveryValidatorRejectsMalformedRequest(): void
    {
        $response = $this->action('POST', 'UserController@verify2FARecovery', [
            '_token' => Session::token(),
        ]);

        $this->assertResponseStatus(412);
        $this->assertFalse(Auth::check());
    }

    public function testVerifyWithVanishedPendingUserFailsAsExpiredSession(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        // The pending user disappeared between challenge and verification
        // (e.g. deleted account) - must clear the pending state, not 500.
        Session::put(MFAConstants::SESSION_KEY_PENDING_USER_ID, PHP_INT_MAX);

        $response = $this->verify('123456');

        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_SESSION_EXPIRED, $payload['error_code']);
        $this->assertFalse(Auth::check());
        $this->assertNull(Session::get(MFAConstants::SESSION_KEY_PENDING_USER_ID), 'the orphaned pending state must be cleared');
    }

    public function testRecoveryWithoutPendingChallengeFailsAsExpiredSession(): void
    {
        // No prior postLogin -> no pending state.
        $response = $this->recovery('ANYCODE123');

        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_SESSION_EXPIRED, $payload['error_code']);
        $this->assertFalse(Auth::check());
    }

    public function testRecoveryWithVanishedPendingUserFailsAsExpiredSession(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        Session::put(MFAConstants::SESSION_KEY_PENDING_USER_ID, PHP_INT_MAX);

        $response = $this->recovery('ANYCODE123');

        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_SESSION_EXPIRED, $payload['error_code']);
        $this->assertFalse(Auth::check());
        $this->assertNull(Session::get(MFAConstants::SESSION_KEY_PENDING_USER_ID), 'the orphaned pending state must be cleared');
    }

    public function testVerifyWithStaleOAuth2ClientFailsBeforeRedeemingOTP(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        // Same guard already proven for recovery: a pending OAuth2 request
        // whose client no longer exists must fail BEFORE the OTP is redeemed.
        App::make(IMementoOAuth2SerializerService::class)->serialize(
            OAuth2RequestMemento::buildFromState([
                OAuth2Protocol::OAuth2Protocol_ResponseType => OAuth2Protocol::OAuth2Protocol_ResponseType_Code,
                OAuth2Protocol::OAuth2Protocol_ClientId     => 'stale-client-' . uniqid(),
                OAuth2Protocol::OAuth2Protocol_RedirectUri  => 'https://client.invalid/callback',
            ])
        );

        $response = $this->verify($code);

        $this->assertResponseStatus(412);
        $this->assertFalse(Auth::check(), 'no session must be established when the pending OAuth2 client cannot be resolved');

        /** @var IOAuth2OTPRepository $otpRepo */
        $otpRepo = App::make(IOAuth2OTPRepository::class);
        EntityManager::clear();
        $otp = $otpRepo->getByValue($code);
        $this->assertNotNull($otp);
        $this->assertFalse($otp->isRedeemed(), 'the OTP must NOT be redeemed when the pending OAuth2 request points at a non-existent client');
    }

    public function testFailedVerifyAuditFailureStillReturnsClean401(): void
    {
        // Audit is best-effort on the FAILED path too: a failure emitting
        // challenge_failed must not turn the clean 401 (whose error_code the
        // rate-limit middleware keys on) into a 500.
        $auditMock = \Mockery::mock(ITwoFactorAuditService::class);
        $auditMock->shouldReceive('log')
            ->andReturnUsing(function (User $user, string $eventType) {
                if ($eventType === TwoFactorAuditLog::EventChallengeFailed) {
                    throw new \Exception('audit sink unavailable');
                }
            });
        $this->app->instance(ITwoFactorAuditService::class, $auditMock);

        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        $response = $this->verify('000000');

        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_VERIFICATION_FAILED, $payload['error_code']);
        $this->assertFalse(Auth::check());
    }

    public function testFailedRecoveryAuditFailureStillReturnsClean401(): void
    {
        $auditMock = \Mockery::mock(ITwoFactorAuditService::class);
        $auditMock->shouldReceive('log')
            ->andReturnUsing(function (User $user, string $eventType) {
                if ($eventType === TwoFactorAuditLog::EventChallengeFailed) {
                    throw new \Exception('audit sink unavailable');
                }
            });
        $this->app->instance(ITwoFactorAuditService::class, $auditMock);

        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        $response = $this->recovery('WRONGCODE999');

        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_INVALID_RECOVERY, $payload['error_code']);
        $this->assertFalse(Auth::check());
    }

    // -------------------------------------------------------------------------
    // full OIDC circuit: authorize -> login -> MFA -> consent -> auth code
    // -------------------------------------------------------------------------

    private const OIDC_CLIENT_ID    = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';
    private const OIDC_REDIRECT_URI = 'https://www.test.com/oauth2';

    public function testFullOIDCFlowWithMFAChallengeAndConsentDeliversAuthCode(): void
    {
        $this->startOIDCFlowUpToChallenge();

        $response = $this->verify($this->latestOtpCode(self::ADMIN_EMAIL));

        $this->assertResponseStatus(200);
        $payload = json_decode($response->getContent(), true);
        $this->assertTrue(Auth::check(), 'second factor verified - session must be established');
        $this->assertSame(
            URL::action('OAuth2\OAuth2ProviderController@auth'),
            $payload['redirect_url'] ?? null,
            'the XHR must be told to navigate back to the authorization endpoint so the pending OIDC request resumes'
        );

        $this->completeConsentAndGetAuthCode();
    }

    public function testOIDCFlowMFACodeIgnoresClientPasswordlessLifetime(): void
    {
        // Regression: a client whose passwordless otp_lifetime is 0 ("never
        // expires") made every MFA code it triggered come out with lifetime 0,
        // which the login screen renders as already expired - VERIFY stayed
        // disabled and resends (200, still lifetime 0) could not recover it.
        $client = EntityManager::getRepository(Client::class)->findOneBy(['client_id' => self::OIDC_CLIENT_ID]);
        $this->assertInstanceOf(Client::class, $client);
        $originalLifetime = $client->getOtpLifetime();
        $client->setOtpLifetime(0);
        EntityManager::persist($client);
        EntityManager::flush();

        try {
            $this->startOIDCFlowUpToChallenge();

            $expected = intval(Config::get('two_factor.otp_lifetime'));
            $this->assertGreaterThan(0, $expected);

            EntityManager::clear();
            $otps = App::make(IOAuth2OTPRepository::class)->getByUserNameNotRedeemed(self::ADMIN_EMAIL);
            $this->assertNotEmpty($otps);
            $this->assertSame($expected, end($otps)->getLifetime(), 'the MFA code must not inherit the client passwordless lifetime');
            $this->assertSame($expected, intval(Session::get('otp_lifetime')), 'the countdown seed persisted for refreshes must match');

            $response = $this->action('POST', 'UserController@resend2FA', ['method' => User::MFAMethod_OTP]);
            $this->assertResponseStatus(200);
            $payload = json_decode($response->getContent(), true);
            $this->assertSame($expected, $payload['otp_lifetime'], 'a resend must return the same positive lifetime');
        } finally {
            $client = EntityManager::getRepository(Client::class)->findOneBy(['client_id' => self::OIDC_CLIENT_ID]);
            $client->setOtpLifetime($originalLifetime);
            EntityManager::persist($client);
            EntityManager::flush();
        }
    }

    public function testFullOIDCFlowWithRecoveryCodeAndConsentDeliversAuthCode(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $plain = 'RECOVERYOIDC321';
        $this->createRecoveryCode($admin, $plain, false);

        $this->startOIDCFlowUpToChallenge();

        $response = $this->recovery($plain);

        $this->assertResponseStatus(200);
        $payload = json_decode($response->getContent(), true);
        $this->assertTrue(Auth::check(), 'recovery code verified - session must be established');
        $this->assertSame(
            URL::action('OAuth2\OAuth2ProviderController@auth'),
            $payload['redirect_url'] ?? null,
            'the XHR must be told to navigate back to the authorization endpoint so the pending OIDC request resumes'
        );

        $this->completeConsentAndGetAuthCode();
    }

    public function testOIDCFlowWrongRecoveryCodeThenCorrectCompletesCircuit(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $plain = 'RECOVERYRETRY111';
        $this->createRecoveryCode($admin, $plain, false);

        $this->startOIDCFlowUpToChallenge();

        // Wrong code: rejected without killing the pending challenge or the
        // OAuth2 memento - the user must be able to retry within the same flow.
        $response = $this->recovery('WRONGCODE000');
        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_INVALID_RECOVERY, $payload['error_code']);
        $this->assertFalse(Auth::check(), 'a rejected recovery code must not establish a session');

        // Correct code on the retry: the same OIDC flow completes end to end.
        $response = $this->recovery($plain);
        $this->assertResponseStatus(200);
        $payload = json_decode($response->getContent(), true);
        $this->assertTrue(Auth::check());
        $this->assertSame(URL::action('OAuth2\OAuth2ProviderController@auth'), $payload['redirect_url'] ?? null);

        $this->completeConsentAndGetAuthCode();
    }

    public function testOIDCFlowConsecutiveWrongRecoveryCodesHitRateLimit(): void
    {
        $admin = $this->user(self::ADMIN_EMAIL);
        $plain = 'RECOVERYLIMIT222';
        $this->createRecoveryCode($admin, $plain, false);

        $this->startOIDCFlowUpToChallenge();

        $max = (int) Config::get('two_factor.rate_limit.max_attempts');
        for ($i = 0; $i < $max; $i++) {
            $response = $this->recovery('WRONGCODE' . $i);
            $this->assertResponseStatus(401);
            $payload = json_decode($response->getContent(), true);
            $this->assertSame(MFAConstants::ERROR_CODE_INVALID_RECOVERY, $payload['error_code']);
            $this->assertFalse(Auth::check());
        }

        // Threshold reached: even the CORRECT code is rejected while the
        // window lasts, still without a session - brute-forcing recovery codes
        // inside a pending OIDC flow cannot buy extra attempts.
        $response = $this->recovery($plain);
        $this->assertResponseStatus(429);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_RATE_LIMIT, $payload['error_code']);
        $this->assertFalse(Auth::check(), 'a rate-limited attempt must not establish a session even with a valid code');
    }

    public function testOIDCFlowBurnedRecoveryCodeFailsThenFreshCodeCompletesCircuit(): void
    {
        $admin  = $this->user(self::ADMIN_EMAIL);
        $burned = 'RECOVERYBURNED33';
        $fresh  = 'RECOVERYFRESH444';
        $this->createRecoveryCode($admin, $burned, true); // already used
        $freshId = $this->createRecoveryCode($admin, $fresh, false);

        $this->startOIDCFlowUpToChallenge();

        // A burned (single-use, already redeemed) code is rejected like any
        // other invalid code.
        $response = $this->recovery($burned);
        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_INVALID_RECOVERY, $payload['error_code']);
        $this->assertFalse(Auth::check(), 'a burned recovery code must not establish a session');

        // A fresh code still completes the same OIDC flow afterwards.
        $response = $this->recovery($fresh);
        $this->assertResponseStatus(200);
        $this->assertTrue(Auth::check());

        EntityManager::clear();
        $code = EntityManager::find(UserRecoveryCode::class, $freshId);
        $this->assertTrue($code->isUsed(), 'the fresh recovery code must be marked used');

        $this->completeConsentAndGetAuthCode();
    }

    public function testOIDCFlowWrongOTPThenCorrectCompletesCircuit(): void
    {
        $this->startOIDCFlowUpToChallenge();
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        // Wrong OTP: rejected without killing the pending challenge or the
        // OAuth2 memento - the user must be able to retry within the same flow.
        $response = $this->verify('000000');
        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_VERIFICATION_FAILED, $payload['error_code']);
        $this->assertFalse(Auth::check(), 'a rejected OTP must not establish a session');

        // Correct OTP on the retry: the same OIDC flow completes end to end.
        $response = $this->verify($code);
        $this->assertResponseStatus(200);
        $payload = json_decode($response->getContent(), true);
        $this->assertTrue(Auth::check());
        $this->assertSame(URL::action('OAuth2\OAuth2ProviderController@auth'), $payload['redirect_url'] ?? null);

        $this->completeConsentAndGetAuthCode();
    }

    public function testOIDCFlowConsecutiveWrongOTPsHitRateLimit(): void
    {
        $this->startOIDCFlowUpToChallenge();
        $code = $this->latestOtpCode(self::ADMIN_EMAIL);

        $max = (int) Config::get('two_factor.rate_limit.max_attempts');
        for ($i = 0; $i < $max; $i++) {
            $response = $this->verify('00000' . $i);
            $this->assertResponseStatus(401);
            $payload = json_decode($response->getContent(), true);
            $this->assertSame(MFAConstants::ERROR_CODE_VERIFICATION_FAILED, $payload['error_code']);
            $this->assertFalse(Auth::check());
        }

        // Threshold reached: even the CORRECT code is rejected while the
        // window lasts, still without a session - brute-forcing the OTP inside
        // a pending OIDC flow cannot buy extra attempts.
        $response = $this->verify($code);
        $this->assertResponseStatus(429);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_RATE_LIMIT, $payload['error_code']);
        $this->assertFalse(Auth::check(), 'a rate-limited attempt must not establish a session even with a valid code');
    }

    public function testOIDCFlowRedeemedOTPFailsThenResendCompletesCircuit(): void
    {
        $this->startOIDCFlowUpToChallenge();
        $burned = $this->latestOtpCode(self::ADMIN_EMAIL);

        // Burn the issued OTP directly (single-use, already redeemed) - the
        // OTP analog of an already-used recovery code.
        /** @var IOAuth2OTPRepository $otpRepo */
        $otpRepo = App::make(IOAuth2OTPRepository::class);
        $otp = $otpRepo->getByValue($burned);
        $this->assertNotNull($otp);
        $otp->redeem();
        EntityManager::persist($otp);
        EntityManager::flush();

        $response = $this->verify($burned);
        $this->assertResponseStatus(401);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_VERIFICATION_FAILED, $payload['error_code']);
        $this->assertFalse(Auth::check(), 'a redeemed OTP must not establish a session');

        // Resend issues a fresh code; the same OIDC flow completes with it.
        $this->resend();
        $this->assertResponseStatus(200);
        $fresh = $this->latestOtpCode(self::ADMIN_EMAIL);
        $this->assertNotSame($burned, $fresh);

        $response = $this->verify($fresh);
        $this->assertResponseStatus(200);
        $this->assertTrue(Auth::check());

        $this->completeConsentAndGetAuthCode();
    }

    /**
     * Starts an OIDC authorization-code request and walks it up to the MFA
     * challenge: authorize -> redirected to login -> password accepted ->
     * challenge issued, no session yet. The OAuth2 memento is serialized by
     * the authorize endpoint, so the whole login leg runs under the
     * OAuth2LoginStrategy, client-scoped OTP included.
     */
    private function startOIDCFlowUpToChallenge(): void
    {
        $this->startOIDCAuthorizationRequest();

        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        $this->assertResponseStatus(302);
        $this->assertFalse(Auth::check(), 'password alone must not establish a session while MFA is pending');
    }

    /**
     * Sends the OIDC authorization-code request: the authorize endpoint
     * serializes the memento and bounces to the login screen, so every login
     * call that follows runs under the OAuth2LoginStrategy.
     */
    private function startOIDCAuthorizationRequest(array $extraParams = []): void
    {
        $response = $this->action('POST', 'OAuth2\OAuth2ProviderController@auth', array_merge([
            'client_id'     => self::OIDC_CLIENT_ID,
            'redirect_uri'  => self::OIDC_REDIRECT_URI,
            'response_type' => 'code',
            'scope'         => 'openid profile email',
        ], $extraParams));
        $this->assertResponseStatus(302);
        $this->assertTrue(
            str_contains($response->getTargetUrl(), '/login'),
            'an unauthenticated OIDC request must bounce to the login screen'
        );
    }

    /**
     * Walks the consent leg (first authorization for this client, so consent is
     * required) and asserts the authorization code is delivered to the client's
     * redirect_uri.
     */
    private function completeConsentAndGetAuthCode(): void
    {
        // The top-level navigation the SPA performs with redirect_url: the auth
        // endpoint rebuilds the authorization request from the session memento.
        $response = $this->action('GET', 'OAuth2\OAuth2ProviderController@auth');
        $this->assertResponseStatus(302);
        $this->assertSame(
            URL::action('UserController@getConsent'),
            $response->getTargetUrl(),
            'first authorization for this client must land on the consent screen'
        );

        $this->action('GET', 'UserController@getConsent');
        $this->assertResponseStatus(200);

        $this->action('POST', 'UserController@postConsent', [
            'trust'  => IAuthService::AuthorizationResponse_AllowOnce,
            '_token' => Session::token(),
        ]);
        $this->assertResponseStatus(302);

        $response = $this->action('GET', 'OAuth2\OAuth2ProviderController@auth');
        $this->assertResponseStatus(302);

        $url = $response->getTargetUrl();
        $this->assertTrue(
            str_starts_with($url, self::OIDC_REDIRECT_URI),
            "the final hop must deliver to the client redirect_uri, got: {$url}"
        );
        parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
        $this->assertNotEmpty($query['code'] ?? null, 'an authorization code must be delivered to the client');
    }

    // -------------------------------------------------------------------------
    // resend
    // -------------------------------------------------------------------------

    public function testResendEndpointReturnsChallengePayload(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        $response = $this->resend();

        $this->assertResponseStatus(200);
        $payload = json_decode($response->getContent(), true);
        $this->assertArrayHasKey('otp_length', $payload);
        $this->assertArrayHasKey('otp_lifetime', $payload);
    }

    // -------------------------------------------------------------------------
    // rate limiting
    // -------------------------------------------------------------------------

    public function testVerifyRateLimitBlocksAfterThreshold(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        $max = (int) Config::get('two_factor.rate_limit.max_attempts');
        for ($i = 0; $i < $max; $i++) {
            $this->verify('bad-code-' . $i);
        }

        $response = $this->verify('bad-code-final');
        $this->assertResponseStatus(429);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_RATE_LIMIT, $payload['error_code']);
        $this->assertSame((string) $max, $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('0', $response->headers->get('X-RateLimit-Remaining'));
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
    }

    public function testRecoveryRateLimitBlocksAfterThreshold(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        $max = (int) Config::get('two_factor.rate_limit.max_attempts');
        for ($i = 0; $i < $max; $i++) {
            $this->recovery('bad-recovery-' . $i);
        }

        $response = $this->recovery('bad-recovery-final');
        $this->assertResponseStatus(429);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_RATE_LIMIT, $payload['error_code']);
        $this->assertSame((string) $max, $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('0', $response->headers->get('X-RateLimit-Remaining'));
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
    }

    public function testResendRateLimitBlocksAfterThreshold(): void
    {
        $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        $max = (int) Config::get('two_factor.rate_limit.max_otp_requests');
        for ($i = 0; $i < $max; $i++) {
            $this->resend();
        }

        $response = $this->resend();
        $this->assertResponseStatus(429);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_RATE_LIMIT, $payload['error_code']);
        $this->assertSame((string) $max, $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('0', $response->headers->get('X-RateLimit-Remaining'));
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
    }

    public function testInitialChallengeIssuanceCountsAgainstResendRateLimitWindow(): void
    {
        // SDS idp-mfa.md §4.12: "The initial OTP issuance during postLogin()
        // shares the 2fa_rate:resend:{user_id} cache key, ensuring the first
        // challenge counts against the same 5-request issuance window as
        // subsequent resends." Each postLogin() call re-issues a challenge and
        // must count against that SAME window.
        $max = (int) Config::get('two_factor.rate_limit.max_otp_requests');
        for ($i = 0; $i < $max; $i++) {
            $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);
        }

        $response = $this->postLogin(self::ADMIN_EMAIL, self::SEED_PASSWORD);

        // Rate-limited postLogin() must reuse errorLogin(), not the JSON
        // contract resend()/verify() use - the password form still submits
        // as a native form POST.
        $this->assertResponseStatus(302, 'must redirect like every other login outcome, not return JSON');
        $this->assertStringContainsString('Too many attempts', Session::get('flash_notice'));
        $this->assertFalse(Auth::check());
    }

    public function testOtpEmailRateLimitBlocksAfterThreshold(): void
    {
        $max = (int) Config::get('two_factor.rate_limit.max_otp_email_requests');
        for ($i = 0; $i < $max; $i++) {
            $this->emitOTP(self::ADMIN_EMAIL);
        }

        $response = $this->emitOTP(self::ADMIN_EMAIL);
        $this->assertResponseStatus(429);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_RATE_LIMIT, $payload['error_code']);

        // A 429 must give the client a standard, machine-readable retry signal -
        // without these, callers have no way to know how long to back off.
        $this->assertSame((string) $max, $response->headers->get('X-RateLimit-Limit'));
        $this->assertSame('0', $response->headers->get('X-RateLimit-Remaining'));
        $retryAfter = $response->headers->get('Retry-After');
        $this->assertNotNull($retryAfter, 'Retry-After must be present on a 429');
        $this->assertGreaterThan(0, (int) $retryAfter);

        // A different email must be unaffected - the subject is per-email, not global.
        // emitOTP() never looks up an existing user before creating the OTP, so a
        // non-seeded literal email is a valid, distinct rate-limit subject here.
        $otherResponse = $this->emitOTP('someone-else@example.com');
        $this->assertNotEquals(429, $otherResponse->getStatusCode());
    }

    public function testOtpEmailRateLimitIsCaseInsensitive(): void
    {
        // users.email has a case-insensitive collation (utf8mb3_unicode_ci) and every
        // session-keyed 2FA action resolves through a case-insensitive DB lookup before
        // ever touching the rate limiter. The otp action has no such lookup - the raw
        // submitted string IS the cache key - so casing must be canonicalized here or
        // an attacker can reset the budget every request by cycling the target email's
        // letter casing, defeating the limit entirely.
        $max = (int) Config::get('two_factor.rate_limit.max_otp_email_requests');
        $casings = ['sebastian@tipit.net', 'Sebastian@Tipit.net', 'SEBASTIAN@TIPIT.NET', 'sEbAsTiAn@tIpIt.NeT'];
        for ($i = 0; $i < $max; $i++) {
            $this->emitOTP($casings[$i % count($casings)]);
        }

        $response = $this->emitOTP('SEBASTIAN@TIPIT.NET');
        $this->assertResponseStatus(429);
        $payload = json_decode($response->getContent(), true);
        $this->assertSame(MFAConstants::ERROR_CODE_RATE_LIMIT, $payload['error_code']);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function postLogin(string $username, string $password, array $cookies = [])
    {
        return $this->action('POST', 'UserController@postLogin', [
            'username' => $username,
            'password' => $password,
            'flow'     => 'password',
            '_token'   => Session::token(),
        ], [], $cookies);
    }

    private function resetLogin()
    {
        return $this->action('POST', 'UserController@resetLogin', [
            '_token' => Session::token(),
        ]);
    }

    private function emitOTP(string $username)
    {
        return $this->action('POST', 'UserController@emitOTP', [
            'username'   => $username,
            'connection' => 'email',
            'send'       => 'code',
            '_token'     => Session::token(),
        ]);
    }

    private function postLoginOTP(string $username, string $code, array $extra = [])
    {
        return $this->action('POST', 'UserController@postLogin', array_merge([
            'username'   => $username,
            'password'   => $code,
            'connection' => 'email',
            'flow'       => 'otp',
            '_token'     => Session::token(),
        ], $extra));
    }

    private function socialLoginAs(string $email)
    {
        Config::set('services.facebook.client_id', 'test-client-id');
        Config::set('services.facebook.client_secret', 'test-client-secret');

        $socialUser = (new \Laravel\Socialite\Two\User())->map([
            'id'     => 'social-' . uniqid(),
            'email'  => $email,
            'name'   => 'Social User',
            'avatar' => null,
        ]);

        $provider = Mockery::mock(SocialiteProviderContract::class);
        $provider->shouldReceive('user')->andReturn($socialUser);

        Socialite::shouldReceive('driver')->with('facebook')->andReturn($provider);

        return $this->action('GET', 'SocialLoginController@callback', ['provider' => 'facebook']);
    }

    private function verify(string $otp, bool $trustDevice = false)
    {
        return $this->action('POST', 'UserController@verify2FA', [
            'otp_value'    => $otp,
            'method'       => User::MFAMethod_OTP,
            'trust_device' => $trustDevice ? '1' : '0',
            '_token'       => Session::token(),
        ]);
    }

    private function recovery(string $code)
    {
        return $this->action('POST', 'UserController@verify2FARecovery', [
            'recovery_code' => $code,
            '_token'        => Session::token(),
        ]);
    }

    private function resend()
    {
        return $this->action('POST', 'UserController@resend2FA', [
            'method' => User::MFAMethod_OTP,
            '_token' => Session::token(),
        ]);
    }

    private function enrolledPlainUser(): User
    {
        $user = $this->user($this->createPlainUser());
        $this->app->make(IRecoveryCodeService::class)->enableTwoFactorAndGenerateCodes($user, User::MFAMethod_OTP);
        return $user;
    }

    private function passwordConfirmAttempts(User $user): int
    {
        return $this->app->make(ITwoFactorRateLimitService::class)
            ->getAttempts(ITwoFactorRateLimitService::ActionPasswordConfirm, $user->getId());
    }

    private function forgetPasswordConfirmCounter(User $user): void
    {
        $this->app->make(ITwoFactorRateLimitService::class)
            ->clear(ITwoFactorRateLimitService::ActionPasswordConfirm, $user->getId());
    }

    private function user(string $email): User
    {
        $repo = EntityManager::getRepository(User::class);
        $user = $repo->getByEmailOrName($email);
        $this->assertInstanceOf(User::class, $user, "user {$email} not found");
        return $user;
    }

    private function createPlainUser(): string
    {
        $email = 'plain.' . uniqid() . '@test.invalid';
        $user = UserFactory::build([
            'first_name'     => 'Plain',
            'last_name'      => 'User',
            'email'          => $email,
            'password'       => self::SEED_PASSWORD,
            'password_enc'   => AuthHelper::AlgSHA1_V2_4,
            'active'         => true,
            'email_verified' => true,
            'identifier'     => 'plain.' . uniqid(),
        ]);
        EntityManager::persist($user);
        EntityManager::flush();
        return $email;
    }

    private function createRecoveryCode(User $user, string $plain, bool $used): int
    {
        $code = new UserRecoveryCode();
        $code->setUser($user);
        $code->setCodeHash(Hash::make($plain));
        if ($used) {
            $code->markUsed();
        }
        EntityManager::persist($code);
        EntityManager::flush();
        return $code->getId();
    }

    private function latestOtpCode(string $email): string
    {
        EntityManager::clear();
        /** @var IOAuth2OTPRepository $repo */
        $repo = App::make(IOAuth2OTPRepository::class);
        $otps = $repo->getByUserNameNotRedeemed($email);
        $this->assertNotEmpty($otps, "no OTP issued for {$email}");
        return end($otps)->getValue();
    }

    private function newestOtpCode(string $email): string
    {
        EntityManager::clear();
        /** @var IOAuth2OTPRepository $repo */
        $repo = App::make(IOAuth2OTPRepository::class);
        $otps = $repo->getByUserNameNotRedeemed($email);
        $this->assertNotEmpty($otps, "no OTP issued for {$email}");
        return reset($otps)->getValue();
    }

    private function countAudit(int $userId, string $eventType): int
    {
        EntityManager::clear();
        return (int) count(
            EntityManager::getRepository(TwoFactorAuditLog::class)
                ->findBy(['user' => $userId, 'event_type' => $eventType])
        );
    }
}
