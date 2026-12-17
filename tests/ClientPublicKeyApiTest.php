<?php namespace Tests;
/**
* Copyright 2015 OpenStack Foundation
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
use DateTime;
use jwk\JSONWebKeyTypes;
use jwk\JSONWebKeyPublicKeyUseValues;
use Models\OAuth2\Client;
use Models\OAuth2\ClientPublicKey;
use jwa\JSONWebSignatureAndEncryptionAlgorithms;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Auth\User;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use TestKeys;
/**
 * Class ClientPublicKeyApiTest
 */
class ClientPublicKeyApiTest extends BrowserKitTestCase {

    private $current_realm;

    private $current_host;

    protected function prepareForTests():void
    {
        parent::prepareForTests();
        $this->withoutMiddleware();
        $this->current_realm = Config::get('app.url');
        $parts = parse_url($this->current_realm);
        $this->current_host = $parts['host'];
        //already logged user
        $user_repository = EntityManager::getRepository(User::class);
        $user = $user_repository->findOneBy(["identifier" => 'sebastian.marcet']);
        $this->be($user, 'web');
    }

    public function testCreate(){

        $client_id = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';
        $client = EntityManager::getRepository(Client::class)->findOneBy(['client_id' => $client_id]);

        $data =
        [
            'kid'         => 'test key',
            'pem_content' => TestKeys::$public_key2_pem,
            'usage'       => JSONWebKeyPublicKeyUseValues::Signature,
            'type'        => JSONWebKeyTypes::RSA,
            'active'      => false,
            'valid_from'  => '01/01/2016',
            'valid_to'    => '01/15/2016',
            'alg'         => JSONWebSignatureAndEncryptionAlgorithms::RS512,
        ];

        $response = $this->action("POST", "Api\\ClientPublicKeyApiController@_create",
            $wildcards = ['id' => $client->id],
            $data,
            [],
            []);

        $content       = $response->getContent();
        $json_response = json_decode($content);
        $this->assertResponseStatus(201);
        $this->assertTrue(isset($json_response->id) && !empty($json_response->id));

        $public_key = $client->getPublicKeyByIdentifier('test key');

        $this->assertTrue(!is_null($public_key) && $json_response->id === $public_key->getId());
    }

    public static function keysThatDoNotOverlap(): array
    {
        return [
            'another algorithm'         => [JSONWebSignatureAndEncryptionAlgorithms::RS256, '-1 day', '+30 days'],
            'after the active one ends' => [JSONWebSignatureAndEncryptionAlgorithms::RS512, '+60 days', '+90 days'],
        ];
    }

    /**
     * the seeded client already has an active RS512 signing key, valid from now to 31 days from now
     */
    #[DataProvider('keysThatDoNotOverlap')]
    public function testKeyIsCreatedActiveWhenItDoesNotOverlapWithAnActiveOne(string $alg, string $valid_from, string $valid_to): void
    {
        $this->assertTrue($this->createSigningKey('new key', $alg, $valid_from, $valid_to)->active);
    }

    public function testKeyIsCreatedInactiveWhenItOverlapsWithAnActiveOne(): void
    {
        $this->assertFalse($this->createSigningKey('new key', JSONWebSignatureAndEncryptionAlgorithms::RS512, '-1 day', '+30 days')->active);
    }

    public function testKeyIsCreatedInactiveWhenItOverlapsWithSeveralActiveOnes(): void
    {
        $second = $this->createSigningKey('second key', JSONWebSignatureAndEncryptionAlgorithms::RS512, '-1 day', '+30 days');
        $this->action('PUT', 'Api\\ClientPublicKeyApiController@_update',
            ['id' => $this->client()->getId(), 'public_key_id' => $second->id],
            ['id' => $second->id, 'active' => true]);
        $this->assertResponseStatus(201);
        $this->assertTrue($this->client()->getPublicKeyByIdentifier('second key')->isActive());

        $this->assertFalse($this->createSigningKey('third key', JSONWebSignatureAndEncryptionAlgorithms::RS512, '-1 day', '+30 days')->active);
    }

    public function testKeyOfAnotherClientCannotBeUpdated(): void
    {
        $key   = $this->client()->getPublicKeyByIdentifier('public_key_2');
        $other = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2.service']);

        $this->action('PUT', 'Api\\ClientPublicKeyApiController@_update',
            ['id' => $other->getId(), 'public_key_id' => $key->getId()],
            ['id' => $key->getId(), 'active' => false]);

        $this->assertResponseStatus(404);
        EntityManager::refresh($key);
        $this->assertTrue($key->isActive());
    }

    public function testKeyOfAnotherClientCannotBeDeleted(): void
    {
        $key_id = $this->client()->getPublicKeyByIdentifier('public_key_2')->getId();
        $other  = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2.service']);

        $this->action('DELETE', 'Api\\ClientPublicKeyApiController@_delete', ['id' => $other->getId(), 'public_key_id' => $key_id]);

        $this->assertResponseStatus(404);
        EntityManager::clear();
        $this->assertNotNull(EntityManager::find(ClientPublicKey::class, $key_id));
    }

    public function testKeyIsDeletedByItsOwner(): void
    {
        $key_id = $this->client()->getPublicKeyByIdentifier('public_key_2')->getId();

        $this->action('DELETE', 'Api\\ClientPublicKeyApiController@_delete', ['id' => $this->client()->getId(), 'public_key_id' => $key_id]);

        $this->assertResponseStatus(204);
        EntityManager::clear();
        $this->assertNull(EntityManager::find(ClientPublicKey::class, $key_id));
    }

    public function testExpiredFlagOfAKey(): void
    {
        $this->assertFalse($this->createSigningKey('current key', JSONWebSignatureAndEncryptionAlgorithms::RS256, '-1 day', '+30 days')->expired);
        $this->assertTrue($this->createSigningKey('old key', JSONWebSignatureAndEncryptionAlgorithms::RS256, '-30 days', '-10 days')->expired);
    }

    public function testKeyCanBeUsedUntilTheEndOfItsLastDay(): void
    {
        $key = $this->createSigningKey('last day key', JSONWebSignatureAndEncryptionAlgorithms::RS256, '-10 days', 'today');

        $this->assertEquals((new DateTime('today 23:59:59'))->getTimestamp(), $key->valid_to);
        $this->assertFalse($key->expired);
    }

    private function client(): Client
    {
        return EntityManager::getRepository(Client::class)->findOneBy(['client_id' => '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client']);
    }

    private function createSigningKey(string $kid, string $alg, string $valid_from, string $valid_to): object
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);

        $response = $this->action('POST', 'Api\\ClientPublicKeyApiController@_create', ['id' => $this->client()->getId()], [
            'kid'         => $kid,
            'pem_content' => openssl_pkey_get_details($key)['key'],
            'usage'       => JSONWebKeyPublicKeyUseValues::Signature,
            'type'        => JSONWebKeyTypes::RSA,
            'active'      => true,
            'valid_from'  => (new DateTime($valid_from))->format('m/d/Y'),
            'valid_to'    => (new DateTime($valid_to))->format('m/d/Y'),
            'alg'         => $alg,
        ]);
        $this->assertResponseStatus(201);

        return json_decode($response->getContent());
    }
}
