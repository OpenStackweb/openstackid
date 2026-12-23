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

use Auth\Exceptions\AuthenticationInvalidPasswordAttemptException;
use Auth\Repositories\IUserRepository;
use Auth\User;
use Exception;
use OpenId\Services\IUserService;
use Services\SecurityPolicies\LockUserCounterMeasure;
use Services\SecurityPolicies\LockUserSecurityPolicy;
use Utils\Services\ISecurityPolicyCounterMeasure;
use Utils\Services\IServerConfigurationService;
use Models\OAuth2\Client;
use OAuth2\OAuth2Protocol;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LaravelDoctrine\ORM\Facades\EntityManager;
use libs\utils\ITransactionService;
use Utils\Services\UtilsServiceCatalog;

/**
 * A rolled back transaction clears the entity manager, so the user the session
 * guard already holds is no longer managed by it.
 */
final class ExceptionTrailAfterRollbackTest extends BrowserKitTestCase
{
    public function testTrackExceptionStoresTheSessionUserAfterARolledBackTransaction(): void
    {
        $user = EntityManager::getRepository(User::class)->getByEmailOrName('sebastian@tipit.net');
        $user_id = $user->getId();
        Auth::login($user);

        try {
            App::make(ITransactionService::class)->transaction(function () {
                throw new Exception('rolled back on purpose');
            });
        } catch (Exception $ex) {
            App::make(UtilsServiceCatalog::CheckPointService)->trackException($ex);
        }

        $this->assertSame(
            1,
            DB::table('user_exceptions_trail')->where('user_id', $user_id)->where('exception_type', Exception::class)->count(),
            'the trail must be stored with the user of the session'
        );
    }

    public function testWrongSingleUseCodeWithASessionAnswersTheOAuth2Error(): void
    {
        $client = EntityManager::getRepository(Client::class)->findAll()[0];
        $client->enablePasswordless();
        $client->setOtpLength(6);
        $client->setTokenEndpointAuthMethod(OAuth2Protocol::TokenEndpoint_AuthMethod_ClientSecretBasic);
        EntityManager::persist($client);
        EntityManager::flush();
        Auth::login(EntityManager::getRepository(User::class)->getByEmailOrName('sebastian@tipit.net'));

        $response = $this->action('POST', 'OAuth2\OAuth2ProviderController@token', [
            'grant_type' => OAuth2Protocol::OAuth2Protocol_GrantType_Passwordless,
            OAuth2Protocol::OAuth2PasswordlessConnection => OAuth2Protocol::OAuth2PasswordlessConnectionEmail,
            OAuth2Protocol::OAuth2PasswordlessEmail => 'test@test.com',
            OAuth2Protocol::OAuth2Protocol_ResponseType_OTP => '000000',
            OAuth2Protocol::OAuth2Protocol_Scope => 'openid',
        ], [], [], [], ['HTTP_Authorization' => 'Basic ' . base64_encode($client->getClientId() . ':' . $client->getClientSecret())]);

        $this->assertResponseStatus(400);
        $this->assertStringContainsString('invalid_grant', $response->getContent());
    }

    /**
     * A database failure while the counter is stored must reach the transaction that wraps it: a counter-measure
     * that logs it and returns lets that transaction commit as if the attempt had been stored.
     */
    public function testALockUserCounterMeasureDoesNotSwallowAFailureStoringTheAttempt(): void
    {
        $user = \Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn(7);
        $user->shouldReceive('getLoginFailedAttempt')->andReturn(0);
        $user->shouldReceive('isActive')->andReturn(true);

        $repository = \Mockery::mock(IUserRepository::class);
        $repository->shouldReceive('getById', 'getByIdExclusiveLock')->andReturn($user);

        $user_service = \Mockery::mock(IUserService::class);
        $user_service->shouldReceive('updateFailedLoginAttempts')->andThrow(new \RuntimeException('lock wait timeout'));

        $server_configuration = \Mockery::mock(IServerConfigurationService::class);
        $server_configuration->shouldReceive('getConfigValue')->with('MaxFailed.Login.Attempts')->andReturn(10);

        $tx_service = \Mockery::mock(ITransactionService::class);
        $tx_service->shouldReceive('transaction')->andReturnUsing(fn(\Closure $callback) => $callback($tx_service));
        $tx_service->shouldReceive('afterCommit')->andReturnUsing(fn(\Closure $callback) => $callback());

        $counter_measure = new LockUserCounterMeasure($repository, $user_service, $server_configuration, $tx_service);

        $this->expectException(\RuntimeException::class);
        $counter_measure->trigger(['user_id' => 7]);
    }

    public function testTheLockUserPolicyDoesNotSwallowAFailureOfItsCounterMeasure(): void
    {
        $counter_measure = \Mockery::mock(ISecurityPolicyCounterMeasure::class);
        $counter_measure->shouldReceive('trigger')->andThrow(new \RuntimeException('deadlock'));
        $policy = new LockUserSecurityPolicy();
        $policy->setCounterMeasure($counter_measure);

        $this->expectException(\RuntimeException::class);
        $policy->apply(new AuthenticationInvalidPasswordAttemptException(7, 'invalid login attempt'));
    }

    public function testAFailureStoringTheTrailDoesNotEscape(): void
    {
        $tx_service = \Mockery::mock(ITransactionService::class);
        $tx_service->shouldReceive('transaction')->once()->andThrow(new Exception('the database is gone'));
        $service = new \Services\Utils\CheckPointService(
            \Mockery::mock(\App\libs\Auth\Repositories\IUserExceptionTrailRepository::class),
            \Mockery::mock(\Auth\Repositories\IUserRepository::class),
            $tx_service
        );

        $service->trackException(new Exception('original failure'));

        $this->addToAssertionCount(1);
    }
}
