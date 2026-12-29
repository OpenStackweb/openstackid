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
use App\libs\Auth\Models\UserRecoveryCode;
use App\Mail\UserLockedEmail;
use App\Jobs\PublishUserDeleted;
use App\Services\Auth\IRecoveryCodeService;
use Auth\User;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;
use LaravelDoctrine\ORM\Facades\EntityManager;
use libs\utils\ITransactionService;
use Models\OAuth2\AccessToken;
use Models\OAuth2\Client;
use Models\OAuth2\OAuth2OTP;
use OAuth2\Services\ITokenService;
use OpenId\Services\IUserService;
use Services\SecurityPolicies\LockUserCounterMeasure;
use Strategies\MFA\MFAChallengeStrategyFactory;
use Tests\Concerns\CreatesPlainUsers;
use Tests\Concerns\InjectsDeadlock;
use Utils\Services\IAuthService;

/**
 * Jobs queued inside a transaction that is retried, and the two factor steps that receive the
 * user from their caller.
 */
final class TransactionRetryRemainingFlowsTest extends OpenStackIDBaseTestCase
{
    use InjectsDeadlock;
    use CreatesPlainUsers;

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        Session::start();
        App::make(ITransactionService::class)->transaction(fn() => null);
        Mail::fake();
    }

    public function testADeletedUserIsPublishedOnce(): void
    {
        $id = $this->createPlainUser('deleted')->getId();
        Config::set('queue.enable_message_broker', true);
        Queue::fake();
        $state = $this->deadlockOnceOnFlush(fn($uow) => !empty($uow->getScheduledEntityDeletions()));

        App::make(IUserService::class)->delete($id);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(0, DB::table('users')->where('id', $id)->count());
        Queue::assertPushed(PublishUserDeleted::class, 1);
        Queue::assertPushed(PublishUserDeleted::class, fn(PublishUserDeleted $job) => $job->user_id === $id);
    }

    public function testARefreshedAccessTokenIsRecordedOnce(): void
    {
        $user = $this->createPlainUser('refreshing');
        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_test_app']);
        $tokens = App::make(ITokenService::class);
        $access_token = $tokens->createAccessTokenFromParams($client->getClientId(), 'openid', Config::get('app.url'), $user->getId());
        $refresh_token = $tokens->createRefreshToken($access_token);
        $before = DB::table('oauth2_access_token')->count();
        Queue::fake();
        $state = $this->deadlockOnceOnInsertOf(AccessToken::class);

        $tokens->createAccessTokenFromRefreshToken($refresh_token);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame($before + 1, DB::table('oauth2_access_token')->count());
        Queue::assertPushed(AddUserAction::class, 1);
    }

    public function testALockedOutUserIsRecordedOnce(): void
    {
        $id = $this->createPlainUser('locked')->getId();
        DB::table('users')->where('id', $id)->update(['login_failed_attempt' => 1000]);
        EntityManager::clear();
        Queue::fake();
        Config::set('mail.support_email', 'support@test.invalid');
        // on the flush that follows the lock: one made inside the nested call is swallowed by
        // the counter measure, which the retry policy cannot recover from
        $state = $this->deadlockOnceAfterFlush(fn($uow) => !empty($uow->getScheduledEntityUpdates()));

        App::make(LockUserCounterMeasure::class)->trigger(['user_id' => $id]);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(0, (int) DB::table('users')->where('id', $id)->value('active'));
        Mail::assertQueued(UserLockedEmail::class, 1);
        // the model queues entries of its own for the lock: only the one of the counter measure counts here
        $this->assertCount(1, Queue::pushed(AddUserAction::class, fn(AddUserAction $job) => str_contains(
            (new \ReflectionProperty(AddUserAction::class, 'action'))->getValue($job), 'too many failed login attempts')));
    }

    public function testATwoFactorChallengeIsStoredByARetriedTransaction(): void
    {
        $user = $this->createPlainUser('challenged');
        $state = $this->deadlockOnceOnInsertOf(OAuth2OTP::class);

        $this->auth()->issueMFAChallenge($user, $this->strategy(), null);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, $this->codes($user));
    }

    public function testATwoFactorChallengeIsResentByARetriedTransaction(): void
    {
        $user = $this->createPlainUser('resending');
        $this->auth()->issueMFAChallenge($user, $this->strategy(), null);
        $state = $this->deadlockOnceOnInsertOf(OAuth2OTP::class);

        $this->auth()->resendMFAChallenge($user, $this->strategy(), null);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(2, $this->codes($user));
    }

    public function testATwoFactorCodeIsRedeemedByARetriedTransaction(): void
    {
        $user = $this->createPlainUser('verifying');
        $this->auth()->issueMFAChallenge($user, $this->strategy(), null);
        $code = DB::table('oauth2_otp')->where('email', $user->getEmail())->value('value');
        $state = $this->deadlockOnceOnUpdateOf(OAuth2OTP::class);

        $this->auth()->verifyMFAChallenge($user, $this->strategy(), $code);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertNotNull(DB::table('oauth2_otp')->where('value', $code)->value('redeemed_at'));
    }

    public function testARecoveryCodeIsUsedByARetriedTransaction(): void
    {
        $user = $this->createPlainUser('recovering');
        $code = App::make(IRecoveryCodeService::class)->generateRecoveryCodes($user)->getCodes()[0];
        $user = EntityManager::getRepository(User::class)->find($user->getId());
        $state = $this->deadlockOnceOnUpdateOf(UserRecoveryCode::class);

        $this->auth()->verifyMFARecoveryCode($user, $this->strategy(), $code);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, DB::table('user_recovery_codes')->where('user_id', $user->getId())->whereNotNull('used_at')->count());
    }

    private function auth(): IAuthService
    {
        return App::make(IAuthService::class);
    }

    private function strategy()
    {
        return MFAChallengeStrategyFactory::create(User::MFAMethod_OTP);
    }

    private function codes(User $user): int
    {
        return DB::table('oauth2_otp')->where('email', $user->getEmail())->count();
    }
}
