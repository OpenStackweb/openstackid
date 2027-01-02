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

use App\Jobs\AddUserAction;
use App\Jobs\EmitAuditLogJob;
use App\Events\UserEmailUpdated;
use App\Jobs\RevokeUserGrantsOnAdminRequest;
use App\Jobs\RevokeUserGrantsOnUserLocked;
use Auth\Repositories\IUserRepository;
use Auth\User;
use Database\Migrations\Version20261222120001;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Mockery;
use Psr\Log\NullLogger;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Models\OpenId\OpenIdTrustedSite;
use OpenId\OpenIdProtocol;
use OAuth2\OAuth2Protocol;
use libs\utils\ITransactionService;
use OAuth2\Services\IPrincipalService;
use OAuth2\Services\ITokenService;
use OAuth2\Services\OAuth2ServiceCatalog;
use OpenId\Services\IUserService;
use PHPUnit\Framework\Attributes\DataProvider;
use Services\SecurityPolicies\LockUserCounterMeasure;
use Tests\Traits\OAuth2CodeFlow;
use Utils\Services\IAuthService;
use Utils\Services\ICacheService;
use Utils\Services\UtilsServiceCatalog;

/**
 * Class LockUserRevokeTokenTest
 * Locking a user cuts off the tokens it holds:
 *  - the refresh token grant rejects an inactive owner
 *  - the administrative lock revokes the tokens the user holds (the automatic one does not)
 *  - a server admin can revoke every token of a user with one call
 * @package Tests
 */
final class LockUserRevokeTokenTest extends OpenStackIDBaseTestCase
{
    use OAuth2CodeFlow;

    /**
     * Runs the queued jobs the lock scheduled (the queue is faked on tests).
     */
    private function runRevokeJob(): void
    {
        Queue::assertPushed(RevokeUserGrantsOnUserLocked::class);
        $job = Queue::pushed(RevokeUserGrantsOnUserLocked::class)->first();
        // a worker runs the job on a fresh entity manager: drop the user's tokens collection
        // loaded before the tokens were issued
        $this->freshRequestContext();
        $job->handle(app(ITokenService::class));
    }

    // -------------------------------------------------------------------------
    // Refresh token grant
    // -------------------------------------------------------------------------

    /**
     * A refresh token issued before the account was locked gets invalid_grant.
     * No job is run here: the grant itself must reject the inactive owner.
     */
    public function testRefreshTokenGrantRejectedWhenOwnerIsLocked(): void
    {
        [, $refresh_token] = $this->issueTokens();

        // sanity check: the refresh token works while the user is active.
        // The client rotates refresh tokens, so this voids $refresh_token: keep the new one, otherwise
        // the post-lock refresh would be rejected as a replay and not because the owner is locked.
        $response = $this->refresh($refresh_token);
        $this->assertResponseStatus(200);
        $refresh_token = json_decode($response->getContent())->refresh_token;
        $this->assertNotEmpty($refresh_token);

        // automatic lock: nothing is revoked, only the account is deactivated
        app(IUserService::class)->lockUser($this->user->getId());

        $response = $this->refresh($refresh_token);
        $this->assertResponseStatus(400);
        $content = json_decode($response->getContent());
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, $content->error);
        $this->assertStringContainsString('is not active', $content->error_description);
        // the error reaches the client and the logs: it must not echo the credential
        $this->assertStringNotContainsString($refresh_token, $content->error_description);
    }

    // -------------------------------------------------------------------------
    // No new tokens for a locked user
    // -------------------------------------------------------------------------

    /**
     * An authorization code issued before the lock cannot be exchanged once the account is locked.
     */
    public function testAuthorizationCodeIssuedBeforeLockIsRejected(): void
    {
        $code = $this->issueCode();

        app(IUserService::class)->lockUser($this->user->getId());

        $this->asClientOnly();
        $response = $this->exchangeCode($code);
        $this->assertResponseStatus(400);
        $content = json_decode($response->getContent());
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, $content->error);
        // the error reaches the client and the logs: it must not echo the authorization code
        $this->assertStringNotContainsString($code, $content->error_description);
    }

    /**
     * Runs the authorization endpoint of the hybrid flow (response_type "code id_token") for the current user
     * and returns the code of the redirect.
     */
    private function issueHybridCode(): string
    {
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);

        $response = $this->action("POST", "OAuth2\\OAuth2ProviderController@auth", [
            OAuth2Protocol::OAuth2Protocol_ClientId     => self::ClientId,
            OAuth2Protocol::OAuth2Protocol_RedirectUri  => 'https://www.test.com/oauth2',
            OAuth2Protocol::OAuth2Protocol_ResponseType => 'code id_token',
            OAuth2Protocol::OAuth2Protocol_Scope        => 'openid profile email',
            OAuth2Protocol::OAuth2Protocol_Nonce        => 'n-0S6_WzA2Mj',
        ], [], [], []);

        $url = $response->getTargetUrl();
        $out = [];
        parse_str(parse_url($url, PHP_URL_FRAGMENT) ?: (parse_url($url, PHP_URL_QUERY) ?? ''), $out);
        $this->assertNotEmpty($out['code'] ?? null, 'the hybrid flow returns a code, got ' . $url);
        return $out['code'];
    }

    /**
     * The exchange of a "code id_token" code issues an id_token and no access token, so it never reaches the
     * owner check of the access token: a code issued before the lock must not give an id_token either.
     */
    public function testHybridCodeIssuedBeforeLockGetsNoIdToken(): void
    {
        // control: the exchange of a hybrid code gives an id_token to an active user
        $this->asClientOnly();
        $this->be($this->user, 'web');
        $response = $this->exchangeCode($this->issueHybridCode());
        $this->assertResponseStatus(200);
        $this->assertNotEmpty(json_decode($response->getContent())->id_token ?? null);

        $this->be($this->user, 'web');
        $code = $this->issueHybridCode();

        app(IUserService::class)->lockUser($this->user->getId());

        $this->asClientOnly();
        $response = $this->exchangeCode($code);
        $this->assertResponseStatus(400);
        $content = json_decode($response->getContent());
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, $content->error);
        $this->assertObjectNotHasProperty('id_token', $content);
        $this->assertStringNotContainsString($code, $content->error_description);
    }

    /**
     * A web session opened before the lock does not get new authorization codes: the session is ended
     * and the request goes to the login.
     */
    public function testWebSessionOfLockedUserDoesNotGetNewAuthorizationCodes(): void
    {
        // sanity check: the session gets a code while the user is active
        $this->issueCode();

        app(IUserService::class)->lockUser($this->user->getId());

        $this->be($this->user, 'web');
        $response = $this->authorize();

        $query = [];
        parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY) ?? '', $query);
        $this->assertArrayNotHasKey('code', $query);
        $this->assertFalse($this->app['auth']->guard('web')->check());
    }

    /**
     * A user locked while an authorization request waits on the consent page gets the login page: ending the
     * session drops the pending request, so the login strategy must not be chosen from it.
     */
    public function testLoginPageAfterLockWithPendingAuthorizationRequest(): void
    {
        $response = $this->action("POST", "OAuth2\\OAuth2ProviderController@auth", [
            OAuth2Protocol::OAuth2Protocol_ClientId     => self::ClientId,
            OAuth2Protocol::OAuth2Protocol_RedirectUri  => 'https://www.test.com/oauth2',
            OAuth2Protocol::OAuth2Protocol_ResponseType => OAuth2Protocol::OAuth2Protocol_ResponseType_Code,
            OAuth2Protocol::OAuth2Protocol_Scope        => sprintf('%s/resource-server/read', $this->current_realm),
        ], [], [], []);
        // sanity check: the request is pending on the consent page
        $this->assertStringContainsString('/accounts/user/consent', $response->getTargetUrl());

        app(IUserService::class)->lockUser($this->user->getId());

        $this->be($this->user, 'web');
        $response = $this->call('GET', '/auth/login');

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertFalse($this->app['auth']->guard('web')->check());
    }

    // -------------------------------------------------------------------------
    // Lock revokes the tokens
    // -------------------------------------------------------------------------

    /**
     * After an administrative lock (DELETE /admin/api/v1/users/{id}/locked) the access tokens issued
     * before it introspect as invalid_token and the refresh token is rejected.
     */
    public function testAdministrativeLockRevokesUserTokens(): void
    {
        [$access_token, $refresh_token] = $this->issueTokens();

        $this->introspect($access_token);
        $this->assertResponseStatus(200);

        $this->be($this->user, 'web');
        $this->delete(sprintf('/admin/api/v1/users/%s/locked', $this->user->getId()))
            ->assertResponseStatus(201);

        $this->runRevokeJob();

        $response = $this->introspect($access_token);
        $this->assertResponseStatus(400);
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidToken, json_decode($response->getContent())->error);

        $response = $this->refresh($refresh_token);
        $this->assertResponseStatus(400);
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, json_decode($response->getContent())->error);
    }

    /**
     * Unchecking "Active" on the edit user page (PUT /admin/api/v1/users/{id}) is an administrative lock too:
     * the access tokens issued before it introspect as invalid_token.
     */
    public function testDeactivatingFromTheEditUserPageRevokesUserTokens(): void
    {
        [$access_token] = $this->issueTokens();

        $this->freshRequestContext();
        $this->put(sprintf('/admin/api/v1/users/%s', $this->user->getId()), ['active' => 0])
            ->assertResponseStatus(201);

        $this->runRevokeJob();

        $response = $this->introspect($access_token);
        $this->assertResponseStatus(400);
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidToken, json_decode($response->getContent())->error);
    }

    /**
     * A new password and unchecking Active in the same save: a failure queuing the password email does not
     * skip the revocation, the deactivation is already committed.
     */
    public function testDeactivationSchedulesRevocationWhenThePasswordEmailCannotBeQueued(): void
    {
        Mail::shouldReceive('queue')->andThrow(new \RuntimeException('the mail cannot be queued'));

        // every seeded user is a super admin, and the password of an admin cannot be set without its
        // current one: take the groups away from the user to edit
        $target = EntityManager::getRepository(User::class)->findOneBy(['email' => 'mkiss@tipit.net']);
        foreach ($target->getGroups()->toArray() as $group) {
            $target->removeFromGroup($group);
        }
        EntityManager::flush();
        $target_id = $target->getId();

        $password = '1qaz2wsx!QAZ@WSX';
        $this->call('PUT', sprintf('/admin/api/v1/users/%s', $target_id), [
            'active'                => 0,
            'password'              => $password,
            'password_confirmation' => $password,
        ]);

        // the email failure reaches the caller
        $this->assertResponseStatus(500);
        EntityManager::clear();
        $this->assertFalse(EntityManager::getRepository(User::class)->find($target_id)->isActive());
        Queue::assertPushed(RevokeUserGrantsOnUserLocked::class);
    }

    /**
     * Saving the edit user page with the user still active does not touch the tokens.
     */
    public function testUpdatingAnActiveUserDoesNotScheduleTokensRevocation(): void
    {
        $this->put(sprintf('/admin/api/v1/users/%s', $this->user->getId()), ['active' => 1, 'first_name' => 'Sebastian'])
            ->assertResponseStatus(201);

        Queue::assertNotPushed(RevokeUserGrantsOnUserLocked::class);
    }

    /**
     * The lock caused by failed login attempts does not revoke the tokens the user already holds: they stay
     * valid until they expire. It does not let the user get new ones: the refresh token grant rejects the
     * now inactive owner. Driven through LockUserCounterMeasure (the real path of the automatic lock), so
     * this fails if the counter measure starts revoking.
     */
    public function testAutomaticLockDoesNotScheduleTokensRevocation(): void
    {
        [$access_token, $refresh_token] = $this->issueTokens();

        $max_attempts = intval(app(UtilsServiceCatalog::ServerConfigurationService)->getConfigValue('MaxFailed.Login.Attempts'));
        $this->assertGreaterThan(0, $max_attempts);

        $this->user->setLoginFailedAttempt(0);
        EntityManager::flush();

        // the failed attempts below the threshold only count: the user is still active
        $counter_measure = app(LockUserCounterMeasure::class);
        for ($i = 0; $i < $max_attempts - 1; $i++)
            $counter_measure->trigger(['user_id' => $this->user->getId()]);

        EntityManager::refresh($this->user);
        $this->assertTrue($this->user->isActive());

        // the failed attempt that reaches the threshold locks the user
        $counter_measure->trigger(['user_id' => $this->user->getId()]);

        EntityManager::refresh($this->user);
        $this->assertFalse($this->user->isActive());

        Queue::assertNotPushed(RevokeUserGrantsOnUserLocked::class);

        // the access token issued before the lock is still valid
        $this->freshRequestContext();
        $this->introspect($access_token);
        $this->assertResponseStatus(200);

        // but no new token can be minted from the refresh token
        $response = $this->refresh($refresh_token);
        $this->assertResponseStatus(400);
        $content = json_decode($response->getContent());
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, $content->error);
        $this->assertStringContainsString('is not active', $content->error_description);
    }

    /**
     * The automatic lock runs inside the transaction of its caller (CheckPointService::trackException): a
     * cache that refuses the logout cutoff must not roll back the lock nor the count of the failed attempt.
     */
    public function testAutomaticLockIsKeptWhenTheLogoutCutoffFails(): void
    {
        $max_attempts = intval(app(UtilsServiceCatalog::ServerConfigurationService)->getConfigValue('MaxFailed.Login.Attempts'));
        $this->user->setLoginFailedAttempt($max_attempts - 1);
        EntityManager::flush();
        $this->breakTheLogoutCutoff();

        app(ITransactionService::class)->transaction(function () {
            app(LockUserCounterMeasure::class)->trigger(['user_id' => $this->user->getId()]);
        });

        $row = DB::table('users')->where('id', $this->user->getId())->first(['active', 'login_failed_attempt']);
        $this->assertEquals(0, $row->active);
        $this->assertEquals($max_attempts, $row->login_failed_attempt);
    }

    public function testAdministrativeLockSchedulesTokensRevocation(): void
    {
        app(IUserService::class)->lockUserAndRevokeTokens($this->user->getId());

        Queue::assertPushed(RevokeUserGrantsOnUserLocked::class);
    }

    /**
     * @return User a user other than the signed in server admin
     */
    private function otherUser(): User
    {
        foreach (EntityManager::getRepository(User::class)->findAll() as $user) {
            if ($user->getId() != $this->user->getId())
                return $user;
        }
        $this->fail('the seeder must provide another user');
    }

    /**
     * The audit event of a revocation asked by an administrator says who acted (auth.user.id, as every
     * audit event of AuditLogOtlpStrategy) and who was affected (audit.entity_id).
     */
    public function testAdminRevocationAuditsTheAdminAsTheActor(): void
    {
        Config::set('opentelemetry.enabled', true);
        $target = $this->otherUser();

        $service = Mockery::mock(ITokenService::class);
        $service->shouldReceive('revokeUsersToken')->once();
        (new RevokeUserGrantsOnAdminRequest($target, $this->user))->handle($service);

        Queue::assertPushed(EmitAuditLogJob::class, function (EmitAuditLogJob $emitted) use ($target) {
            return $emitted->logMessage === 'audit.security.tokens_revoked'
                && $emitted->auditData['auth.user.id']    === $this->user->getId()
                && $emitted->auditData['audit.entity_id'] === (string)$target->getId();
        });
    }

    /**
     * Same for the revocation queued by the administrative lock of another user.
     */
    public function testAdministrativeLockAuditsTheAdminAsTheActor(): void
    {
        Config::set('opentelemetry.enabled', true);
        $target = $this->otherUser();

        app(IUserService::class)->lockUserAndRevokeTokens($target->getId());

        $service = Mockery::mock(ITokenService::class);
        $service->shouldReceive('revokeUsersToken')->once();
        Queue::pushed(RevokeUserGrantsOnUserLocked::class)->first()->handle($service);

        Queue::assertPushed(EmitAuditLogJob::class, function (EmitAuditLogJob $emitted) use ($target) {
            return $emitted->auditData['auth.user.id']    === $this->user->getId()
                && $emitted->auditData['audit.entity_id'] === (string)$target->getId();
        });
    }

    /**
     * A revocation that runs after the account was unlocked (a delayed job, or a retry) revokes what the
     * user held when it was locked, not the tokens it got since.
     */
    public function testRevocationQueuedByALockDoesNotRevokeTheTokensIssuedAfterTheUnlock(): void
    {
        [$locked_access_token] = $this->issueTokens();

        $user_service = app(IUserService::class);
        $user_service->lockUserAndRevokeTokens($this->user->getId());
        $job = Queue::pushed(RevokeUserGrantsOnUserLocked::class)->first();

        // created_at has a resolution of one second: the new tokens are born in a later one
        sleep(1);
        $user_service->unlockUser($this->user->getId());
        $this->app['auth']->guard('web')->logout();
        $this->signIn();
        // (an access token is enough: the consent given the first time is remembered, and with it
        // no refresh token is issued again)
        $response = $this->exchangeCode($this->issueCode());
        $this->assertResponseStatus(200);
        $new_access_token = json_decode($response->getContent())->access_token;
        $this->assertNotEmpty($new_access_token);

        // the worker runs the job now
        $this->freshRequestContext();
        $job->handle(app(ITokenService::class));

        $this->introspect($locked_access_token);
        $this->assertResponseStatus(400);
        $this->introspect($new_access_token);
        $this->assertResponseStatus(200);
    }

    /**
     * created_at holds UTC but is read in the timezone of the application: west of UTC the tokens of before
     * the lock must not pass for newer than its cutoff.
     */
    public function testRevocationOfALockReachesTheTokensWithAnApplicationTimezoneWestOfUtc(): void
    {
        $this->issueTokens();

        app(IUserService::class)->lockUserAndRevokeTokens($this->user->getId());

        $timezone = date_default_timezone_get();
        date_default_timezone_set('America/Chicago');
        try {
            $this->runRevokeJob();
        } finally {
            date_default_timezone_set($timezone);
        }

        // the rows, not the introspection: it rejects the tokens of a locked owner whether they were revoked or not
        $user_id = $this->user->getId();
        $this->assertEquals(0, DB::table('oauth2_access_token')->where('user_id', $user_id)->count(), 'access tokens');
        $this->assertEquals(0, DB::table('oauth2_refresh_token')->where('user_id', $user_id)->where('void', 0)->count(), 'refresh tokens');
    }

    /**
     * If the queue does not take the job (the broker is down) after the lock committed, the revocation runs
     * in the request instead of being lost: the account is not left inactive with its tokens in place.
     */
    public function testRevocationRunsInTheRequestWhenTheQueueRejectsTheJob(): void
    {
        [$access_token] = $this->issueTokens();

        Queue::swap(new class($this->app) extends QueueFake {
            public function push($job, $data = '', $queue = null)
            {
                if ($job instanceof RevokeUserGrantsOnUserLocked)
                    throw new \RuntimeException('the broker is down');
                return parent::push($job, $data, $queue);
            }
        });

        $this->freshRequestContext();
        app(IUserService::class)->lockUserAndRevokeTokens($this->user->getId());

        $this->introspect($access_token);
        $this->assertResponseStatus(400);
    }

    // -------------------------------------------------------------------------
    // The instants of the lock live in the user: nothing depends on the revocation job having run
    // -------------------------------------------------------------------------

    private function lockColumns(): object
    {
        return DB::table('users')->where('id', $this->user->getId())
            ->first(['sessions_invalid_before', 'tokens_revoked_before']);
    }

    /**
     * A refresh token of before the lock cannot be redeemed after the unlock, even if the revocation job did
     * not run yet: what the refresh would issue is newer than the cutoff of the job, so the job would leave it.
     */
    public function testRefreshTokenOfBeforeALockCannotBeRedeemedAfterTheUnlockWhileTheJobIsHeld(): void
    {
        [, $refresh_token] = $this->issueTokens();

        $user_service = app(IUserService::class);
        $user_service->lockUserAndRevokeTokens($this->user->getId());
        Queue::assertPushed(RevokeUserGrantsOnUserLocked::class);   // pushed, not run
        $user_service->unlockUser($this->user->getId());

        $response = $this->refresh($refresh_token);
        $this->assertResponseStatus(400);
        $content = json_decode($response->getContent());
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, $content->error);
        $this->assertStringContainsString('lock', $content->error_description);
        $this->assertStringNotContainsString($refresh_token, $content->error_description);
    }

    /**
     * The same for an authorization code of before the lock.
     */
    public function testAuthorizationCodeOfBeforeALockCannotBeExchangedAfterTheUnlockWhileTheJobIsHeld(): void
    {
        $code = $this->issueCode();

        $user_service = app(IUserService::class);
        $user_service->lockUserAndRevokeTokens($this->user->getId());
        $user_service->unlockUser($this->user->getId());

        $this->asClientOnly();
        $response = $this->exchangeCode($code);
        $this->assertResponseStatus(400);
        $content = json_decode($response->getContent());
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, $content->error);
        $this->assertStringNotContainsString($code, $content->error_description);
    }

    /**
     * Lets an admin lock and unlock the user in the middle of a code exchange: after the grant checked the code
     * against the lock, and before anything is issued. Call it before the first request (the controller keeps
     * the services it was built with) and run the returned closure right before the exchange.
     * @return \Closure
     */
    private function lockAndUnlockInTheMiddleOfAnExchange(): \Closure
    {
        $real = app(OAuth2ServiceCatalog::PrincipalService);
        $armed = false;
        $principal_service = Mockery::mock(IPrincipalService::class);
        foreach (['get', 'save', 'registerRecalled', 'clear'] as $method)
            $principal_service->shouldReceive($method)->andReturnUsing(fn(...$args) => $real->$method(...$args));
        $principal_service->shouldReceive('register')->andReturnUsing(function ($user_id, $auth_time) use ($real, &$armed) {
            if ($armed) {
                $armed = false;
                $user_service = app(IUserService::class);
                $user_service->lockUserAndRevokeTokens($this->user->getId());
                $user_service->unlockUser($this->user->getId());
            }
            return $real->register($user_id, $auth_time);
        });
        app()->instance(OAuth2ServiceCatalog::PrincipalService, $principal_service);

        return function () use (&$armed) {
            $armed = true;
        };
    }

    /**
     * The grant checks the code without a lock on the owner: the issuance has to check it again under the row
     * lock, or a lock and unlock in between would give tokens that the revocation job does not reach.
     */
    public function testAuthorizationCodeIsCheckedAgainUnderTheOwnerLockWhenTokensAreIssued(): void
    {
        $lockInTheMiddle = $this->lockAndUnlockInTheMiddleOfAnExchange();
        $code = $this->issueCode();
        $this->asClientOnly();
        $lockInTheMiddle();

        $response = $this->exchangeCode($code);

        $this->assertResponseStatus(400);
        $content = json_decode($response->getContent());
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, $content->error);
        $this->assertStringContainsString('lock', $content->error_description);
        $this->assertStringNotContainsString($code, $content->error_description);
    }

    /**
     * The same for the exchange that issues an id_token and no access token.
     */
    public function testHybridCodeIsCheckedAgainUnderTheOwnerLockWhenTheIdTokenIsIssued(): void
    {
        $lockInTheMiddle = $this->lockAndUnlockInTheMiddleOfAnExchange();
        $this->be($this->user, 'web');
        $code = $this->issueHybridCode();
        $this->asClientOnly();
        $lockInTheMiddle();

        $response = $this->exchangeCode($code);

        $this->assertResponseStatus(400);
        $content = json_decode($response->getContent());
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, $content->error);
        $this->assertObjectNotHasProperty('id_token', $content);
    }

    /**
     * The automatic lock (failed sign ins) ends the sessions but revokes nothing: the tokens of the user
     * work again after the unlock.
     */
    public function testRefreshTokenOfBeforeAnAutomaticLockWorksAfterTheUnlock(): void
    {
        [, $refresh_token] = $this->issueTokens();

        $user_service = app(IUserService::class);
        $user_service->lockUser($this->user->getId());
        $user_service->unlockUser($this->user->getId());

        $this->refresh($refresh_token);
        $this->assertResponseStatus(200);
    }

    /**
     * Both instants are written in the lock (and the cutoff of the job is the same instant), the automatic
     * lock writes only the one of the sessions, and a later lock never moves them back.
     */
    public function testTheLockWritesItsInstantsInTheUser(): void
    {
        $this->assertNull($this->lockColumns()->sessions_invalid_before);
        $this->assertNull($this->lockColumns()->tokens_revoked_before);

        $user_service = app(IUserService::class);
        $user_service->lockUser($this->user->getId());
        $after_automatic = $this->lockColumns();
        $this->assertNotNull($after_automatic->sessions_invalid_before);
        $this->assertNull($after_automatic->tokens_revoked_before, 'the automatic lock revokes nothing');

        $user_service->unlockUser($this->user->getId());
        $this->freshRequestContext();
        $user_service->lockUserAndRevokeTokens($this->user->getId());
        $after_admin = $this->lockColumns();
        $this->assertGreaterThanOrEqual(intval($after_automatic->sessions_invalid_before), intval($after_admin->sessions_invalid_before));
        $this->assertNotNull($after_admin->tokens_revoked_before);

        // the job (the queued one, a retry and the synchronous fallback alike) cuts off at that instant
        $job = Queue::pushed(RevokeUserGrantsOnUserLocked::class)->first();
        $cutoff = (new \ReflectionProperty($job, 'issued_before'))->getValue($job);
        $this->assertSame
        (
            intval($after_admin->tokens_revoked_before),
            intval($cutoff->format('U')) * 1000000 + intval($cutoff->format('u'))
        );
    }

    /**
     * The instants are in the database: a flush of the cache (an eviction, a restart without persistence)
     * does not bring the session of before the lock back.
     */
    public function testSessionOfBeforeALockStaysEndedAfterTheCacheIsFlushed(): void
    {
        $this->signIn();

        $user_service = app(IUserService::class);
        $user_service->lockUser($this->user->getId());
        $user_service->unlockUser($this->user->getId());

        Redis::connection()->flushall();
        Cache::flush();

        $this->get('/accounts/user/profile');
        $this->assertRedirectedToAction('UserController@getLogin');
        $this->assertFalse($this->app['auth']->guard('web')->check());
    }

    // -------------------------------------------------------------------------
    // The web session of a locked user ends
    // -------------------------------------------------------------------------

    /**
     * A server admin locked while it had a live session cannot use the admin API anymore
     * (for instance, to unlock itself): the session is ended and the request goes to the login.
     */
    public function testLockedServerAdminSessionCannotUseTheAdminApi(): void
    {
        $this->assertTrue($this->user->isOpenIdServerAdmin());
        app(IUserService::class)->lockUser($this->user->getId());

        $this->be($this->user, 'web');
        $this->put(sprintf('/admin/api/v1/users/%s/locked', $this->user->getId()));

        $this->assertRedirectedToAction('UserController@getLogin');
        $this->assertFalse($this->app['auth']->guard('web')->check());
        EntityManager::refresh($this->user);
        $this->assertFalse($this->user->isActive());
    }

    /**
     * The pages that require a session (profile, consent, admin) send a locked user to the login.
     */
    public function testLockedUserSessionIsSentToTheLogin(): void
    {
        app(IUserService::class)->lockUser($this->user->getId());

        $this->be($this->user, 'web');
        $this->get('/accounts/user/profile');

        $this->assertRedirectedToAction('UserController@getLogin');
        $this->assertFalse($this->app['auth']->guard('web')->check());
    }

    /**
     * Makes the write of the logout cutoff (the part kept in the cache) fail, as it does when the cache is down.
     */
    private function breakTheLogoutCutoff(): void
    {
        $cache = Mockery::mock(ICacheService::class)->shouldIgnoreMissing();
        $cache->shouldReceive('setSingleValue')->andThrow(new \RuntimeException('the cache is down'));

        $service = app(IUserService::class);
        $property = new \ReflectionProperty(get_class($service), 'cache_service');
        $property->setValue($service, $cache);
    }

    /**
     * The lock is committed when the cutoff is written: a failure of the write must not keep the revocation of
     * the tokens from being queued (the account would stay inactive with its tokens in place), and it is not
     * swallowed either: the caller sees it.
     */
    public function testAdministrativeLockRevokesTheTokensEvenIfTheLogoutCutoffFails(): void
    {
        $this->breakTheLogoutCutoff();

        try {
            app(IUserService::class)->lockUserAndRevokeTokens($this->user->getId());
            $this->fail('the failure of the cache must reach the caller');
        } catch (\RuntimeException $ex) {
            $this->assertEquals('the cache is down', $ex->getMessage());
        }

        $this->assertEquals(0, DB::table('users')->where('id', $this->user->getId())->value('active'));
        Queue::assertPushed(RevokeUserGrantsOnUserLocked::class);
    }

    /**
     * The same for unchecking Active on the edit user page.
     */
    public function testDeactivatingFromTheEditUserPageRevokesTheTokensEvenIfTheLogoutCutoffFails(): void
    {
        $this->breakTheLogoutCutoff();
        $this->freshRequestContext();

        try {
            app(IUserService::class)->update($this->user->getId(), ['active' => 0]);
            $this->fail('the failure of the cache must reach the caller');
        } catch (\RuntimeException $ex) {
            $this->assertEquals('the cache is down', $ex->getMessage());
        }

        $this->assertEquals(0, DB::table('users')->where('id', $this->user->getId())->value('active'));
        Queue::assertPushed(RevokeUserGrantsOnUserLocked::class);
    }

    /**
     * A retry of the same save sees no change of email, so what follows it cannot be left for a retry.
     */
    public function testAFailedLogoutCutoffDoesNotSkipTheOtherEffectsOfTheUpdate(): void
    {
        $this->breakTheLogoutCutoff();
        $this->freshRequestContext();
        Event::fake([UserEmailUpdated::class]);

        try {
            app(IUserService::class)->update($this->user->getId(), ['active' => 0, 'email' => 'new.email@test.com']);
            $this->fail('the failure of the cache must reach the caller');
        } catch (\RuntimeException $ex) {
            $this->assertEquals('the cache is down', $ex->getMessage());
        }

        Event::assertDispatched(UserEmailUpdated::class);
    }

    /**
     * Signs the user in the way the application does (the Login event stamps the session).
     */
    private function signIn(): void
    {
        $this->app['auth']->guard('web')->login($this->user);
    }

    /**
     * A session opened before the lock stays ended if the account is unlocked before its next request: the
     * unlock does not bring it back, the user has to sign in again.
     */
    public function testSessionOpenedBeforeALockStaysEndedAfterTheUnlock(): void
    {
        $this->signIn();

        $user_service = app(IUserService::class);
        $user_service->lockUser($this->user->getId());
        $user_service->unlockUser($this->user->getId());
        $this->assertTrue(app(IUserRepository::class)->getById($this->user->getId())->isActive());

        $this->get('/accounts/user/profile');

        $this->assertRedirectedToAction('UserController@getLogin');
        $this->assertFalse($this->app['auth']->guard('web')->check());
    }

    /**
     * The same on the protocol endpoints that do not go through the auth middleware (OAuth2 authorization):
     * the pre-lock session does not get a code after the unlock.
     */
    public function testSessionOpenedBeforeALockGetsNoAuthorizationCodeAfterTheUnlock(): void
    {
        $this->signIn();

        $user_service = app(IUserService::class);
        $user_service->lockUser($this->user->getId());
        $user_service->unlockUser($this->user->getId());

        $response = $this->authorize();

        $query = [];
        parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY) ?? '', $query);
        $this->assertArrayNotHasKey('code', $query);
        $this->assertFalse($this->app['auth']->guard('web')->check());
    }

    /**
     * Deactivating from the edit user page and activating again does the same.
     */
    public function testSessionOpenedBeforeADeactivationStaysEndedAfterReactivating(): void
    {
        $this->signIn();

        $this->freshRequestContext();
        $this->put(sprintf('/admin/api/v1/users/%s', $this->user->getId()), ['active' => 0])
            ->assertResponseStatus(201);
        DB::table('users')->where('id', $this->user->getId())->update(['active' => 1]);
        EntityManager::refresh($this->user);

        $this->get('/accounts/user/profile');

        $this->assertRedirectedToAction('UserController@getLogin');
        $this->assertFalse($this->app['auth']->guard('web')->check());
    }

    /**
     * Another device signs in with remember me after the unlock, then the session of before the lock shows up:
     * ending it must not rotate the remember me token, which would sign the new device out too.
     */
    private function assertEndingTheStaleSessionKeepsTheRememberMeTokenOfAnotherDevice(callable $request): void
    {
        $this->signIn();

        $user_service = app(IUserService::class);
        $user_service->lockUser($this->user->getId());
        $user_service->unlockUser($this->user->getId());

        // the remember me token another browser got when it signed in after the unlock
        $this->user->setRememberToken('remember-token-of-the-other-browser');
        EntityManager::flush();
        $this->assertEquals('remember-token-of-the-other-browser', DB::table('users')->where('id', $this->user->getId())->value('remember_token'));

        // the session of before the lock is presented
        $request();

        $this->assertFalse($this->app['auth']->guard('web')->check(), 'the stale session must be over');
        $this->assertEquals
        (
            'remember-token-of-the-other-browser',
            DB::table('users')->where('id', $this->user->getId())->value('remember_token'),
            'ending the stale session must not rotate the remember me token of the other devices'
        );
    }

    public function testEndingAStaleSessionInTheAuthMiddlewareKeepsTheRememberMeOfOtherDevices(): void
    {
        $this->assertEndingTheStaleSessionKeepsTheRememberMeTokenOfAnotherDevice(function () {
            $this->get('/accounts/user/profile');
            $this->assertRedirectedToAction('UserController@getLogin');
        });
    }

    public function testEndingAStaleSessionOnTheAuthorizationEndpointKeepsTheRememberMeOfOtherDevices(): void
    {
        $this->assertEndingTheStaleSessionKeepsTheRememberMeTokenOfAnotherDevice(function () {
            $this->authorize();
        });
    }

    /**
     * Control: a session opened after the unlock is a new sign in and works.
     */
    public function testSessionOpenedAfterTheUnlockReachesTheProfile(): void
    {
        $this->signIn();

        $user_service = app(IUserService::class);
        $user_service->lockUser($this->user->getId());
        $user_service->unlockUser($this->user->getId());

        $this->app['auth']->guard('web')->logout();
        $this->signIn();
        $this->get('/accounts/user/profile');

        $this->assertResponseOk();
        $this->assertTrue($this->app['auth']->guard('web')->check());
    }

    /**
     * Signs the user in with "remember me", the way the sign in page does, and leaves only the cookie: the
     * session expires.
     * @return array [name of the cookie, its value as the browser sends it]
     */
    private function rememberMeCookieAndDropTheSession(): array
    {
        app(IAuthService::class)->loginUser($this->user, true);
        $name = Auth::guard('web')->getRecallerName();
        $value = null;
        foreach (Cookie::getQueuedCookies() as $cookie)
            if ($cookie->getName() === $name) $value = $cookie->getValue();
        $this->assertNotEmpty($value, 'precondition: the remember me cookie is set');
        $this->assertNotEmpty($this->user->getRememberToken(), 'precondition: the user has a remember me token');

        // the session expires: a new, empty one, only the cookie is left
        Session::save();
        Session::setId(Str::random(40));
        Session::start();
        Session::flush();
        Auth::forgetGuards();

        return [$name, encrypt(CookieValuePrefix::create($name, app('encrypter')->getKey()) . $value, false)];
    }

    private function getProfileWithOnlyTheCookie(string $name, string $value)
    {
        return $this->call('GET', '/accounts/user/profile', [], [$name => $value]);
    }

    /**
     * Control of the tests below: the cookie they build does sign the user in when nothing locked the account.
     */
    public function testRememberMeCookieSignsTheUserIn(): void
    {
        [$name, $value] = $this->rememberMeCookieAndDropTheSession();

        $this->getProfileWithOnlyTheCookie($name, $value);

        $this->assertResponseOk();
        $this->assertTrue(Auth::viaRemember());
    }

    /**
     * A remember me cookie issued before a lock does not sign the user in after the unlock, even if the
     * session was dropped and the cookie was never presented while the account was locked.
     */
    public function testRememberMeCookieFromBeforeALockDoesNotSignInAfterTheUnlock(): void
    {
        [$name, $value] = $this->rememberMeCookieAndDropTheSession();

        $user_service = app(IUserService::class);
        $user_service->lockUser($this->user->getId());
        $user_service->unlockUser($this->user->getId());
        $this->assertTrue(app(IUserRepository::class)->getById($this->user->getId())->isActive());

        $this->getProfileWithOnlyTheCookie($name, $value);

        $this->assertRedirectedToAction('UserController@getLogin');
        $this->assertFalse(Auth::viaRemember());
        $this->assertFalse(Auth::guard('web')->check());
    }

    /**
     * The three ways of deactivating a user void its remember me token: the administrative lock, the
     * automatic one (lockUser, which revokes no tokens) and unchecking Active on the edit user page.
     */
    public function testEveryDeactivationVoidsTheRememberMeToken(): void
    {
        $user_service = app(IUserService::class);
        $user_id = $this->user->getId();

        foreach (['administrative lock' => fn() => $user_service->lockUserAndRevokeTokens($user_id),
                  'automatic lock'      => fn() => $user_service->lockUser($user_id),
                  'unchecking Active'   => function () use ($user_id) {
                      $this->freshRequestContext();
                      $this->put(sprintf('/admin/api/v1/users/%s', $user_id), ['active' => 0])->assertResponseStatus(201);
                  }] as $way => $deactivate) {
            $this->user->setRememberToken('a-remember-token');
            EntityManager::flush();
            $this->assertNotEmpty(DB::table('users')->where('id', $user_id)->value('remember_token'), "precondition for $way");

            $deactivate();

            $this->assertEmpty(DB::table('users')->where('id', $user_id)->value('remember_token'), "$way must void the remember me token");

            // unlocked, and signed in again: the session of before the lock is over
            DB::table('users')->where('id', $user_id)->update(['active' => 1]);
            EntityManager::refresh($this->user);
            $this->signIn();
        }
    }

    private function runBackfill(): void
    {
        $connection = EntityManager::getConnection();
        $migration = new Version20261222120001($connection, new NullLogger());
        $migration->up($connection->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
        EntityManager::refresh($this->user);
    }

    /**
     * Leaves the user as a lock of before the lock columns did: inactive, with its remember me token and no
     * instant of the lock. Then runs the backfill of the migration that adds the columns.
     */
    private function lockAsBeforeTheColumnsAndBackfill(): void
    {
        DB::table('users')->where('id', $this->user->getId())->update(['active' => 0]);

        $this->runBackfill();
    }

    public function testRememberMeCookieOfAnAccountLockedBeforeTheMigrationDoesNotSignInAfterTheUnlock(): void
    {
        [$name, $value] = $this->rememberMeCookieAndDropTheSession();

        $this->lockAsBeforeTheColumnsAndBackfill();
        app(IUserService::class)->unlockUser($this->user->getId());

        $this->getProfileWithOnlyTheCookie($name, $value);

        $this->assertRedirectedToAction('UserController@getLogin');
        $this->assertFalse(Auth::guard('web')->check());
    }

    public function testSessionOfAnAccountLockedBeforeTheMigrationStaysEndedAfterTheUnlock(): void
    {
        $this->signIn();

        $this->lockAsBeforeTheColumnsAndBackfill();
        app(IUserService::class)->unlockUser($this->user->getId());

        $this->get('/accounts/user/profile');

        $this->assertRedirectedToAction('UserController@getLogin');
        $this->assertFalse($this->app['auth']->guard('web')->check());
    }

    /**
     * The backfill leaves the active accounts alone.
     */
    public function testTheBackfillOfTheMigrationKeepsTheActiveAccountsSignedIn(): void
    {
        [$name, $value] = $this->rememberMeCookieAndDropTheSession();

        $this->runBackfill();

        $this->assertNull($this->user->getSessionsInvalidBefore());
        $this->getProfileWithOnlyTheCookie($name, $value);
        $this->assertResponseOk();
        $this->assertTrue(Auth::viaRemember());
    }

    /**
     * After the unlock the user signs in again, with and without remember me.
     */
    public function testSigningInAfterTheUnlockWorksWithAndWithoutRememberMe(): void
    {
        $user_service = app(IUserService::class);
        $user_service->lockUser($this->user->getId());
        $user_service->unlockUser($this->user->getId());

        // without remember me
        $this->app['auth']->guard('web')->logout();
        app(IAuthService::class)->loginUser($this->user, false);
        $this->get('/accounts/user/profile');
        $this->assertResponseOk();

        // with remember me: a new token, and a cookie that works
        $this->app['auth']->guard('web')->logout();
        [$name, $value] = $this->rememberMeCookieAndDropTheSession();
        $this->getProfileWithOnlyTheCookie($name, $value);
        $this->assertResponseOk();
        $this->assertTrue(Auth::viaRemember());
    }

    /**
     * An active user keeps its session.
     */
    public function testActiveUserSessionReachesTheProfile(): void
    {
        $this->get('/accounts/user/profile');

        $this->assertResponseOk();
        $this->assertTrue($this->app['auth']->guard('web')->check());
    }

    /**
     * Runs an OpenID 2.0 authentication request for a realm the user trusts forever.
     * @param string $mode checkid_immediate or checkid_setup
     */
    private function openId2Authentication(string $mode)
    {
        $site = new OpenIdTrustedSite;
        $site->setRealm('https://www.test.com/');
        $site->setPolicy(IAuthService::AuthorizationResponse_AllowForever);
        $site->setData(json_encode([]));
        $this->user->addTrustedSite($site);
        EntityManager::flush();

        return $this->action("POST", "OpenId\OpenIdProviderController@endpoint", [
            OpenIdProtocol::param(OpenIdProtocol::OpenIDProtocol_NS)        => OpenIdProtocol::OpenID2MessageType,
            OpenIdProtocol::param(OpenIdProtocol::OpenIDProtocol_Mode)      => $mode,
            OpenIdProtocol::param(OpenIdProtocol::OpenIDProtocol_Realm)     => 'https://www.test.com/',
            OpenIdProtocol::param(OpenIdProtocol::OpenIDProtocol_ReturnTo)  => 'https://www.test.com/oauth2',
            OpenIdProtocol::param(OpenIdProtocol::OpenIDProtocol_Identity)  => 'http://specs.openid.net/auth/2.0/identifier_select',
            OpenIdProtocol::param(OpenIdProtocol::OpenIDProtocol_ClaimedId) => 'http://specs.openid.net/auth/2.0/identifier_select',
        ]);
    }

    /**
     * @return string|null the openid.mode of the response sent back to the relying party
     */
    private function openId2ResponseMode($response): ?string
    {
        $query = [];
        parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY) ?? '', $query);
        // parse_str turns the dots of openid.mode into underscores
        return $query['openid_mode'] ?? null;
    }

    /**
     * OpenID 2.0 (checkid_immediate) answers setup_needed to the session of a locked user, even for a
     * realm the user trusts forever, and ends the session.
     */
    public function testOpenId2ImmediateModeDoesNotAssertALockedUser(): void
    {
        app(IUserService::class)->lockUser($this->user->getId());
        $this->be($this->user, 'web');

        $response = $this->openId2Authentication(OpenIdProtocol::ImmediateMode);

        $this->assertEquals(OpenIdProtocol::SetupNeededMode, $this->openId2ResponseMode($response));
        $this->assertFalse($this->app['auth']->guard('web')->check());
    }

    /**
     * OpenID 2.0 (checkid_setup) sends the session of a locked user to the login instead of asserting it.
     */
    public function testOpenId2SetupModeDoesNotAssertALockedUser(): void
    {
        app(IUserService::class)->lockUser($this->user->getId());
        $this->be($this->user, 'web');

        $response = $this->openId2Authentication(OpenIdProtocol::SetupMode);

        $this->assertNotEquals(OpenIdProtocol::IdMode, $this->openId2ResponseMode($response));
        $this->assertStringNotContainsString('www.test.com', $response->getTargetUrl());
        $this->assertFalse($this->app['auth']->guard('web')->check());
    }

    /**
     * Control: the same request asserts an active user.
     */
    public function testOpenId2ImmediateModeAssertsAnActiveUser(): void
    {
        $response = $this->openId2Authentication(OpenIdProtocol::ImmediateMode);

        $this->assertEquals(OpenIdProtocol::IdMode, $this->openId2ResponseMode($response));
    }

    // -------------------------------------------------------------------------
    // Revoke every token of a user
    // -------------------------------------------------------------------------

    /**
     * A server admin revokes every token of a user with one API call.
     */
    public function testServerAdminRevokesAllTokensOfAUser(): void
    {
        [$access_token, $refresh_token] = $this->issueTokens();

        $this->freshRequestContext();
        $this->delete(sprintf('/admin/api/v1/users/%s/tokens', $this->user->getId()))
            ->assertResponseStatus(204);

        $response = $this->introspect($access_token);
        $this->assertResponseStatus(400);
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidToken, json_decode($response->getContent())->error);

        $this->refresh($refresh_token);
        $this->assertResponseStatus(400);

        // revoked in the request, not queued, and audited like the other revocations (RevokeUserGrants)
        Queue::assertNotPushed(RevokeUserGrantsOnAdminRequest::class);
        Queue::assertPushed(AddUserAction::class, function (AddUserAction $job) {
            $action = new \ReflectionProperty(AddUserAction::class, 'action');
            return str_contains($action->getValue($job), 'due to admin request by user');
        });
    }

    public function testRevokeAllTokensOfUnknownUserReturns404(): void
    {
        $this->be($this->user, 'web');
        $this->delete('/admin/api/v1/users/99999999/tokens')
            ->assertResponseStatus(404);
    }

    public function testNonAdminCannotRevokeAllTokensOfAUser(): void
    {
        [$access_token] = $this->issueTokens();

        // every seeded user is a super admin: take the groups away (in memory) from one of them
        $non_admin = EntityManager::getRepository(User::class)->findOneBy(['email' => 'mkiss@tipit.net']);
        foreach ($non_admin->getGroups()->toArray() as $group) {
            $non_admin->removeFromGroup($group);
        }
        $this->assertFalse($non_admin->isOpenIdServerAdmin());
        $this->be($non_admin, 'web');

        // the server admin middleware answers with an error payload and does not reach the controller
        $this->delete(sprintf('/admin/api/v1/users/%s/tokens', $this->user->getId()))
            ->seeJson(['error' => 'you are not allowed to perform this operation']);

        // the tokens of the user are untouched
        $this->introspect($access_token);
        $this->assertResponseStatus(200);
    }

    public static function locksThatRaceASignIn(): array
    {
        return ['locked and unlocked' => [1], 'still locked' => [0]];
    }

    /**
     * A sign in with remember me reads the user, another request locks the account (and may unlock it), and then
     * the sign in goes on: it must not store a remember me token, the lock already voided them.
     */
    #[DataProvider('locksThatRaceASignIn')]
    public function testRememberMeSignInThatRacesALockStoresNoToken(int $active): void
    {
        $user_id = $this->user->getId();
        $this->user->setRememberToken(null);
        EntityManager::flush();

        // straight to the row, as another request does: the user of this one keeps what it read
        DB::table('users')->where('id', $user_id)->update([
            'active'                  => $active,
            'sessions_invalid_before' => intval(microtime(true) * 1000000),
        ]);

        app(IAuthService::class)->loginUser($this->user, true);
        $this->assertEmpty(DB::table('users')->where('id', $user_id)->value('remember_token'));
        $this->assertEmpty($this->user->getRememberToken());

        $name = Auth::guard('web')->getRecallerName();
        $cookie = collect(Cookie::getQueuedCookies())->last(fn($cookie) => $cookie->getName() === $name)->getValue();

        // unlocked, and only the cookie is left
        DB::table('users')->where('id', $user_id)->update(['active' => 1]);
        EntityManager::clear();
        Session::flush();
        Auth::forgetGuards();
        $this->getProfileWithOnlyTheCookie($name, encrypt(CookieValuePrefix::create($name, app('encrypter')->getKey()) . $cookie, false));

        $this->assertRedirectedToAction('UserController@getLogin');
        $this->assertFalse(Auth::guard('web')->check());
    }
}
