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

use App\Models\Utils\BaseEntity;
use App\Repositories\DoctrineClientPublicKeyRepository;
use Closure;
use Doctrine\DBAL\TransactionIsolationLevel;
use DateTime;
use DateTimeZone;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use jwa\JSONWebSignatureAndEncryptionAlgorithms;
use jwk\JSONWebKeyPublicKeyUseValues;
use jwk\JSONWebKeyTypes;
use LaravelDoctrine\ORM\Facades\EntityManager;
use LaravelDoctrine\ORM\Facades\Registry;
use models\exceptions\EntityNotFoundException;
use models\exceptions\ValidationException;
use Models\OAuth2\ApiScope;
use Models\OAuth2\ApiScopeGroup;
use Models\OAuth2\AsymmetricKey;
use Models\OAuth2\Client;
use Models\OAuth2\ClientPublicKey;
use OAuth2\Models\IClient;
use OAuth2\OAuth2Protocol;
use OAuth2\Repositories\IClientPublicKeyRepository;
use OAuth2\Services\IServiceClientRegistrationService;
use phpseclib3\Crypt\PublicKeyLoader;
use libs\utils\ITransactionService;
use Utils\Exceptions\UnacquiredLockException;
use Utils\Services\ILockManagerService;

/**
 * Class ServiceClientRegistrationServiceTest
 * The policy of the service-client API, exercised through the service against the seeded database:
 * the seeded SERVICE client (oauth2.service) is the calling service.
 * @package Tests
 */
final class ServiceClientRegistrationServiceTest extends OpenStackIDBaseTestCase
{
    private const CallerClientId  = '11z87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';
    // a console (web app) client of the test seed
    private const ConsoleClientId = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';

    private const AllowedScopes = ['groups/read-all', 'users-read-all', 'http://localhost/api/read'];

    private const OwnerScopeGroup = 'service clients test owner group';

    private IServiceClientRegistrationService $service;

    /** @var string[] name => public key PEM (PKCS8) */
    private static array $public_keys = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        foreach (['sign_a' => 2048, 'sign_b' => 2048, 'weak' => 1024] as $name => $bits) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]);
            self::$public_keys[$name] = openssl_pkey_get_details($key)['key'];
        }
    }

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        Config::set('oauth2.service_clients.allowed_scopes', [self::CallerClientId => self::AllowedScopes]);
        Config::set('oauth2.service_clients.public_key_lifetime_years', 10);
        // users-read-all is assigned by groups in the seed: the caller's owner gets it from an
        // active scope group, as the console requires to add it to a client
        $group = new ApiScopeGroup();
        $group->setName(self::OwnerScopeGroup);
        $group->setActive(true);
        $group->addScope(EntityManager::getRepository(ApiScope::class)->findOneBy(['name' => 'users-read-all']));
        $group->addUser($this->caller()->getOwner());
        EntityManager::persist($group);
        EntityManager::flush();
        EntityManager::clear();
        $this->service = App::make(IServiceClientRegistrationService::class);
    }

    private function payload(string $key = 'sign_a', array $overrides = []): array
    {
        return array_merge([
            'app_name'       => 'sign-42',
            'public_key_pem' => self::$public_keys[$key],
            'scopes'         => ['groups/read-all', 'users-read-all'],
        ], $overrides);
    }

    private function clientCount(): int
    {
        return intval(DB::table('oauth2_client')->count());
    }

    private function findClient(string $client_id): ?Client
    {
        EntityManager::clear();
        return EntityManager::getRepository(Client::class)->findOneBy(['client_id' => $client_id]);
    }

    private function caller(): Client
    {
        return EntityManager::getRepository(Client::class)->findOneBy(['client_id' => self::CallerClientId]);
    }

    private function scopeNames(Client $client): array
    {
        $names = DB::table('oauth2_client_api_scope')
            ->join('oauth2_api_scope', 'oauth2_api_scope.id', '=', 'oauth2_client_api_scope.scope_id')
            ->where('oauth2_client_api_scope.client_id', $client->getId())
            ->pluck('oauth2_api_scope.name')->all();
        sort($names);
        return $names;
    }

    private function assertRejected(array $payload, string $caller_client_id = self::CallerClientId): void
    {
        $before = $this->clientCount();
        try {
            $this->service->register($caller_client_id, $payload);
            $this->fail('the registration was expected to be rejected');
        } catch (ValidationException $ex) {
            $this->assertNotEmpty($ex->getMessage());
        }
        $this->assertSame($before, $this->clientCount(), 'a rejected registration must not leave a client behind');
    }

    public function testRegisterCreatesAServiceClientWithExactlyTheRequestedScopes(): void
    {
        $before = $this->clientCount();

        $result = $this->service->register(self::CallerClientId, $this->payload());

        $this->assertTrue($result->wasCreated());
        $this->assertSame($before + 1, $this->clientCount());

        $client = $this->findClient($result->getClient()->getClientId());
        $caller = $this->caller();
        $this->assertNotNull($client);
        $this->assertSame('sign-42', $client->getApplicationName());
        $this->assertSame(IClient::ApplicationType_Service, $client->getApplicationType());
        $this->assertSame(IClient::ClientType_Confidential, $client->getClientType());
        $auth_info = $client->getTokenEndpointAuthInfo();
        $this->assertSame(OAuth2Protocol::TokenEndpoint_AuthMethod_PrivateKeyJwt, $auth_info->getAuthenticationMethod());
        $this->assertSame('RS256', $auth_info->getSigningAlgorithm()->getName());
        $this->assertTrue($client->isActive());
        $this->assertSame($caller->getOwner()->getId(), $client->getOwner()->getId());
        $this->assertTrue($client->wasCreatedBy($caller));
        // only what was asked: no openid / offline_access from the default scopes
        $this->assertSame(['groups/read-all', 'users-read-all'], $this->scopeNames($client));

        $keys = $client->getPublicKeys();
        $this->assertCount(1, $keys);
        /** @var ClientPublicKey $key */
        $key = $keys[0];
        $this->assertSame('sign-42', $key->getKeyId());
        $this->assertSame('RSA', $key->getType());
        $this->assertSame('sig', $key->getUse());
        $this->assertSame('RS256', $key->getAlgName());
        $this->assertTrue($key->isActive());
        $expected_valid_to = (new DateTime('now', new DateTimeZone('UTC')))->modify('+10 years');
        $this->assertLessThan(120, abs($key->getValidTo()->getTimestamp() - $expected_valid_to->getTimestamp()));
        $this->assertLessThanOrEqual(time(), $key->getValidFrom()->getTimestamp());
    }

    public function testRegisterUsesTheGivenKidAndAlgorithm(): void
    {
        $result = $this->service->register(self::CallerClientId, $this->payload('sign_a', ['kid' => 'sign-42-key', 'alg' => 'PS256']));

        $client = $this->findClient($result->getClient()->getClientId());
        $this->assertSame('PS256', $client->getTokenEndpointAuthInfo()->getSigningAlgorithm()->getName());
        $key = $client->getPublicKeys()[0];
        $this->assertSame('sign-42-key', $key->getKeyId());
        $this->assertSame('PS256', $key->getAlgName());
    }

    public function testRegisterKeepsAKidAndAnApplicationNameOfZero(): void
    {
        $result = $this->service->register(self::CallerClientId, $this->payload('sign_a', ['app_name' => '0', 'kid' => '0']));

        $client = $this->findClient($result->getClient()->getClientId());
        $this->assertSame('0', $client->getApplicationName());
        $this->assertSame('0', $client->getPublicKeys()[0]->getKeyId());
    }

    public function testRegisterRejectsACallerWithoutAnAllowedList(): void
    {
        Config::set('oauth2.service_clients.allowed_scopes', []);
        $this->assertRejected($this->payload());
    }

    public function testRegisterRejectsAnInactiveCaller(): void
    {
        $this->caller()->setActive(false);
        EntityManager::flush();
        $this->assertRejected($this->payload());
    }

    public function testRegisterRejectsALockedCaller(): void
    {
        $this->caller()->setLocked(true);
        EntityManager::flush();
        $this->assertRejected($this->payload());
    }

    public function testRegisterRejectsACallerWithoutAnOwner(): void
    {
        DB::table('oauth2_client')->where('client_id', self::CallerClientId)->update(['user_id' => null]);
        EntityManager::clear();
        $this->assertRejected($this->payload());
    }

    public function testRegisterRejectsAScopeOutsideTheCallersList(): void
    {
        $this->assertRejected($this->payload('sign_a', ['scopes' => ['groups/read-all', 'users/write']]));
    }

    public function testRegisterRejectsASystemScopeEvenWhenListed(): void
    {
        $this->assertRejected($this->payload('sign_a', ['scopes' => ['http://localhost/api/read']]));
    }

    public function testRegisterRejectsAnUnknownScopeEvenWhenListed(): void
    {
        Config::set('oauth2.service_clients.allowed_scopes', [self::CallerClientId => ['groups/read-all', 'does/not-exist']]);
        $this->assertRejected($this->payload('sign_a', ['scopes' => ['does/not-exist']]));
    }

    public function testRegisterRejectsAGroupScopeTheOwnerDoesNotGetFromAnActiveGroup(): void
    {
        DB::table('oauth2_api_scope_group')->where('name', self::OwnerScopeGroup)->update(['active' => false]);
        EntityManager::clear();
        $before = $this->clientCount();
        try {
            $this->service->register(self::CallerClientId, $this->payload());
            $this->fail('the registration was expected to be rejected');
        } catch (ValidationException $ex) {
            $this->assertSame('scope users-read-all is not allowed for the owner of the calling client.', $ex->getMessage());
        }
        $this->assertSame($before, $this->clientCount());
    }

    public function testRegisterRejectsAnInvalidOrWeakKey(): void
    {
        $this->assertRejected($this->payload('sign_a', ['public_key_pem' => "-----BEGIN PUBLIC KEY-----\nnot a key\n-----END PUBLIC KEY-----"]));
        $this->assertRejected($this->payload('weak'));
    }

    public function testRegisterRejectsAPrivateKey(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($key, $private_pem);
        $this->assertRejected($this->payload('sign_a', ['public_key_pem' => $private_pem]));
    }

    public function testRegisterRejectsAnUnsupportedAlgorithm(): void
    {
        $this->assertRejected($this->payload('sign_a', ['alg' => 'HS256']));
    }

    public function testRegisterRejectsAKeyOfAConsoleClient(): void
    {
        $console_key = EntityManager::getRepository(ClientPublicKey::class)->findOneBy(['kid' => 'public_key_1']);
        $this->assertNotNull($console_key);
        Config::set('oauth2.service_clients.allowed_scopes', [self::CallerClientId => self::AllowedScopes]);
        $this->assertRejected($this->payload('sign_a', ['public_key_pem' => $console_key->getPublicKeyPEM()]));
    }

    public function testRegisterRejectsAConsoleKeyStoredAsPKCS1WhenItComesAsPKCS8(): void
    {
        // the console stores the PEM as pasted; this is the PKCS1 form `openssl rsa -RSAPublicKey_out` prints
        $pkcs1 = str_replace("\r\n", "\n", PublicKeyLoader::load(self::$public_keys['sign_b'])->toString('PKCS1'));
        $this->assertStringStartsWith('-----BEGIN RSA PUBLIC KEY-----', $pkcs1);
        $console_client = EntityManager::getRepository(Client::class)->findOneBy(['client_id' => self::ConsoleClientId]);
        $utc = new DateTimeZone('UTC');
        $console_client->addPublicKey(ClientPublicKey::buildFromPEM(
            'console_pkcs1',
            JSONWebKeyTypes::RSA,
            JSONWebKeyPublicKeyUseValues::Signature,
            $pkcs1,
            JSONWebSignatureAndEncryptionAlgorithms::RS256,
            true,
            new DateTime('-1 day', $utc),
            new DateTime('+30 days', $utc)
        ));
        EntityManager::flush();

        // the same key, as PKCS8 (BEGIN PUBLIC KEY)
        $before = $this->clientCount();
        try {
            $this->service->register(self::CallerClientId, $this->payload('sign_b'));
            $this->fail('the registration was expected to be rejected');
        } catch (ValidationException $ex) {
            $this->assertSame('public key already exists on another client.', $ex->getMessage());
        }
        $this->assertSame($before, $this->clientCount());
    }

    public function testRegisterRejectsATakenApplicationName(): void
    {
        $this->assertRejected($this->payload('sign_a', ['app_name' => 'oauth2_test_app']));
    }

    public function testRegisterTwiceWithTheSameKeyReturnsTheSameClient(): void
    {
        $first = $this->service->register(self::CallerClientId, $this->payload());
        $count = $this->clientCount();

        // same key, other formatting (CRLF line breaks, surrounding blanks)
        $reformatted = "\r\n " . str_replace("\n", "\r\n", self::$public_keys['sign_a']) . " \r\n";
        $second = $this->service->register(self::CallerClientId, $this->payload('sign_a', ['public_key_pem' => $reformatted]));

        $this->assertTrue($first->wasCreated());
        $this->assertFalse($second->wasCreated());
        $this->assertSame($first->getClient()->getClientId(), $second->getClient()->getClientId());
        $this->assertSame($count, $this->clientCount());
    }

    public function testRegisterAgainAfterThePolicyChangedReturnsTheExistingClient(): void
    {
        $first = $this->service->register(self::CallerClientId, $this->payload());
        $count = $this->clientCount();

        // users-read-all is no longer in the caller's list
        Config::set('oauth2.service_clients.allowed_scopes', [self::CallerClientId => ['groups/read-all']]);
        $second = $this->service->register(self::CallerClientId, $this->payload());

        // the caller's list is gone
        Config::set('oauth2.service_clients.allowed_scopes', []);
        $third = $this->service->register(self::CallerClientId, $this->payload());

        foreach ([$second, $third] as $repeat) {
            $this->assertFalse($repeat->wasCreated());
            $this->assertSame($first->getClient()->getClientId(), $repeat->getClient()->getClientId());
        }
        $this->assertSame($count, $this->clientCount());
        $this->assertSame(['groups/read-all', 'users-read-all'], $this->scopeNames($this->findClient($first->getClient()->getClientId())));
    }

    public function testRegisterSucceedsWhenTheTransactionRunsOnANewEntityManager(): void
    {
        // the transaction service replaces a closed entity manager (a lost connection, a deadlock)
        // before it retries, so the retry runs on a new one
        $tx_service = App::make(ITransactionService::class);
        $this->app->instance(ITransactionService::class, new class($tx_service) implements ITransactionService {
            public function __construct(private readonly ITransactionService $inner) { }
            public function transaction(
                Closure $callback,
                int|TransactionIsolationLevel $isolationLevel = TransactionIsolationLevel::READ_COMMITTED
            )
            {
                Registry::resetManager(BaseEntity::EntityManager);
                return $this->inner->transaction($callback, $isolationLevel);
            }
            public function afterCommit(Closure $callback): void { $this->inner->afterCommit($callback); }
        });
        $this->app->forgetInstance(IServiceClientRegistrationService::class);
        $service = App::make(IServiceClientRegistrationService::class);
        $before = $this->clientCount();

        $result = $service->register(self::CallerClientId, $this->payload());

        $this->assertTrue($result->wasCreated());
        $this->assertSame($before + 1, $this->clientCount());
        $this->assertTrue($this->findClient($result->getClient()->getClientId())->wasCreatedBy($this->caller()));
    }

    public function testRegisterWhileAnotherRegistrationHoldsTheLockAsksToRetryAndWritesNothing(): void
    {
        // another request for the same key holds the registration lock
        $this->app->instance(ILockManagerService::class, new class implements ILockManagerService {
            public function acquireLock($name, $lifetime = 3600) { throw new UnacquiredLockException($name); }
            public function releaseLock($name) { }
            public function lock($name, Closure $callback, $lifetime = 3600) { throw new UnacquiredLockException($name); }
        });
        $this->app->forgetInstance(IServiceClientRegistrationService::class);
        $service = App::make(IServiceClientRegistrationService::class);
        $before = $this->clientCount();

        try {
            $service->register(self::CallerClientId, $this->payload());
            $this->fail('the registration was expected to be rejected');
        } catch (ValidationException $ex) {
            $this->assertStringContainsString('retry', $ex->getMessage());
        }
        $this->assertSame($before, $this->clientCount());
    }

    /**
     * A service whose key lookup misses every committed key: what a registration sees when it looked the
     * key up before another registration of that key committed, after the key's lock expired.
     */
    private function serviceThatMissesCommittedKeys(): IServiceClientRegistrationService
    {
        $this->app->instance(IClientPublicKeyRepository::class, new class(
            EntityManager::getFacadeRoot(),
            EntityManager::getClassMetadata(ClientPublicKey::class)
        ) extends DoctrineClientPublicKeyRepository {
            public function getByPEM(string $pem): ?AsymmetricKey { return null; }
        });
        $this->app->forgetInstance(IServiceClientRegistrationService::class);
        return App::make(IServiceClientRegistrationService::class);
    }

    public function testRegisterThatMissedAConcurrentRegistrationOfItsKeyReturnsThatClient(): void
    {
        $first = $this->service->register(self::CallerClientId, $this->payload());
        $count = $this->clientCount();

        // its app_name check also ran before the other registration committed
        $second = $this->serviceThatMissesCommittedKeys()
            ->register(self::CallerClientId, $this->payload('sign_a', ['app_name' => 'sign-42-retry']));

        $this->assertFalse($second->wasCreated());
        $this->assertSame($first->getClient()->getClientId(), $second->getClient()->getClientId());
        $this->assertSame($count, $this->clientCount());
    }

    public function testRegisterThatMissedAnotherCallersRegistrationOfItsKeyIsRejected(): void
    {
        $this->service->register(self::CallerClientId, $this->payload());
        Config::set('oauth2.service_clients.allowed_scopes', [
            self::CallerClientId  => self::AllowedScopes,
            self::ConsoleClientId => self::AllowedScopes,
        ]);
        $count = $this->clientCount();

        try {
            $this->serviceThatMissesCommittedKeys()
                ->register(self::ConsoleClientId, $this->payload('sign_a', ['app_name' => 'sign-43']));
            $this->fail('the registration was expected to be rejected');
        } catch (ValidationException $ex) {
            $this->assertSame('public key already exists on another client.', $ex->getMessage());
        }
        $this->assertSame($count, $this->clientCount());
    }

    public function testRegisterWithTheKeyOfAnotherCallersClientIsRejected(): void
    {
        $this->service->register(self::CallerClientId, $this->payload());
        Config::set('oauth2.service_clients.allowed_scopes', [
            self::CallerClientId  => self::AllowedScopes,
            self::ConsoleClientId => self::AllowedScopes,
        ]);
        $this->assertRejected($this->payload('sign_a', ['app_name' => 'sign-43']), self::ConsoleClientId);
    }

    public function testRevokeDeletesTheCallersClientAndItsKeys(): void
    {
        $client_id = $this->service->register(self::CallerClientId, $this->payload())->getClient()->getClientId();
        $id = $this->findClient($client_id)->getId();
        $before = $this->clientCount();

        $this->service->revoke(self::CallerClientId, $client_id);

        $this->assertNull($this->findClient($client_id));
        $this->assertSame($before - 1, $this->clientCount());
        $this->assertSame(0, intval(DB::table('oauth2_asymmetric_keys')->where('oauth2_client_id', $id)->count()));
    }

    public function testRevokeOfAConsoleClientIsRefusedAndDeletesNothing(): void
    {
        $this->assertRevokeRefused(self::CallerClientId, self::ConsoleClientId, ValidationException::class);
        $this->assertNotNull($this->findClient(self::ConsoleClientId));
    }

    public function testRevokeOfAnotherCallersClientIsRefusedAndDeletesNothing(): void
    {
        // also the case of a calling service whose client was replaced by a new one
        $client_id = $this->service->register(self::CallerClientId, $this->payload())->getClient()->getClientId();

        $this->assertRevokeRefused(self::ConsoleClientId, $client_id, ValidationException::class);
        $this->assertNotNull($this->findClient($client_id));
    }

    public function testRevokeAfterTheCreatorLinkWasLostIsRefusedAndKeepsTheClient(): void
    {
        $client_id = $this->service->register(self::CallerClientId, $this->payload())->getClient()->getClientId();
        // what ON DELETE SET NULL leaves when the creating client is deleted
        DB::table('oauth2_client')->where('client_id', $client_id)->update(['created_by_client_id' => null]);
        EntityManager::clear();

        $this->assertRevokeRefused(self::CallerClientId, $client_id, ValidationException::class);
        $this->assertNotNull($this->findClient($client_id));
    }

    public function testRevokeByAnInactiveCallerIsRefusedAndKeepsTheClient(): void
    {
        $client_id = $this->service->register(self::CallerClientId, $this->payload())->getClient()->getClientId();
        $this->caller()->setActive(false);
        EntityManager::flush();

        $this->assertRevokeRefused(self::CallerClientId, $client_id, ValidationException::class);
        $this->assertNotNull($this->findClient($client_id));
    }

    public function testRevokeByALockedCallerIsRefusedAndKeepsTheClient(): void
    {
        $client_id = $this->service->register(self::CallerClientId, $this->payload())->getClient()->getClientId();
        $this->caller()->setLocked(true);
        EntityManager::flush();

        $this->assertRevokeRefused(self::CallerClientId, $client_id, ValidationException::class);
        $this->assertNotNull($this->findClient($client_id));
    }

    public function testRevokeOfAnUnknownClientIsNotFound(): void
    {
        $this->assertRevokeRefused(self::CallerClientId, 'does-not-exist.openstack.client', EntityNotFoundException::class);
    }

    /**
     * @param class-string<\Exception> $expected
     */
    private function assertRevokeRefused(string $caller_client_id, string $client_id, string $expected): void
    {
        $before = $this->clientCount();
        try {
            $this->service->revoke($caller_client_id, $client_id);
            $this->fail('the revocation was expected to be refused');
        } catch (EntityNotFoundException | ValidationException $ex) {
            $this->assertInstanceOf($expected, $ex);
            $this->assertNotEmpty($ex->getMessage());
        }
        $this->assertSame($before, $this->clientCount());
    }
}
