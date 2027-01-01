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

use App\libs\OAuth2\Exceptions\ReloadSessionException;
use App\libs\OAuth2\Repositories\IOAuth2OTPRepository;
use App\Services\Auth\IRememberedAccountsService;
use Auth\AuthService;
use Auth\Repositories\IUserRepository;
use Auth\User;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use OAuth2\Models\Principal;
use OAuth2\Models\SessionReloadHint;
use OAuth2\Services\IPrincipalService;
use OAuth2\Services\ISecurityContextService;
use OpenId\Services\IUserService;
use App\Services\Auth\IUserService as IAuthUserService;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use RuntimeException;
use Services\IUserActionService;
use libs\utils\ITransactionService;
use Utils\Services\ICacheService;

/**
 * Class AuthServiceReloadSessionTest
 *
 * Covers 3 findings raised on PR #158 (session-hint fallback authentication
 * in AuthService::reloadSession()):
 *
 * - Both fallback Auth::login() calls must honor User::canLogin(), same as
 *   every other login entry point in AuthService - getUserById() does not
 *   filter by account status on its own.
 * - Auth::login() alone leaves the IDP's own principal state (user_id /
 *   auth_time / op_browser_state) unset; every other login path pairs it
 *   with principal_service->register().
 * - A non-ReloadSessionException failure inside the try block (e.g. a DB
 *   error) must still restore the caller's former session before
 *   propagating, and the ReloadSessionException catch block must rethrow
 *   rather than return silently when there is no $user_id to fall back to.
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class AuthServiceReloadSessionTest extends PHPUnitTestCase
{
    use MockeryPHPUnitIntegration;

    private AuthService $service;

    private $mock_user_repository;
    private $mock_principal_service;
    private $mock_cache_service;
    private $mock_remembered_accounts_service;

    private $auth_mock;
    private $session_mock;
    private $crypt_mock;
    private $log_mock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock_user_repository = $this->createMock(IUserRepository::class);
        $mock_otp_repository = $this->createMock(IOAuth2OTPRepository::class);
        $this->mock_principal_service = $this->createMock(IPrincipalService::class);
        $mock_user_service = $this->createMock(IUserService::class);
        $mock_user_action_service = $this->createMock(IUserActionService::class);
        $this->mock_cache_service = $this->createMock(ICacheService::class);
        $mock_auth_user_service = $this->createMock(IAuthUserService::class);
        $mock_security_context_service = $this->createMock(ISecurityContextService::class);
        $mock_tx_service = $this->createMock(ITransactionService::class);
        $this->mock_remembered_accounts_service = $this->createMock(IRememberedAccountsService::class);

        $this->auth_mock = Mockery::mock('alias:Illuminate\Support\Facades\Auth');
        $this->session_mock = Mockery::mock('alias:Illuminate\Support\Facades\Session');
        $this->crypt_mock = Mockery::mock('alias:Illuminate\Support\Facades\Crypt');
        $this->log_mock = Mockery::mock('alias:Illuminate\Support\Facades\Log');

        $this->log_mock->shouldReceive('debug')->zeroOrMoreTimes();
        $this->log_mock->shouldReceive('debug_msg')->zeroOrMoreTimes();
        $this->log_mock->shouldReceive('warning')->zeroOrMoreTimes();

        $this->session_mock->shouldReceive('start')->zeroOrMoreTimes();
        // the caller's session attributes, snapshotted before the switch and put back on restore
        $this->session_mock->shouldReceive('all')->andReturn(['_token' => 'caller-token'])->byDefault();
        $this->session_mock->shouldReceive('flush')->zeroOrMoreTimes()->byDefault();
        $this->session_mock->shouldReceive('put')->zeroOrMoreTimes()->byDefault();

        $this->service = new AuthService(
            $this->mock_user_repository,
            $mock_otp_repository,
            $this->mock_principal_service,
            $mock_user_service,
            $mock_user_action_service,
            $this->mock_cache_service,
            $mock_auth_user_service,
            $mock_security_context_service,
            $mock_tx_service,
            $this->mock_remembered_accounts_service
        );
    }

    private function mockUser(int $id, bool $can_login): Mockery\MockInterface
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn($id);
        $user->shouldReceive('canLogin')->andReturn($can_login);
        $user->shouldReceive('getSessionsInvalidBefore')->andReturn(null)->byDefault(); // never locked
        return $user;
    }

    // -----------------------------------------------------------------------
    // Cache-miss fallback: reloadSession() falls straight to Auth::login($user)
    // when the jti isn't cached at all.
    // -----------------------------------------------------------------------

    public function testCacheMissFallbackRejectsUserThatCannotLogin(): void
    {
        $this->mock_cache_service->method('getSingleValue')->willReturnMap([['jti-1', null]]);

        $user = $this->mockUser(42, can_login: false);
        $this->mock_user_repository->method('getByIdWithGroups')->with(42)->willReturn($user);

        $this->session_mock->shouldReceive('getId')->once()->andReturn('former-session-id');
        $this->auth_mock->shouldNotReceive('login');
        $this->mock_principal_service->expects($this->never())->method('register');

        $this->expectException(ReloadSessionException::class);

        $this->service->reloadSession(SessionReloadHint::withSubFallback('jti-1', 42, 1700000000));
    }

    public function testCacheMissFallbackRegistersPrincipalOnSuccess(): void
    {
        $this->mock_cache_service->method('getSingleValue')->willReturnMap([['jti-1', null]]);

        $user = $this->mockUser(42, can_login: true);
        $this->mock_user_repository->method('getByIdWithGroups')->with(42)->willReturn($user);

        $this->session_mock->shouldReceive('getId')->once()->andReturn('former-session-id');
        $this->auth_mock->shouldReceive('login')->once()->with($user);

        // The principal must be registered with the auth_time the hint attested,
        // not with "now" - the user did not authenticate on this request.
        $this->mock_principal_service->expects($this->once())->method('clear');
        $this->mock_principal_service->expects($this->once())->method('register')->with(42, 1700000000);

        $this->service->reloadSession(SessionReloadHint::withSubFallback('jti-1', 42, 1700000000));
    }

    public static function hintsAroundALock(): array
    {
        return [
            'authenticated before the lock'           => [1700000000, false],
            'authenticated in the second of the lock' => [1700000100, false],
            'authenticated after the lock'            => [1700000101, true],
        ];
    }

    /**
     * The sub fallback with no logout cutoff in the cache (it was lost): the instant of the lock stored in the
     * user rejects the hints of before it, and only those.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('hintsAroundALock')]
    public function testCacheMissFallbackComparesTheHintWithTheLockOfTheUser(int $auth_time, bool $restored): void
    {
        $this->mock_cache_service->method('getSingleValue')->willReturnMap([['jti-1', null]]);

        $user = $this->mockUser(42, can_login: true);
        $user->shouldReceive('getSessionsInvalidBefore')->andReturn(1700000100 * 1000000 + 500000);
        $this->mock_user_repository->method('getByIdWithGroups')->with(42)->willReturn($user);

        $this->session_mock->shouldReceive('getId')->once()->andReturn('former-session-id');
        $this->auth_mock->shouldReceive('login')->times($restored ? 1 : 0)->with($user);
        if (!$restored) $this->expectException(ReloadSessionException::class);

        $this->service->reloadSession(SessionReloadHint::withSubFallback('jti-1', 42, $auth_time));
    }

    /**
     * A silent id_token_hint reload is not a deliberate sign-in: it must not add or
     * reorder an entry in the remembered-accounts cookie (idp_acc).
     */
    public function testReloadSessionDoesNotRecordRememberedAccount(): void
    {
        $this->mock_cache_service->method('getSingleValue')->willReturnMap([['jti-1', null]]); // the user never logged out

        $user = $this->mockUser(42, can_login: true);
        $this->mock_user_repository->method('getByIdWithGroups')->with(42)->willReturn($user);

        $this->session_mock->shouldReceive('getId')->once()->andReturn('former-session-id');
        $this->auth_mock->shouldReceive('login')->once()->with($user);

        $this->mock_remembered_accounts_service->expects($this->never())->method('add');

        $this->service->reloadSession(SessionReloadHint::withSubFallback('jti-1', 42, 1700000000));
    }

    // -----------------------------------------------------------------------
    // catch(ReloadSessionException): the cached session resumes but has no
    // live principal, so the fallback by $user_id kicks in.
    // -----------------------------------------------------------------------

    private function mockFailedSessionResume(): void
    {
        $this->mock_cache_service->method('getSingleValue')->willReturnMap([['jti-1', 'encrypted-session-id']]);
        $this->mock_cache_service->method('exists')->with('session.revoked.' . hash('sha256', 'decrypted-session-id'))->willReturn(false);

        $this->crypt_mock->shouldReceive('decrypt')->with('encrypted-session-id')->andReturn('decrypted-session-id');
        $this->session_mock->shouldReceive('setId')->with('decrypted-session-id')->zeroOrMoreTimes();
        $this->auth_mock->shouldReceive('check')->andReturn(false);

        $principal = new Principal();
        $principal->setState([0, time(), '']);
        $this->mock_principal_service->method('get')->willReturn($principal);
    }

    public function testCatchFallbackRejectsUserThatCannotLogin(): void
    {
        $this->mockFailedSessionResume();

        $this->session_mock->shouldReceive('getId')->once()->andReturn('former-session-id');
        $this->session_mock->shouldReceive('setId')->with('former-session-id')->once();

        $user = $this->mockUser(99, can_login: false);
        // getByIdWithGroups is called twice: once with 0 (inside the try
        // block, from the resumed-but-empty session's principal - throws
        // and reaches the catch), then with 99 (the $user_id fallback).
        $this->mock_user_repository->method('getByIdWithGroups')->willReturnMap([
            [0, null],
            [99, $user],
        ]);

        $this->auth_mock->shouldNotReceive('login');
        $this->mock_principal_service->expects($this->never())->method('register');

        $this->expectException(ReloadSessionException::class);

        $this->service->reloadSession(SessionReloadHint::withSubFallback('jti-1', 99, 1700000000));
    }

    public function testCatchFallbackRegistersPrincipalOnSuccess(): void
    {
        $this->mockFailedSessionResume();

        $this->session_mock->shouldReceive('getId')->once()->andReturn('former-session-id');
        $this->session_mock->shouldReceive('setId')->with('former-session-id')->once();

        $user = $this->mockUser(99, can_login: true);
        $this->mock_user_repository->method('getByIdWithGroups')->willReturnMap([
            [0, null],
            [99, $user],
        ]);

        $this->auth_mock->shouldReceive('login')->once()->with($user);
        // Same contract as the cache-miss branch: register the attested auth_time.
        $this->mock_principal_service->expects($this->once())->method('clear');
        $this->mock_principal_service->expects($this->once())->method('register')->with(99, 1700000000);

        $this->service->reloadSession(SessionReloadHint::withSubFallback('jti-1', 99, 1700000000));
    }

    /**
     * A jti-only hint (no sub fallback): the failed resume must propagate,
     * not return as if reloadSession() had succeeded.
     */
    public function testCatchRethrowsWhenNoFallbackUserIdProvided(): void
    {
        $this->mockFailedSessionResume();
        $this->mock_user_repository->method('getByIdWithGroups')->with(0)->willReturn(null);

        $this->session_mock->shouldReceive('getId')->once()->andReturn('former-session-id');
        $this->session_mock->shouldReceive('setId')->with('former-session-id')->once();

        $this->auth_mock->shouldNotReceive('login');

        $this->expectException(ReloadSessionException::class);

        $this->service->reloadSession(SessionReloadHint::jtiOnly('jti-1'));
    }

    // -----------------------------------------------------------------------
    // A non-ReloadSessionException failure (e.g. a DB error) must still
    // restore the caller's former session before propagating.
    // -----------------------------------------------------------------------

    public function testNonReloadSessionExceptionRestoresFormerSessionAndRethrows(): void
    {
        $this->mock_cache_service->method('getSingleValue')->willReturnMap([['jti-1', 'encrypted-session-id']]);
        $this->mock_cache_service->method('exists')->willReturn(false);

        $this->crypt_mock->shouldReceive('decrypt')->with('encrypted-session-id')->andReturn('decrypted-session-id');
        $this->session_mock->shouldReceive('setId')->with('decrypted-session-id')->once();
        $this->auth_mock->shouldReceive('check')->andReturn(false);

        $principal = new Principal();
        $principal->setState([7, time(), 'opbs']);
        $this->mock_principal_service->method('get')->willReturn($principal);

        // A DB-layer failure, NOT a ReloadSessionException.
        $this->mock_user_repository
            ->method('getByIdWithGroups')
            ->with(7)
            ->willThrowException(new RuntimeException('DB is down'));

        $this->session_mock->shouldReceive('getId')->once()->andReturn('former-session-id');
        $this->session_mock->shouldReceive('setId')->with('former-session-id')->once();

        $this->auth_mock->shouldNotReceive('login');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DB is down');

        $this->service->reloadSession(SessionReloadHint::withSubFallback('jti-1', 5, 1700000000));
    }

    // -----------------------------------------------------------------------
    // Logout revocation: the marker invalidateSession() writes is the one
    // reloadSession() reads, and a logged out user can't come back through
    // the sub fallback with a hint issued before the logout.
    // -----------------------------------------------------------------------

    /**
     * invalidateSession() and reloadSession() must agree on the marker key.
     * Crypt::encrypt() is not used for it (random IV: two encryptions of the
     * same id never match), a hash of the session id is.
     */
    public function testMarkerWrittenByInvalidateSessionIsFoundByReloadSession(): void
    {
        $store = [];
        $this->mock_cache_service->method('setSingleValue')->willReturnCallback(
            function ($key, $value, $ttl = 0) use (&$store) {
                $store[$key] = $value;
                return true;
            }
        );
        $this->mock_cache_service->method('exists')->willReturnCallback(
            function ($key) use (&$store) {
                return array_key_exists($key, $store);
            }
        );
        $this->mock_cache_service->method('getSingleValue')->willReturnMap([['jti-1', 'encrypted-session-id']]);

        // the session being logged out is the one the jti maps to
        $this->session_mock->shouldReceive('getId')->andReturn('decrypted-session-id', 'caller-session-id');
        $this->crypt_mock->shouldReceive('decrypt')->with('encrypted-session-id')->andReturn('decrypted-session-id');

        $this->service->invalidateSession();

        $this->auth_mock->shouldNotReceive('login');
        $this->session_mock->shouldNotReceive('setId');
        $this->mock_principal_service->expects($this->never())->method('register');

        $this->expectException(ReloadSessionException::class);
        $this->service->reloadSession(SessionReloadHint::jtiOnly('jti-1'));
    }

    /**
     * A revoked session is rejected even when the caller is already
     * authenticated, and even when the hint allows the sub fallback.
     */
    public function testRevokedSessionIsNotResumedNorFallsBackToSub(): void
    {
        $this->mock_cache_service->method('getSingleValue')->willReturnMap([['jti-1', 'encrypted-session-id']]);
        $this->mock_cache_service->method('exists')
            ->with('session.revoked.' . hash('sha256', 'decrypted-session-id'))
            ->willReturn(true);
        $this->crypt_mock->shouldReceive('decrypt')->with('encrypted-session-id')->andReturn('decrypted-session-id');
        $this->session_mock->shouldReceive('getId')->andReturn('former-session-id');
        $this->auth_mock->shouldReceive('check')->andReturn(true);

        $this->session_mock->shouldNotReceive('setId');
        $this->auth_mock->shouldNotReceive('login');
        $this->mock_user_repository->expects($this->never())->method('getByIdWithGroups');

        $this->expectException(ReloadSessionException::class);
        $this->service->reloadSession(SessionReloadHint::withSubFallback('jti-1', 42, 1700000000));
    }

    /**
     * Restores an authenticated cached session C0 whose principal authenticated at
     * 1700000000, with the cache holding $store.
     */
    private function mockAuthenticatedCachedSession(array $store): void
    {
        $this->mock_cache_service->method('exists')->willReturnCallback(fn($key) => array_key_exists($key, $store));
        $this->mock_cache_service->method('getSingleValue')->willReturnCallback(
            fn($key) => $key === 'jti-1' ? 'encrypted-C0' : ($store[$key] ?? null)
        );
        $this->crypt_mock->shouldReceive('decrypt')->with('encrypted-C0')->andReturn('C0');

        $principal = new Principal();
        $principal->setState([42, 1700000000, 'opbs']);
        $this->mock_principal_service->method('get')->willReturn($principal);
        $this->mock_user_repository->method('getByIdWithGroups')->with(42)->willReturn($this->mockUser(42, can_login: true));

        $this->session_mock->shouldReceive('getId')->andReturn('caller-session-id');
        $this->session_mock->shouldReceive('setId')->with('C0')->once();
        $this->auth_mock->shouldReceive('check')->andReturn(true);
    }

    /**
     * The session id rotated without destroying the old one (UserService::update does
     * Session::regenerate() on a password change) between minting and logout: the hint's
     * jti points at the old id C0, which has no marker (logout marked the new id C1) and
     * still holds its data. The user logged out after C0's authentication: rejected, and
     * the caller's session is restored.
     */
    /**
     * A rejected cached session must not leak into the caller's session: Session::start()
     * on the caller's id would merge the cached session's attributes (its guard login key,
     * principal) into it. The restore drops them and puts back the caller's own attributes.
     */
    public function testRejectedSessionRestoresExactlyTheCallersAttributes(): void
    {
        $this->mockAuthenticatedCachedSession(['user.logged_out_at.42' => '1700000100']);
        $caller_attributes = ['_token' => 'caller-token', 'memento' => 'caller-memento'];
        $this->session_mock->shouldReceive('all')->once()->andReturn($caller_attributes);
        $this->session_mock->shouldReceive('setId')->with('caller-session-id')->once()->globally()->ordered();
        $this->session_mock->shouldReceive('flush')->once()->globally()->ordered();
        $this->session_mock->shouldReceive('put')->with($caller_attributes)->once()->globally()->ordered();
        $this->auth_mock->shouldNotReceive('login');

        $this->expectException(ReloadSessionException::class);
        $this->service->reloadSession(SessionReloadHint::jtiOnly('jti-1'));
    }

    /**
     * A session authenticated through its guard login key but with no principal (a sign-in
     * from before every path registered it) has no user id to compare with the logout cutoff:
     * it is never restored from a hint, however authenticated its guard looks.
     */
    public function testAuthenticatedSessionWithoutPrincipalIsNotRestored(): void
    {
        $this->mock_cache_service->method('exists')->willReturn(false);
        $this->mock_cache_service->method('getSingleValue')->willReturnCallback(
            fn($key) => $key === 'jti-1' ? 'encrypted-C0' : null
        );
        $this->crypt_mock->shouldReceive('decrypt')->with('encrypted-C0')->andReturn('C0');
        $principal = new Principal();
        $principal->setState([null, null, null]);
        $this->mock_principal_service->method('get')->willReturn($principal);
        $this->session_mock->shouldReceive('getId')->andReturn('caller-session-id');
        $this->session_mock->shouldReceive('setId')->with('C0')->once();
        $this->session_mock->shouldReceive('setId')->with('caller-session-id')->once();
        $this->auth_mock->shouldReceive('check')->andReturn(true);
        $this->auth_mock->shouldNotReceive('login');

        $this->expectException(ReloadSessionException::class);
        $this->service->reloadSession(SessionReloadHint::jtiOnly('jti-1'));
    }

    /**
     * A cached session whose authentication predates the sign-out is revoked for good: the
     * sub fallback must not log the user in with the hint's later time (an id_token redeemed
     * after the sign-out carries an iat after it, whatever the age of the authentication).
     */
    public function testSessionRevokedByTheCutoffDoesNotFallBackToTheSub(): void
    {
        // the session authenticated at 1700000000, the user signed out at 1700000100
        $this->mockAuthenticatedCachedSession(['user.logged_out_at.42' => '1700000100']);
        $this->session_mock->shouldReceive('setId')->with('caller-session-id')->once();
        $this->auth_mock->shouldNotReceive('login');

        $this->expectException(ReloadSessionException::class);
        // the hint was issued after the sign-out
        $this->service->reloadSession(SessionReloadHint::withSubFallback('jti-1', 42, 1700000200));
    }

    public function testHintOfARotatedSessionIdIsRejectedAfterLogout(): void
    {
        $this->mockAuthenticatedCachedSession([
            'session.revoked.' . hash('sha256', 'C1') => '1',
            'user.logged_out_at.42' => '1700000100',
        ]);
        $this->session_mock->shouldReceive('setId')->with('caller-session-id')->once();
        $this->auth_mock->shouldNotReceive('login');

        $this->expectException(ReloadSessionException::class);
        $this->service->reloadSession(SessionReloadHint::jtiOnly('jti-1'));
    }

    /**
     * The same replay through an IDP-signed hint must not log the user back in
     * through the sub fallback either: the user logged out after the hint.
     */
    public function testHintOfARotatedSessionIdDoesNotFallBackToSubAfterLogout(): void
    {
        $this->mockAuthenticatedCachedSession([
            'session.revoked.' . hash('sha256', 'C1') => '1',
            'user.logged_out_at.42' => '1700000100',
        ]);
        $this->session_mock->shouldReceive('setId')->with('caller-session-id')->once();
        $this->auth_mock->shouldNotReceive('login');
        $this->mock_principal_service->expects($this->never())->method('register');

        $this->expectException(ReloadSessionException::class);
        $this->service->reloadSession(SessionReloadHint::withSubFallback('jti-1', 42, 1700000000));
    }

    /**
     * The cutoff is per user: an authenticated session of another device that
     * authenticated before the logout is not restored either.
     */
    public function testAuthenticatedSessionOfAnotherDeviceIsRejectedAfterLogout(): void
    {
        $this->mockAuthenticatedCachedSession(['user.logged_out_at.42' => '1700000100']);
        $this->session_mock->shouldReceive('setId')->with('caller-session-id')->once();
        $this->auth_mock->shouldNotReceive('login');

        $this->expectException(ReloadSessionException::class);
        $this->service->reloadSession(SessionReloadHint::jtiOnly('jti-1'));
    }

    /**
     * A session that authenticated after the user's last logout (the user signed in
     * again) is restored.
     */
    public function testAuthenticatedSessionIsRestoredWhenItAuthenticatedAfterTheLogout(): void
    {
        $this->mockAuthenticatedCachedSession(['user.logged_out_at.42' => '1699999900']);
        $this->session_mock->shouldNotReceive('setId')->with('caller-session-id');

        $this->service->reloadSession(SessionReloadHint::jtiOnly('jti-1'));
        $this->addToAssertionCount(1);
    }

    /**
     * Authorization code flow: the id_token is minted on the token endpoint, so its jti
     * maps to that back-channel session, which holds the principal but no authenticated
     * guard and which no browser logout touches. Restoring it logs the user in again from
     * the stored principal: a user who logged out after that authentication is rejected.
     */
    private function mockBackChannelSession(?string $logged_out_at): void
    {
        $this->mock_cache_service->method('getSingleValue')->willReturnCallback(
            fn($key) => match ($key) {
                'jti-1' => 'encrypted-B',
                'user.logged_out_at.42' => $logged_out_at,
                default => null,
            }
        );
        $this->mock_cache_service->method('exists')->willReturn(false);
        $this->crypt_mock->shouldReceive('decrypt')->with('encrypted-B')->andReturn('B');
        $this->session_mock->shouldReceive('getId')->andReturn('caller-session-id');
        $this->session_mock->shouldReceive('setId')->with('B')->once();
        $this->auth_mock->shouldReceive('check')->andReturn(false);

        $principal = new Principal();
        $principal->setState([42, 1700000000, 'opbs-back-channel']);
        $this->mock_principal_service->method('get')->willReturn($principal);
        $this->mock_user_repository->method('getByIdWithGroups')->with(42)->willReturn($this->mockUser(42, can_login: true));
    }

    public function testBackChannelSessionIsNotRestoredAfterTheUserLoggedOut(): void
    {
        $this->mockBackChannelSession('1700000100');
        $this->session_mock->shouldReceive('setId')->with('caller-session-id')->once();
        $this->auth_mock->shouldNotReceive('login');

        $this->expectException(ReloadSessionException::class);
        $this->service->reloadSession(SessionReloadHint::jtiOnly('jti-1'));
    }

    public function testBackChannelSessionIsRestoredWhenTheUserLoggedOutBeforeIt(): void
    {
        $this->mockBackChannelSession('1699999900');
        $this->auth_mock->shouldReceive('login')->once();

        $this->service->reloadSession(SessionReloadHint::jtiOnly('jti-1'));
    }

    public function testBackChannelSessionIsRestoredWhenTheUserNeverLoggedOut(): void
    {
        $this->mockBackChannelSession(null);
        $this->auth_mock->shouldReceive('login')->once();

        $this->service->reloadSession(SessionReloadHint::jtiOnly('jti-1'));
    }

    public function testCacheMissFallbackRejectsHintIssuedBeforeUserLoggedOut(): void
    {
        $this->mock_cache_service->method('getSingleValue')->willReturnMap([
            ['jti-1', null],
            ['user.logged_out_at.42', '1700000100'],
        ]);
        $this->mock_user_repository->method('getByIdWithGroups')->with(42)->willReturn($this->mockUser(42, can_login: true));
        $this->session_mock->shouldReceive('getId')->once()->andReturn('former-session-id');

        $this->auth_mock->shouldNotReceive('login');
        $this->mock_principal_service->expects($this->never())->method('register');

        $this->expectException(ReloadSessionException::class);
        $this->service->reloadSession(SessionReloadHint::withSubFallback('jti-1', 42, 1700000000));
    }

    public function testCatchFallbackRejectsHintIssuedBeforeUserLoggedOut(): void
    {
        $this->mock_cache_service->method('getSingleValue')->willReturnMap([
            ['jti-1', 'encrypted-session-id'],
            ['user.logged_out_at.99', '1700000100'],
        ]);
        $this->mock_cache_service->method('exists')->willReturn(false);
        $this->crypt_mock->shouldReceive('decrypt')->with('encrypted-session-id')->andReturn('decrypted-session-id');
        $this->session_mock->shouldReceive('setId')->zeroOrMoreTimes();
        $this->session_mock->shouldReceive('getId')->once()->andReturn('former-session-id');
        $this->auth_mock->shouldReceive('check')->andReturn(false);

        $principal = new Principal();
        $principal->setState([0, time(), '']);
        $this->mock_principal_service->method('get')->willReturn($principal);
        $this->mock_user_repository->method('getByIdWithGroups')->willReturnMap([
            [0, null],
            [99, $this->mockUser(99, can_login: true)],
        ]);

        $this->auth_mock->shouldNotReceive('login');

        $this->expectException(ReloadSessionException::class);
        $this->service->reloadSession(SessionReloadHint::withSubFallback('jti-1', 99, 1700000000));
    }

    /**
     * A hint from an authentication made after the logout (the user logged in again) is fine.
     */
    public function testCacheMissFallbackAcceptsHintIssuedAfterUserLoggedOut(): void
    {
        $this->mock_cache_service->method('getSingleValue')->willReturnMap([
            ['jti-1', null],
            ['user.logged_out_at.42', '1699999999'],
        ]);
        $user = $this->mockUser(42, can_login: true);
        $this->mock_user_repository->method('getByIdWithGroups')->with(42)->willReturn($user);
        $this->session_mock->shouldReceive('getId')->once()->andReturn('former-session-id');

        $this->auth_mock->shouldReceive('login')->once()->with($user);
        $this->mock_principal_service->expects($this->once())->method('register')->with(42, 1700000000);

        $this->service->reloadSession(SessionReloadHint::withSubFallback('jti-1', 42, 1700000000));
    }
}
