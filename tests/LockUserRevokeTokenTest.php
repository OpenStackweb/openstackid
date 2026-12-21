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
use App\Jobs\RevokeUserGrantsOnAdminRequest;
use App\Jobs\RevokeUserGrantsOnUserLocked;
use Auth\Group;
use Auth\Repositories\IUserRepository;
use Auth\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Mockery;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Models\OpenId\OpenIdTrustedSite;
use OpenId\OpenIdProtocol;
use OAuth2\OAuth2Protocol;
use OAuth2\Services\ITokenService;
use OpenId\Services\IUserService;
use Services\SecurityPolicies\LockUserCounterMeasure;
use Utils\Services\IAuthService;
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
    private const ClientId     = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';
    private const ClientSecret = 'ITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhg';

    private User $user;

    private string $current_realm;

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        // do not depend on the SSL_ENABLED of the environment (the ssl middleware would redirect to https)
        Config::set('server.ssl_enabled', false);
        $this->current_realm = Config::get('app.url');
        $this->user = EntityManager::getRepository(User::class)->findOneBy(['email' => 'sebastian@tipit.net']);
        Session::start();
        $this->be($this->user, 'web');
    }

    public function createApplication()
    {
        $app = parent::createApplication();
        $app->singleton(UtilsServiceCatalog::ServerConfigurationService, StubServerConfigurationService::class);
        return $app;
    }

    private function clientAuthHeader(): array
    {
        return ["HTTP_Authorization" => " Basic " . base64_encode(self::ClientId . ':' . self::ClientSecret)];
    }

    /**
     * Runs the authorization endpoint (offline access) for the current user.
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    private function authorize()
    {
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);

        return $this->action("POST", "OAuth2\OAuth2ProviderController@auth", [
            OAuth2Protocol::OAuth2Protocol_ClientId     => self::ClientId,
            OAuth2Protocol::OAuth2Protocol_RedirectUri  => 'https://www.test.com/oauth2',
            OAuth2Protocol::OAuth2Protocol_ResponseType => OAuth2Protocol::OAuth2Protocol_ResponseType_Code,
            OAuth2Protocol::OAuth2Protocol_Scope        => sprintf('%s/resource-server/read', $this->current_realm),
            OAuth2Protocol::OAuth2Protocol_AccessType   => OAuth2Protocol::OAuth2Protocol_AccessType_Offline,
        ], [], [], []);
    }

    /**
     * @return string the authorization code issued to the current user
     */
    private function issueCode(): string
    {
        $response = $this->authorize();
        $query = [];
        parse_str(parse_url($response->getTargetUrl())['query'], $query);
        $this->assertArrayHasKey('code', $query);
        return $query['code'];
    }

    private function exchangeCode(string $code)
    {
        return $this->action("POST", "OAuth2\OAuth2ProviderController@token", [
            'code'         => $code,
            'redirect_uri' => 'https://www.test.com/oauth2',
            'grant_type'   => OAuth2Protocol::OAuth2Protocol_GrantType_AuthCode,
        ], [], [], [], $this->clientAuthHeader());
    }

    /**
     * Runs the auth code flow (offline access) for the current user.
     * @return array [access_token, refresh_token]
     */
    private function issueTokens(): array
    {
        $response = $this->exchangeCode($this->issueCode());

        $this->assertResponseStatus(200);
        $content = json_decode($response->getContent());
        $this->assertNotEmpty($content->access_token);
        $this->assertNotEmpty($content->refresh_token);

        return [$content->access_token, $content->refresh_token];
    }

    /**
     * Each HTTP request (or queue worker) of production starts with an empty entity manager: reload the user
     * so the tokens issued by the previous steps of the test are seen.
     */
    private function freshRequestContext(): void
    {
        EntityManager::refresh($this->user);
        $this->be($this->user, 'web');
    }

    /**
     * The token endpoint and the introspection endpoint are called by clients (client credentials),
     * never with a web session of the user.
     */
    private function asClientOnly(): void
    {
        $this->app['auth']->forgetGuards();
    }

    private function refresh(string $refresh_token)
    {
        $this->asClientOnly();
        return $this->action("POST", "OAuth2\OAuth2ProviderController@token", [
            'refresh_token' => $refresh_token,
            'grant_type'    => OAuth2Protocol::OAuth2Protocol_GrantType_RefreshToken,
        ], [], [], [], $this->clientAuthHeader());
    }

    private function introspect(string $access_token)
    {
        $this->asClientOnly();
        return $this->action("POST", "OAuth2\OAuth2ProviderController@introspection", [
            'token' => $access_token,
        ], [], [], [], $this->clientAuthHeader());
    }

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
        app(IUserService::class)->lockUser($this->user->getId(), false);

        $response = $this->refresh($refresh_token);
        $this->assertResponseStatus(400);
        $content = json_decode($response->getContent());
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, $content->error);
        $this->assertStringContainsString('is not active', $content->error_description);
        // the error reaches the client and the logs: it must not echo the credential
        $this->assertStringNotContainsString($refresh_token, $content->error_description);
    }

    /**
     * The owner of the refresh token is checked against the committed state of the account, not against the
     * entity a previous read left in the entity manager: a lock committed by another process after that read
     * is not missed (the owner row is read under lock, see TokenService::createAccessTokenFromRefreshToken).
     */
    public function testRefreshTokenGrantSeesALockCommittedAfterTheOwnerWasLoaded(): void
    {
        [, $refresh_token] = $this->issueTokens();

        // the owner is loaded as active ...
        $this->assertTrue(app(IAuthService::class)->getUserById($this->user->getId())->isActive());
        // ... and another process locks the account
        DB::table('users')->where('id', $this->user->getId())->update(['active' => 0]);

        $response = $this->refresh($refresh_token);
        $this->assertResponseStatus(400);
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, json_decode($response->getContent())->error);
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

        app(IUserService::class)->lockUser($this->user->getId(), false);

        $this->asClientOnly();
        $response = $this->exchangeCode($code);
        $this->assertResponseStatus(400);
        $content = json_decode($response->getContent());
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, $content->error);
        // the error reaches the client and the logs: it must not echo the authorization code
        $this->assertStringNotContainsString($code, $content->error_description);
    }

    /**
     * Same as above, for a lock committed by another process after the owner was loaded as active: the
     * exchange reads the owner row under lock (TokenService::createAccessToken).
     */
    public function testAuthorizationCodeExchangeSeesALockCommittedAfterTheOwnerWasLoaded(): void
    {
        $code = $this->issueCode();

        $this->assertTrue(app(IAuthService::class)->getUserById($this->user->getId())->isActive());
        DB::table('users')->where('id', $this->user->getId())->update(['active' => 0]);

        $this->asClientOnly();
        $response = $this->exchangeCode($code);
        $this->assertResponseStatus(400);
        $content = json_decode($response->getContent());
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, $content->error);
        // here the rejection is the one of TokenService::createAccessToken: it must not echo the code either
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

        app(IUserService::class)->lockUser($this->user->getId(), false);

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

        app(IUserService::class)->lockUser($this->user->getId(), false);

        $this->be($this->user, 'web');
        $response = $this->authorize();

        $query = [];
        parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY) ?? '', $query);
        $this->assertArrayNotHasKey('code', $query);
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

        // the failed attempts up to the threshold only count: the user is still active
        $counter_measure = app(LockUserCounterMeasure::class);
        for ($i = 0; $i < $max_attempts; $i++)
            $counter_measure->trigger(['user_id' => $this->user->getId()]);

        EntityManager::refresh($this->user);
        $this->assertTrue($this->user->isActive());

        // the next failed attempt past the threshold locks the user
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

    public function testAdministrativeLockSchedulesTokensRevocation(): void
    {
        app(IUserService::class)->lockUser($this->user->getId());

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

        app(IUserService::class)->lockUser($target->getId());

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
        $user_service->lockUser($this->user->getId());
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
        app(IUserService::class)->lockUser($this->user->getId());

        $this->introspect($access_token);
        $this->assertResponseStatus(400);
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
        app(IUserService::class)->lockUser($this->user->getId(), false);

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
        app(IUserService::class)->lockUser($this->user->getId(), false);

        $this->be($this->user, 'web');
        $this->get('/accounts/user/profile');

        $this->assertRedirectedToAction('UserController@getLogin');
        $this->assertFalse($this->app['auth']->guard('web')->check());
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
        $user_service->lockUser($this->user->getId(), false);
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
        $user_service->lockUser($this->user->getId(), false);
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
     * Control: a session opened after the unlock is a new sign in and works.
     */
    public function testSessionOpenedAfterTheUnlockReachesTheProfile(): void
    {
        $this->signIn();

        $user_service = app(IUserService::class);
        $user_service->lockUser($this->user->getId(), false);
        $user_service->unlockUser($this->user->getId());

        $this->app['auth']->guard('web')->logout();
        $this->signIn();
        $this->get('/accounts/user/profile');

        $this->assertResponseOk();
        $this->assertTrue($this->app['auth']->guard('web')->check());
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
        app(IUserService::class)->lockUser($this->user->getId(), false);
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
        app(IUserService::class)->lockUser($this->user->getId(), false);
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
    // The owner of an account cannot change its admin fields
    // -------------------------------------------------------------------------

    /**
     * A locked user with a session opened before the lock cannot reactivate itself through /users/me.
     */
    public function testLockedUserCannotReactivateItselfThroughMe(): void
    {
        app(IUserService::class)->lockUser($this->user->getId(), false);

        $this->be($this->user, 'web');
        $this->put('/admin/api/v1/users/me', ['active' => 1]);

        EntityManager::refresh($this->user);
        $this->assertFalse($this->user->isActive());
    }

    /**
     * /users/me updates the profile but ignores active, email_verified and groups.
     * The user is active (and a server admin) so the request reaches updateMe: the auth middleware
     * would end the session of a locked user before the controller runs.
     */
    public function testUserCannotChangeItsAdminFieldsThroughMe(): void
    {
        $this->assertTrue($this->user->isActive());
        $this->assertTrue($this->user->isEmailVerified());

        $group_ids = fn() => array_map(fn($g) => $g->getId(), $this->user->getGroups()->toArray());
        $current_groups = $group_ids();
        $this->assertNotEmpty($current_groups);

        // a group the user does not belong to: if the groups were applied, the user would join it
        $other_group = null;
        foreach (EntityManager::getRepository(Group::class)->findAll() as $group) {
            if (!in_array($group->getId(), $current_groups)) {
                $other_group = $group;
                break;
            }
        }
        $this->assertNotNull($other_group, 'the seeder must provide a group the user does not belong to');

        $this->put('/admin/api/v1/users/me', [
            'active'         => 0,
            'email_verified' => 0,
            'groups'         => array_merge($current_groups, [$other_group->getId()]),
            'first_name'     => 'Renamed',
        ])->assertResponseStatus(201);

        EntityManager::refresh($this->user);
        $this->assertEquals('Renamed', $this->user->getFirstName());
        $this->assertTrue($this->user->isActive());
        $this->assertTrue($this->user->isEmailVerified());
        $this->assertEqualsCanonicalizing($current_groups, $group_ids());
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
}
