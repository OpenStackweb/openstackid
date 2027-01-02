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

use App\libs\OAuth2\Repositories\IOAuth2OTPRepository;
use App\Services\Auth\IUserService as IAuthUserService;
use Auth\AuthService;
use Auth\Exceptions\AuthenticationException;
use Auth\Repositories\IUserRepository;
use Auth\User;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Models\OAuth2\OAuth2OTP;
use OAuth2\Services\IPrincipalService;
use OAuth2\Services\ISecurityContextService;
use OpenId\Services\IUserService;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use Services\IUserActionService;
use libs\utils\ITransactionService;
use Utils\Services\ICacheService;

/**
 * Verifies the MFA-binding contract of AuthService::verifyOTPChallenge:
 * the OTP must resolve to the same user as the in-session user, otherwise
 * the call rejects WITHOUT consuming the OTP (no refresh-and-lock, no redeem,
 * no sibling revocation).
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class VerifyOTPChallengeTest extends PHPUnitTestCase
{
    use MockeryPHPUnitIntegration;

    private AuthService $service;

    /** @var IOAuth2OTPRepository&\PHPUnit\Framework\MockObject\MockObject */
    private $mock_otp_repository;

    /** @var IUserRepository&\PHPUnit\Framework\MockObject\MockObject */
    private $mock_user_repository;

    private $log_mock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock_user_repository       = $this->createMock(IUserRepository::class);
        $this->mock_otp_repository        = $this->createMock(IOAuth2OTPRepository::class);
        $mock_principal_service           = $this->createMock(IPrincipalService::class);
        $mock_user_service                = $this->createMock(IUserService::class);
        $mock_user_action_service         = $this->createMock(IUserActionService::class);
        $mock_cache_service               = $this->createMock(ICacheService::class);
        $mock_auth_user_service           = $this->createMock(IAuthUserService::class);
        $mock_security_context_service    = $this->createMock(ISecurityContextService::class);
        $mock_tx_service                  = $this->createMock(ITransactionService::class);

        // Execute each transaction closure in-process; this is the unit under test,
        // not Doctrine.
        $mock_tx_service
            ->method('transaction')
            ->willReturnCallback(fn(\Closure $cb) => $cb());

        $this->log_mock = Mockery::mock('alias:Illuminate\Support\Facades\Log');
        $this->log_mock->shouldReceive('debug')->zeroOrMoreTimes();
        $this->log_mock->shouldReceive('warning')->zeroOrMoreTimes();

        $this->service = new AuthService(
            $this->mock_user_repository,
            $this->mock_otp_repository,
            $mock_principal_service,
            $mock_user_service,
            $mock_user_action_service,
            $mock_cache_service,
            $mock_auth_user_service,
            $mock_security_context_service,
            $mock_tx_service
        );
    }

    /**
     * Cross-account: an OTP minted for user B is submitted by a session
     * authenticated as user A. The call MUST throw and MUST NOT consume the OTP.
     *
     * "Not consumed" is observed by asserting that finalizeRedemption never
     * runs: neither the row lock (refreshExclusiveLock) nor the sibling-revoke
     * lookup (getByUserNameNotRedeemed) is touched.
     */
    public function testRejectsAndPreservesOTPWhenSessionUserDiffersFromOTPUser(): void
    {
        $otp = $this->buildValidOTPMock('user-b@example.com');

        $this->mock_otp_repository
            ->expects($this->once())
            ->method('getNotRedeemedByValueUserNameConnectionAndPurpose')
            ->with('123456', 'user-b@example.com', 'email', OAuth2OTP::PurposePasswordless, null)
            ->willReturn($otp);

        // OTP-resolved user (the rightful owner of the code)
        $otp_owner = Mockery::mock(User::class);
        $otp_owner->shouldReceive('getId')->andReturn(200);
        $otp_owner->shouldReceive('canLogin')->andReturn(true);

        $this->mock_user_repository
            ->expects($this->once())
            ->method('getByEmailOrName')
            ->with('user-b@example.com')
            ->willReturn($otp_owner);

        // Session-authenticated user — different id; this is the MFA bypass attempt.
        $session_user = Mockery::mock(User::class);
        $session_user->shouldReceive('getId')->andReturn(100);

        // ⚡ The contract: finalizeRedemption must NOT be reached. Both of its
        // observable repository calls are forbidden.
        $this->mock_otp_repository
            ->expects($this->never())
            ->method('refreshExclusiveLock');

        $this->mock_otp_repository
            ->expects($this->never())
            ->method('getByUserNameNotRedeemed')
            ->willReturn([]);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Single-use code does not belong to the authenticated user.');

        $this->service->verifyOTPChallenge($this->buildClaim('user-b@example.com'), $session_user);
    }

    /**
     * Same-account: OTP belongs to the session user. The call must reach
     * finalizeRedemption and consume the OTP (refreshExclusiveLock acquires
     * the row lock; redeem() runs; sibling revocation queries the repo).
     */
    public function testSucceedsAndConsumesOTPWhenSessionUserMatchesOTPUser(): void
    {
        $otp = $this->buildValidOTPMock('user-a@example.com');
        $otp->shouldReceive('isRedeemed')->andReturn(false);

        // finalizeRedemption mutations expected
        $otp->shouldReceive('setAuthTime')->once();
        $otp->shouldReceive('setUserId')->once()->with(100);
        $otp->shouldReceive('redeem')->once();
        $otp->shouldReceive('getId')->andReturn(7);

        $this->mock_otp_repository
            ->expects($this->once())
            ->method('getNotRedeemedByValueUserNameConnectionAndPurpose')
            ->willReturn($otp);

        $session_user = Mockery::mock(User::class);
        $session_user->shouldReceive('getId')->andReturn(100);
        $session_user->shouldReceive('canLogin')->andReturn(true);

        $this->mock_user_repository
            ->expects($this->once())
            ->method('getByEmailOrName')
            ->with('user-a@example.com')
            ->willReturn($session_user);

        // finalizeRedemption MUST run: lock acquired, sibling sweep performed.
        $this->mock_otp_repository
            ->expects($this->once())
            ->method('refreshExclusiveLock')
            ->with($otp);

        $this->mock_otp_repository
            ->expects($this->once())
            ->method('getByUserNameNotRedeemed')
            ->with('user-a@example.com', null)
            ->willReturn([]);

        $result = $this->service->verifyOTPChallenge($this->buildClaim('user-a@example.com'), $session_user);

        $this->assertSame($otp, $result);
    }

    /**
     * Race-fix path: a concurrent submitter of the same OTP has already
     * redeemed the row between TX-B (validation) and TX-C (finalize). After
     * refreshExclusiveLock acquires the lock and re-hydrates the entity,
     * isRedeemed() returns true. The method MUST reject cleanly with
     * AuthenticationException AND MUST NOT call redeem()/setAuthTime/
     * setUserId, and MUST NOT run the sibling-revoke sweep — otherwise the
     * loser would double-write the redemption (the bug the race fix exists
     * to prevent).
     *
     * "Already redeemed" is simulated by flipping isRedeemed() to true ONLY
     * after refreshExclusiveLock fires, modelling what actually happens in
     * production: the in-memory state was stale until the lock+refresh
     * re-loaded fresh DB state showing the concurrent winner's commit.
     */
    public function testRejectsAndDoesNotRedeemWhenLockedOTPWasRedeemedByConcurrentWinner(): void
    {
        $otp = $this->buildValidOTPMock('user-a@example.com');

        // Models stale-then-fresh: before refresh the entity says "not redeemed",
        // after refresh it reflects the DB row the concurrent winner committed.
        // (Arrow fns capture by value — must use a long closure with `use (&…)`.)
        $lock_acquired = false;
        $otp->shouldReceive('isRedeemed')->andReturnUsing(function () use (&$lock_acquired) {
            return $lock_acquired;
        });

        $this->mock_otp_repository
            ->expects($this->once())
            ->method('getNotRedeemedByValueUserNameConnectionAndPurpose')
            ->willReturn($otp);

        $session_user = Mockery::mock(User::class);
        $session_user->shouldReceive('getId')->andReturn(100);
        $session_user->shouldReceive('canLogin')->andReturn(true);

        $this->mock_user_repository
            ->expects($this->once())
            ->method('getByEmailOrName')
            ->with('user-a@example.com')
            ->willReturn($session_user);

        $this->mock_otp_repository
            ->expects($this->once())
            ->method('refreshExclusiveLock')
            ->with($otp)
            ->willReturnCallback(function () use (&$lock_acquired) {
                $lock_acquired = true;
            });

        // ⚡ Contract: redemption side-effects MUST NOT run when the lock reveals
        // the OTP was already redeemed.
        $otp->shouldNotReceive('setAuthTime');
        $otp->shouldNotReceive('setUserId');
        $otp->shouldNotReceive('redeem');

        $this->mock_otp_repository
            ->expects($this->once())
            ->method('getByUserNameNotRedeemed')
            ->willReturn([]);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Single-use code is already redeemed.');

        $this->service->verifyOTPChallenge($this->buildClaim('user-a@example.com'), $session_user);
    }

    /**
     * The code passed validation, then failed submissions of other requests used
     * it up: the locked re-read shows it is no longer valid, so it must not sign in.
     */
    public function testRejectsAndDoesNotRedeemWhenLockedOTPWasUsedUpByConcurrentMisses(): void
    {
        $otp = Mockery::mock(OAuth2OTP::class);
        $otp->shouldReceive('getValue')->andReturn('123456');
        $otp->shouldReceive('getUserName')->andReturn('user-a@example.com');
        $otp->shouldReceive('getId')->andReturn(7);
        $otp->shouldReceive('getConnection')->andReturn('email');
        $otp->shouldReceive('logRedeemAttempt')->zeroOrMoreTimes();
        $otp->shouldReceive('isAlive')->andReturn(true);
        $otp->shouldReceive('allowScope')->andReturn(true);
        $otp->shouldReceive('hasClient')->andReturn(false);
        $otp->shouldReceive('isRedeemed')->andReturn(false);

        $lock_acquired = false;
        $otp->shouldReceive('isValid')->andReturnUsing(function () use (&$lock_acquired) {
            return !$lock_acquired;
        });

        $this->mock_otp_repository->method('getByIdOrFail')->with(7)->willReturn($otp);
        $this->mock_otp_repository
            ->method('getNotRedeemedByValueUserNameConnectionAndPurpose')
            ->willReturn($otp);
        $this->mock_otp_repository
            ->method('getByUserNameNotRedeemed')
            ->willReturn([]);
        $this->mock_otp_repository
            ->expects($this->once())
            ->method('refreshExclusiveLock')
            ->with($otp)
            ->willReturnCallback(function () use (&$lock_acquired) {
                $lock_acquired = true;
            });

        $session_user = Mockery::mock(User::class);
        $session_user->shouldReceive('getId')->andReturn(100);
        $session_user->shouldReceive('canLogin')->andReturn(true);
        $this->mock_user_repository->method('getByEmailOrName')->willReturn($session_user);

        $otp->shouldNotReceive('setAuthTime');
        $otp->shouldNotReceive('redeem');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Single-use code is not valid.');

        $this->service->verifyOTPChallenge($this->buildClaim('user-a@example.com'), $session_user);
    }

    private function buildClaim(string $user_name): OAuth2OTP
    {
        $claim = Mockery::mock(OAuth2OTP::class);
        $claim->shouldReceive('getValue')->andReturn('123456');
        $claim->shouldReceive('getUserName')->andReturn($user_name);
        $claim->shouldReceive('getConnection')->andReturn('email');
        $claim->shouldReceive('getScope')->andReturn(null);
        return $claim;
    }

    /**
     * A resolved OTP that passes findAndValidateOTP (alive, valid, value matches,
     * scope OK, audience OK). isRedeemed() is intentionally left unconfigured —
     * each test that reaches finalizeRedemption sets it explicitly (false for
     * the happy path, true to simulate a concurrent winner having committed).
     */
    private function buildValidOTPMock(string $user_name): Mockery\MockInterface
    {
        $otp = Mockery::mock(OAuth2OTP::class);
        $otp->shouldReceive('getValue')->andReturn('123456');
        $otp->shouldReceive('getUserName')->andReturn($user_name);
        $otp->shouldReceive('getId')->andReturn(7);
        $otp->shouldReceive('getConnection')->andReturn('email');
        $otp->shouldReceive('logRedeemAttempt')->zeroOrMoreTimes();
        $otp->shouldReceive('isAlive')->andReturn(true);
        $otp->shouldReceive('isValid')->andReturn(true);
        $otp->shouldReceive('allowScope')->andReturn(true);
        $otp->shouldReceive('hasClient')->andReturn(false);
        // the code is loaded again inside the transaction that redeems it
        $this->mock_otp_repository->method('getByIdOrFail')->with(7)->willReturn($otp);
        return $otp;
    }
}
