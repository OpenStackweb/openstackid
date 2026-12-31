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

use App\Mail\OAuth2ClientLocked;
use Services\SecurityPolicies\AbstractBlacklistSecurityPolicy;
use Auth\User;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Session;
use jwk\JSONWebKeyPublicKeyUseValues;
use jwk\JSONWebKeyTypes;
use jwa\JSONWebSignatureAndEncryptionAlgorithms;
use LaravelDoctrine\ORM\Facades\EntityManager;
use libs\utils\ITransactionService;
use Models\BannedIP;
use Models\OAuth2\Client;
use Models\OAuth2\ClientPublicKey;
use OAuth2\Models\IClient;
use OAuth2\Services\IClientPublicKeyService;
use OAuth2\Services\IClientService;
use PHPUnit\Framework\Attributes\DataProvider;
use Services\SecurityPolicies\BlacklistSecurityPolicy;
use Tests\Concerns\InjectsDeadlock;
use Utils\Services\IBannedIPService;

/**
 * OAuth2 clients when their transaction is retried: the signed in user, recorded as their owner or
 * editor, is held by the session guard since before the transaction.
 */
final class TransactionRetryClientsTest extends OpenStackIDBaseTestCase
{
    use InjectsDeadlock;

    private const USER_EMAIL = 'sebastian@tipit.net';

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        Session::start();
        App::make(ITransactionService::class)->transaction(fn() => null);
        Mail::fake();
    }

    public function testAClientIsCreatedByARetriedTransaction(): void
    {
        $user = $this->signIn();
        $state = $this->deadlockOnceOnInsertOf(Client::class);

        $client = App::make(IClientService::class)->create([
            'app_name'         => 'retried_app',
            'app_description'  => 'retried app',
            'application_type' => IClient::ApplicationType_Web_App,
        ]);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $row = DB::table('oauth2_client')->where('id', $client->getId())->first();
        $this->assertSame($user->getId(), (int) $row->user_id);
    }

    public static function changes(): array
    {
        return [
            'update' => [fn(IClientService $s, int $id) => $s->update($id, [
                'app_name' => 'renamed_app', 'application_type' => IClient::ApplicationType_Web_App]),
                ['app_name' => 'renamed_app']],
            'regenerate secret' => [fn(IClientService $s, int $id) => $s->regenerateClientSecret($id), []],
            'lock'              => [fn(IClientService $s, int $id) => $s->lockClient($id), ['locked' => 1]],
            'unlock'            => [fn(IClientService $s, int $id) => $s->unlockClient($id), ['locked' => 0]],
            'deactivate'        => [fn(IClientService $s, int $id) => $s->activateClient($id, false), ['active' => 0]],
            'refresh tokens'    => [fn(IClientService $s, int $id) => $s->setRefreshTokenUsage($id, false), ['use_refresh_token' => 0]],
            'rotation'          => [fn(IClientService $s, int $id) => $s->setRotateRefreshTokenPolicy($id, false), ['rotate_refresh_token' => 0]],
        ];
    }

    #[DataProvider('changes')]
    public function testAClientChangeIsStoredByARetriedTransaction(\Closure $change, array $expected): void
    {
        $id = $this->prepareClient(['app_type' => IClient::ApplicationType_Web_App]);
        $user = $this->signIn();
        $state = $this->deadlockOnceOnUpdateOf(Client::class);

        $change(App::make(IClientService::class), $id);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $row = DB::table('oauth2_client')->where('id', $id)->first();
        $this->assertSame($user->getId(), (int) $row->edited_by_id);
        foreach ($expected as $column => $value) {
            $this->assertEquals($value, $row->$column, $column);
        }
    }

    public function testTheOwnerOfALockedClientIsMailedOnce(): void
    {
        $id = $this->prepareClient();
        $this->signIn();
        $state = $this->deadlockOnceOnUpdateOf(Client::class);

        App::make(IClientService::class)->lockClient($id);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        Mail::assertQueued(OAuth2ClientLocked::class, 1);
    }

    public static function scopeChanges(): array
    {
        return ['add' => [true], 'remove' => [false]];
    }

    #[DataProvider('scopeChanges')]
    public function testAClientScopeChangeIsStoredByARetriedTransaction(bool $add): void
    {
        $id = $this->prepareClient();
        $scope_id = (int) DB::table('oauth2_api_scope')->where('name', 'profile')->value('id');
        $this->assertGreaterThan(0, $scope_id);
        DB::table('oauth2_client_api_scope')->where(['client_id' => $id, 'scope_id' => $scope_id])->delete();
        if (!$add) DB::table('oauth2_client_api_scope')->insert(['client_id' => $id, 'scope_id' => $scope_id]);
        EntityManager::clear();
        $this->signIn();
        $state = $this->deadlockOnceOnUpdateOf(Client::class);
        $service = App::make(IClientService::class);

        $add ? $service->addClientScope($id, $scope_id) : $service->deleteClientScope($id, $scope_id);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame((int) $add, DB::table('oauth2_client_api_scope')->where(['client_id' => $id, 'scope_id' => $scope_id])->count());
    }

    public function testAPublicKeyIsStoredByARetriedTransaction(): void
    {
        $id = $this->prepareClient();
        $this->signIn();
        $pem = openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 2048]))['key'];
        $state = $this->deadlockOnceOnInsertOf(ClientPublicKey::class);

        $key = App::make(IClientPublicKeyService::class)->create([
            'owner_id'    => $id,
            'kid'         => 'retried key',
            'pem_content' => $pem,
            'usage'       => JSONWebKeyPublicKeyUseValues::Signature,
            'type'        => JSONWebKeyTypes::RSA,
            'alg'         => JSONWebSignatureAndEncryptionAlgorithms::RS512,
            'active'      => false,
            'valid_from'  => '01/01/2016',
            'valid_to'    => '01/15/2016',
        ]);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, DB::table('oauth2_asymmetric_keys')->where('id', $key->getId())->count());
    }

    public function testAnAddressBannedWhileSignedInIsStoredByARetriedTransaction(): void
    {
        $user = $this->signIn();
        $state = $this->deadlockOnceOnInsertOf(BannedIP::class);
        $policy = App::make(BlacklistSecurityPolicy::class);

        (new \ReflectionMethod(AbstractBlacklistSecurityPolicy::class, 'createBannedIP'))->invoke($policy, 1, 'RetriedException');

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, DB::table('banned_ips')->where(['exception_type' => 'RetriedException', 'user_id' => $user->getId()])->count());
    }

    public function testAnAddressBannedAgainWhileSignedInIsStoredByARetriedTransaction(): void
    {
        $user = $this->signIn();
        $policy = App::make(BlacklistSecurityPolicy::class);
        (new \ReflectionMethod(AbstractBlacklistSecurityPolicy::class, 'createBannedIP'))->invoke($policy, 1, 'FirstException');
        DB::table('banned_ips')->where('exception_type', 'FirstException')->update(['user_id' => null]);
        EntityManager::clear();
        $user = $this->signIn();
        $state = $this->deadlockOnceOnUpdateOf(BannedIP::class);

        App::make(IBannedIPService::class)->add(2, 'SecondException');

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, DB::table('banned_ips')->where(['exception_type' => 'SecondException', 'user_id' => $user->getId()])->count());
    }

    /** The session guard holds the instance of the current EntityManager, as on a request. */
    private function signIn(): User
    {
        $user = EntityManager::getRepository(User::class)->getByEmailOrName(self::USER_EMAIL);
        $this->be($user);
        return $user;
    }

    /** The seeded test client, in a state every change of the tests differs from. */
    private function prepareClient(array $expect = []): int
    {
        $id = (int) DB::table('oauth2_client')->where('app_name', 'oauth2_test_app')->value('id');
        DB::table('oauth2_client')->where('id', $id)->update([
            'application_type'     => IClient::ApplicationType_Web_App,
            'edited_by_id'         => null,
            'locked'               => 0,
            'active'               => 1,
            'use_refresh_token'    => 1,
            'rotate_refresh_token' => 1,
        ]);
        EntityManager::clear();
        return $id;
    }
}
