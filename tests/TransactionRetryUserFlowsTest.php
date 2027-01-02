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

use App\Events\UserEmailUpdated;
use App\Jobs\AddUserAction;
use App\Jobs\EmitAuditLogJob;
use App\Jobs\PublishUserCreated;
use App\Jobs\PublishUserUpdated;
use App\Mail\OAuth2PasswordlessOTPMail;
use App\Mail\UserEmailVerificationRequest;
use App\Mail\UserEmailVerificationSuccess;
use App\Mail\UserPasswordResetMail;
use App\Mail\UserPasswordResetRequestMail;
use App\Mail\WelcomeNewUserEmail;
use App\Services\Auth\IUserService;
use Services\OAuth2\TokenService;
use Auth\User;
use Auth\UserPasswordResetRequest;
use Doctrine\ORM\UnitOfWork;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Session;
use LaravelDoctrine\ORM\Facades\EntityManager;
use libs\utils\ITransactionService;
use Models\OAuth2\AccessToken as AccessTokenDB;
use Models\OAuth2\Client;
use Models\OAuth2\OAuth2OTP;
use Models\OAuth2\RefreshToken as RefreshTokenDB;
use OAuth2\OAuth2Message;
use OAuth2\Models\AuthorizationCode;
use OAuth2\Models\IClient;
use OAuth2\OAuth2Protocol;
use OAuth2\Requests\OAuth2AuthorizationRequest;
use OAuth2\Requests\OAuth2PasswordlessAuthenticationRequest;
use OAuth2\Services\ITokenService;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InjectsDeadlock;
use Utils\Services\IAuthService;
use Utils\Services\ICacheService;

/**
 * A transaction that is retried must store the same changes, and queue the same mails and jobs,
 * as one that succeeds at the first attempt.
 */
final class TransactionRetryUserFlowsTest extends OpenStackIDBaseTestCase
{
    use InjectsDeadlock;

    private const USER_EMAIL = 'sebastian@tipit.net';

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        Session::start();
        Config::set('queue.enable_message_broker', true);
        // the seeder flushes outside the transaction service: run what it left pending before faking
        App::make(ITransactionService::class)->transaction(fn() => null);
        Mail::fake();
        Bus::fake([AddUserAction::class, PublishUserCreated::class, PublishUserUpdated::class]);
    }

    public function testTheEmailUpdatedListenerStoresTheTokenOfTheLinkItMails(): void
    {
        $id = $this->user()->getId();
        $this->updateUserRow($id, ['email_verified' => 0]);
        $state = $this->deadlockOnceOnUpdateOf(User::class);

        Event::dispatch(new UserEmailUpdated($id));

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        Mail::assertQueuedCount(1);
        $link = Mail::queued(UserEmailVerificationRequest::class)->first()->verification_link;
        App::make(IUserService::class)->verifyEmail(basename(parse_url($link, PHP_URL_PATH)));
        $this->assertSame(1, (int) DB::table('users')->where('id', $id)->value('email_verified'), 'the mailed link is dead');
    }

    public function testTheEmailUpdatedListenerMailsOnceWhenRetriedAfterTheMailWasBuilt(): void
    {
        $id = $this->user()->getId();
        $this->updateUserRow($id, ['email_verified' => 0]);
        // the token is stored by a nested transaction, the mail is built after it
        $state = $this->deadlockOnceAfterFlush(fn(UnitOfWork $uow) => !empty($uow->getScheduledEntityUpdates()));

        Event::dispatch(new UserEmailUpdated($id));

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        Mail::assertQueued(UserEmailVerificationRequest::class, 1);
    }

    public function testAVerifiedEmailIsPublishedOnce(): void
    {
        $id = $this->user()->getId();
        $this->updateUserRow($id, ['email_verified' => 0]);
        Event::dispatch(new UserEmailUpdated($id));
        $link = Mail::queued(UserEmailVerificationRequest::class)->first()->verification_link;
        $state = $this->deadlockOnceOnUpdateOf(User::class);

        App::make(IUserService::class)->verifyEmail(basename(parse_url($link, PHP_URL_PATH)));

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, (int) DB::table('users')->where('id', $id)->value('email_verified'));
        Bus::assertDispatchedTimes(PublishUserUpdated::class, 1);
        Mail::assertQueued(UserEmailVerificationSuccess::class, 1);
    }

    public function testAPasswordResetRequestIsMailedOnce(): void
    {
        // the first request is stored by a transaction of its own, the second one by a transaction
        // nested in the one that mails it: only a later failure retries after the mail was built
        $state = $this->deadlockOnceAfterFlush(fn(UnitOfWork $uow) => !empty($uow->getScheduledEntityInsertions()), 2);

        App::make(IUserService::class)->requestPasswordReset(['email' => self::USER_EMAIL]);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        Mail::assertQueued(UserPasswordResetRequestMail::class, 1);
    }

    public function testAResetPasswordIsNotifiedOnce(): void
    {
        $service = App::make(IUserService::class);
        $link = $service->generatePasswordResetRequest(self::USER_EMAIL)->getResetLink();
        $former = DB::table('users')->where('email', self::USER_EMAIL)->value('password');
        $state = $this->deadlockOnceOnUpdateOf(User::class);

        $service->resetPassword(basename(parse_url($link, PHP_URL_PATH)), 'N3wP4ssword!2026');

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertNotSame($former, DB::table('users')->where('email', self::USER_EMAIL)->value('password'));
        Mail::assertQueued(UserPasswordResetMail::class, 1);
    }

    public function testACodeRequestedByAClientIsStoredAndSentOnce(): void
    {
        $client = $this->client();
        $state = $this->deadlockOnceOnInsertOf(OAuth2OTP::class);

        $code = App::make(ITokenService::class)->createOTPFromRequest($this->passwordlessRequest(), $client)->getValue();

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, DB::table('oauth2_otp')->where('value', $code)->count(), 'the code was sent but never stored');
        Mail::assertQueuedCount(1);
        Bus::assertDispatchedTimes(AddUserAction::class, 1);
    }

    public function testACodeIsSentOnceWhenRetriedAfterTheMailWasBuilt(): void
    {
        // the code is stored by the first transaction, the second one mails it
        $state = $this->deadlockOnceAfterFlush(fn(UnitOfWork $uow) => !empty(array_filter(
            $uow->getScheduledEntityInsertions(),
            fn(object $entity) => $entity instanceof OAuth2OTP
        )));

        $this->emitCode(self::USER_EMAIL);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        Mail::assertQueued(OAuth2PasswordlessOTPMail::class, 1);
    }

    public function testACodeIsSentWhenTheResetRequestOfItsMailDeadlocks(): void
    {
        // the mail of a verified user with no password carries a reset link, stored by a nested transaction
        $this->updateUserRow($this->user()->getId(), ['password' => null, 'email_verified' => 1]);
        $state = $this->deadlockOnceOnInsertOf(UserPasswordResetRequest::class);

        $this->emitCode(self::USER_EMAIL);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        Mail::assertQueued(OAuth2PasswordlessOTPMail::class, 1);
    }

    public static function redemptionAudits(): array
    {
        return [
            'guest'                  => [false, false],
            'guest, retried'         => [false, true],
            'someone else signed in' => [true, false],
        ];
    }

    #[DataProvider('redemptionAudits')]
    public function testARedemptionIsAuditedAsMadeByTheOwnerOfTheCode(bool $signed_in, bool $retried): void
    {
        $code = $this->emitCode(self::USER_EMAIL);
        if ($signed_in) {
            $other_id = DB::table('users')->where('email', '<>', self::USER_EMAIL)->where('active', 1)->value('id');
            Auth::login(EntityManager::getRepository(User::class)->find($other_id));
        }
        $state = $retried ? $this->deadlockOnceOnUpdateOf(OAuth2OTP::class) : null;
        Bus::fake([EmitAuditLogJob::class]);
        // the audit listener does nothing in the testing environment
        $env = app()['env'];
        Config::set('opentelemetry.enabled', true);
        app()['env'] = 'local';
        try {
            App::make(IAuthService::class)->loginWithOTP($this->claim(self::USER_EMAIL, $code));
        } finally {
            app()['env'] = $env;
            Config::set('opentelemetry.enabled', false);
        }

        if ($retried) $this->assertTrue($state->raised, 'the deadlock was not injected');
        $audits = Bus::dispatched(
            EmitAuditLogJob::class,
            fn(EmitAuditLogJob $job) => ($job->auditData['audit.entity'] ?? null) === 'OAuth2OTP'
        );
        $this->assertNotEmpty($audits);
        foreach ($audits as $audit)
            $this->assertSame(self::USER_EMAIL, $audit->auditData['auth.user.email']);
        $this->assertFalse(app()->bound('audit.actor'), 'the actor outlived the redemption');
    }

    public function testACodeIsRedeemedByARetriedLogin(): void
    {
        $code = $this->emitCode(self::USER_EMAIL);
        $state = $this->deadlockOnceOnUpdateOf(OAuth2OTP::class);

        App::make(IAuthService::class)->loginWithOTP($this->claim(self::USER_EMAIL, $code));

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertCodeRedeemed($code);
        $this->assertTrue(Auth::check());
        $this->assertSame(self::USER_EMAIL, Auth::user()->getEmail());
    }

    public function testANewUserIsRegisteredAndWelcomedOnce(): void
    {
        $email = 'retried.newcomer@nomail.test';
        $code = $this->emitCode($email);
        // the flush that redeems the code, after the user was registered and welcomed
        $state = $this->deadlockOnceOnUpdateOf(OAuth2OTP::class);

        App::make(IAuthService::class)->loginWithOTP($this->claim($email, $code));

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, DB::table('users')->where('email', $email)->count());
        $this->assertCodeRedeemed($code);
        Mail::assertQueued(WelcomeNewUserEmail::class, 1);
        Bus::assertDispatchedTimes(PublishUserCreated::class, 1);
        $this->assertTrue(Auth::check());
    }

    public function testACodeIsRedeemedByARetriedSecondFactorCheck(): void
    {
        $code = $this->emitCode(self::USER_EMAIL);
        $user = $this->user();
        $state = $this->deadlockOnceOnUpdateOf(OAuth2OTP::class);

        App::make(IAuthService::class)->verifyOTPChallenge($this->claim(self::USER_EMAIL, $code), $user);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertCodeRedeemed($code);
    }

    public function testATokenIsIssuedForACodeWhenItsTransactionIsRetried(): void
    {
        $client = $this->client();
        $code = $this->emitCode(self::USER_EMAIL, $client);
        $otp = $this->claim(self::USER_EMAIL, $code);
        $client = $this->client();
        $before = DB::table('oauth2_access_token')->count();
        $state = $this->deadlockOnceOnInsertOf(AccessTokenDB::class);

        App::make(ITokenService::class)->createAccessTokenFromOTP($otp, $client);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame($before + 1, DB::table('oauth2_access_token')->count());
    }

    public function testARetriedIssuanceDoesNotReturnARolledBackRefreshToken(): void
    {
        $scope = 'openid ' . OAuth2Protocol::OfflineAccess_Scope;
        $client = $this->client();
        $client->setUseRefreshToken(true);
        EntityManager::flush();
        $client_id = $client->getId();
        $code = $this->emitCode(self::USER_EMAIL, $client, $scope);
        $otp = $this->claim(self::USER_EMAIL, $code, $scope);
        $client = $this->client();
        $before = DB::table('oauth2_refresh_token')->count();
        $state = $this->deadlockOnceOnInsertOf(RefreshTokenDB::class);
        $this->turnOffRefreshTokensBeforeTheRetry($client_id);

        $token = App::make(ITokenService::class)->createAccessTokenFromOTP($otp, $client);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame($before, DB::table('oauth2_refresh_token')->count());
        $this->assertNull($token->getRefreshToken(), 'the refresh token of the rolled back attempt was returned');
    }

    public function testARetriedCodeExchangeDoesNotReturnARolledBackRefreshToken(): void
    {
        $client = $this->client();
        $client->setUseRefreshToken(true);
        EntityManager::flush();
        $auth_code = AuthorizationCode::create(
            $this->user()->getId(),
            $client->getClientId(),
            'openid ' . OAuth2Protocol::OfflineAccess_Scope
        );
        $auth_code->generateValue();
        $before = DB::table('oauth2_refresh_token')->count();
        $state = $this->deadlockOnceOnInsertOf(RefreshTokenDB::class);
        $this->turnOffRefreshTokensBeforeTheRetry($client->getId());

        // the offline access is granted on the first consent
        $token = App::make(ITokenService::class)->createAccessToken($auth_code);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame($before, DB::table('oauth2_refresh_token')->count());
        $this->assertNull($token->getRefreshToken(), 'the refresh token of the rolled back attempt was returned');
    }

    public function testACodeIssuedToAClientIsSentWhenRetriedAfterTheMailWasBuilt(): void
    {
        $client = $this->reloadedClient();
        $state = $this->deadlockOnceAfterFlush(fn(UnitOfWork $uow) => !empty(array_filter(
            $uow->getScheduledEntityInsertions(),
            fn(object $entity) => $entity instanceof OAuth2OTP
        )));

        $this->emitCode(self::USER_EMAIL, $client);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        Mail::assertQueued(OAuth2PasswordlessOTPMail::class, 1);
    }

    public function testACodeRequestedByAClientIsSentWhenRetriedAfterTheMailWasBuilt(): void
    {
        $client = $this->reloadedClient();
        $state = $this->deadlockOnceAfterFlush(fn(UnitOfWork $uow) => !empty(array_filter(
            $uow->getScheduledEntityInsertions(),
            fn(object $entity) => $entity instanceof OAuth2OTP
        )));

        App::make(ITokenService::class)->createOTPFromRequest($this->passwordlessRequest(), $client);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        Mail::assertQueued(OAuth2PasswordlessOTPMail::class, 1);
    }

    public function testATokenIsIssuedForACodeWhenRetriedAfterItWasBuilt(): void
    {
        $code = $this->emitCode(self::USER_EMAIL, $this->client());
        $otp = $this->claim(self::USER_EMAIL, $code);
        $client = $this->client();
        $before = DB::table('oauth2_access_token')->count();
        // the flush that stores the token, what the closure does after it has already run once
        $state = $this->deadlockOnceAfterFlush(fn(UnitOfWork $uow) => !empty(array_filter(
            $uow->getScheduledEntityInsertions(),
            fn(object $entity) => $entity instanceof AccessTokenDB
        )));

        $token = App::make(ITokenService::class)->createAccessTokenFromOTP($otp, $client);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame($before + 1, DB::table('oauth2_access_token')->count());
        $this->assertSame($otp->getUserId(), App::make(ITokenService::class)->getAccessToken($token->getValue())->getUserId());
    }

    public function testARefreshTokenIsCountedOnceWhenItsTransactionIsRetried(): void
    {
        $scope = 'openid ' . OAuth2Protocol::OfflineAccess_Scope;
        $id = $this->client()->getId();
        DB::table('oauth2_client')->where('id', $id)->update(['use_refresh_token' => 1]);
        EntityManager::clear();
        $client = EntityManager::getRepository(Client::class)->find($id);
        $client_id = $client->getClientId();
        $code = App::make(ITokenService::class)->createOTPFromPayload([
            'connection' => OAuth2Protocol::OAuth2PasswordlessConnectionEmail,
            'send'       => OAuth2Protocol::OAuth2PasswordlessSendCode,
            'email'      => self::USER_EMAIL,
            'scope'      => $scope,
        ], $client)->getValue();
        $otp = OAuth2OTP::fromParams(self::USER_EMAIL, OAuth2Protocol::OAuth2PasswordlessConnectionEmail, $code, $scope);
        $client = EntityManager::getRepository(Client::class)->find($id);
        $state = $this->deadlockOnceOnInsertOf(RefreshTokenDB::class);

        App::make(ITokenService::class)->createAccessTokenFromOTP($otp, $client);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $cache = App::make(ICacheService::class);
        $this->assertEquals(1, $cache->getSingleValue($client_id . TokenService::ClientRefreshTokensQty));
        $this->assertEquals(1, $cache->getSingleValue($client_id . TokenService::ClientAccessTokensQty));
    }

    public function testANewUserIsRegisteredByARetriedLoginWhileSomeoneIsSignedIn(): void
    {
        $email = 'signed.in.newcomer@nomail.test';
        $code = $this->emitCode($email);
        Auth::login($this->user());
        $state = $this->deadlockOnceOnUpdateOf(OAuth2OTP::class);

        App::make(IAuthService::class)->loginWithOTP($this->claim($email, $code));

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, DB::table('users')->where('email', $email)->count());
        $this->assertCodeRedeemed($code);
        $this->assertSame($email, Auth::user()->getEmail());
    }

    public static function userCommands(): array
    {
        return [['idp:create-raw-user'], ['idp:create-super-admin']];
    }

    #[DataProvider('userCommands')]
    public function testAUserCreatedByACommandIsWelcomed(string $command): void
    {
        $email = 'from.a.command@nomail.test';

        $this->assertSame(0, Artisan::call($command, ['email' => $email, 'password' => '1Qaz2wsx!9']));

        Mail::assertQueued(WelcomeNewUserEmail::class, fn(WelcomeNewUserEmail $mail) => $mail->user_email === $email);
        Bus::assertDispatchedTimes(PublishUserCreated::class, 1);
    }

    #[DataProvider('userCommands')]
    public function testAUserIsCreatedByARetriedCommand(string $command): void
    {
        $email = 'retried.command@nomail.test';
        $state = $this->deadlockOnceOnInsertOf(User::class);

        $this->assertSame(0, Artisan::call($command, ['email' => $email, 'password' => '1Qaz2wsx!9']));

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, DB::table('users')->where('email', $email)->count());
        Mail::assertQueued(WelcomeNewUserEmail::class, 1);
    }

    public function testTheTestClientCommandSurvivesARetry(): void
    {
        // the seeder registers the client of the command, which would then create nothing
        DB::table('oauth2_client')
            ->where('client_id', '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client')
            ->update(['client_id' => 'moved.out.of.the.way']);
        EntityManager::clear();
        $state = $this->deadlockOnceOnInsertOf(User::class);

        $this->assertSame(0, Artisan::call('idp:create-oauth2-test-client'), Artisan::output());

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, DB::table('oauth2_client')
            ->join('users', 'users.id', '=', 'oauth2_client.user_id')
            ->where('oauth2_client.client_id', '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client')
            ->count(), 'the client has no stored owner');
    }

    private function user(): User
    {
        return EntityManager::getRepository(User::class)->getByEmailOrName(self::USER_EMAIL);
    }

    private function client(): Client
    {
        foreach (EntityManager::getRepository(Client::class)->findAll() as $client) {
            if ($client->getApplicationType() !== IClient::ApplicationType_Web_App) continue;
            $client->enablePasswordless();
            EntityManager::flush();
            return $client;
        }
        $this->fail('no web application client was seeded');
    }

    /**
     * A client with nothing loaded yet: the seeder leaves its scopes initialized, which would hide
     * that they cannot be read from a discarded entity manager.
     */
    private function reloadedClient(): Client
    {
        $id = $this->client()->getId();
        EntityManager::clear();
        return EntityManager::getRepository(Client::class)->find($id);
    }

    private function passwordlessRequest(): OAuth2PasswordlessAuthenticationRequest
    {
        return new OAuth2PasswordlessAuthenticationRequest(new OAuth2AuthorizationRequest(new OAuth2Message([
            OAuth2Protocol::OAuth2PasswordlessConnection => OAuth2Protocol::OAuth2PasswordlessConnectionEmail,
            OAuth2Protocol::OAuth2PasswordlessSend       => OAuth2Protocol::OAuth2PasswordlessSendCode,
            OAuth2Protocol::OAuth2PasswordlessEmail      => self::USER_EMAIL,
            OAuth2Protocol::OAuth2Protocol_Scope         => 'openid',
        ])));
    }

    /**
     * Between the rollback and the retry: during an attempt the row of the client is locked.
     */
    private function turnOffRefreshTokensBeforeTheRetry(int $client_id): void
    {
        Log::listen(function (MessageLogged $log) use ($client_id): void {
            if (str_contains($log->message, 'reconnectable error'))
                DB::table('oauth2_client')->where('id', $client_id)->update(['use_refresh_token' => 0]);
        });
    }

    private function updateUserRow(int $id, array $values): void
    {
        DB::table('users')->where('id', $id)->update($values);
        EntityManager::clear();
    }

    private function emitCode(string $email, ?Client $client = null, string $scope = 'openid'): string
    {
        $code = App::make(ITokenService::class)->createOTPFromPayload([
            'connection' => OAuth2Protocol::OAuth2PasswordlessConnectionEmail,
            'send'       => OAuth2Protocol::OAuth2PasswordlessSendCode,
            'email'      => $email,
            'scope'      => $scope,
        ], $client)->getValue();
        Bus::fake([AddUserAction::class, PublishUserCreated::class, PublishUserUpdated::class]);
        return $code;
    }

    private function claim(string $email, string $code, string $scope = 'openid'): OAuth2OTP
    {
        return OAuth2OTP::fromParams($email, OAuth2Protocol::OAuth2PasswordlessConnectionEmail, $code, $scope);
    }

    private function assertCodeRedeemed(string $code): void
    {
        $this->assertNotNull(DB::table('oauth2_otp')->where('value', $code)->value('redeemed_at'), 'the code was not redeemed');
    }
}
