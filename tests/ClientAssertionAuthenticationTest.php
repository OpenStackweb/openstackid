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
use Auth\User;
use DateTime;
use DateTimeZone;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\URL;
use jwa\JSONWebSignatureAndEncryptionAlgorithms;
use jwk\JSONWebKeyPublicKeyUseValues;
use jwk\JSONWebKeyTypes;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Models\OAuth2\Client;
use Models\OAuth2\ClientPublicKey;
use OAuth2\Discovery\IOpenIDProviderConfigurationService;
use OAuth2\Models\ClientAssertionAuthenticationContext;
use OAuth2\OAuth2Protocol;
use PHPUnit\Framework\Attributes\DataProvider;
/**
 * Client authentication at the token endpoint with a signed assertion (private_key_jwt and
 * client_secret_jwt): the validity dates of the key, the single use of each assertion, and the
 * ways in which other libraries write it.
 *
 * The assertions are signed with openssl and not with JOSE4PHP, the library that verifies them.
 *
 * Class ClientAssertionAuthenticationTest
 * @package Tests
 */
final class ClientAssertionAuthenticationTest extends BrowserKitTestCase
{
    private const ServiceClientId = '11z87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';
    private const OtherClientId   = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';

    /** @var string[] name => private key PEM */
    private static array $private_keys = [];
    /** @var string[] name => public key PEM */
    private static array $public_keys = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        foreach (['key-1', 'key-2'] as $name) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            openssl_pkey_export($key, self::$private_keys[$name]);
            self::$public_keys[$name] = openssl_pkey_get_details($key)['key'];
        }
    }

    public static function kidModes(): array
    {
        return ['with kid' => [true], 'without kid' => [false]];
    }

    #[DataProvider('kidModes')]
    public function testKeyInsideItsDatesGetsAToken(bool $with_kid): void
    {
        $this->addKey($this->privateKeyJwtClient(), 'key-1', '-1 day', '+1 day');

        $this->assertTokenIssued($this->requestToken($this->assertion('key-1', $with_kid)));
    }

    #[DataProvider('kidModes')]
    public function testExpiredKeyIsRejected(bool $with_kid): void
    {
        $this->addKey($this->privateKeyJwtClient(), 'key-1', '-2 days', '-1 day');

        $this->assertClientRejected($this->requestToken($this->assertion('key-1', $with_kid)));
    }

    #[DataProvider('kidModes')]
    public function testKeyThatIsNotValidYetIsRejected(bool $with_kid): void
    {
        $this->addKey($this->privateKeyJwtClient(), 'key-1', '+1 day', '+2 days');

        $this->assertClientRejected($this->requestToken($this->assertion('key-1', $with_kid)));
    }

    public static function otherAlgorithms(): array
    {
        return [
            'another algorithm'             => [JSONWebSignatureAndEncryptionAlgorithms::RS512],
            'none, the default of the form' => [JSONWebSignatureAndEncryptionAlgorithms::None],
        ];
    }

    #[DataProvider('otherAlgorithms')]
    public function testKeySavedWithAnotherAlgorithmIsRejected(string $alg): void
    {
        $this->addKey($this->privateKeyJwtClient(), 'key-1', '-1 day', '+1 day', $alg);

        $this->assertClientRejected($this->requestToken($this->assertion('key-1')));
    }

    public function testExpiredKeyIsRejectedWhenItsReplacementIsActive(): void
    {
        $client = $this->privateKeyJwtClient();
        $this->addKey($client, 'key-1', '-2 days', '-1 day');
        $this->addKey($client, 'key-2', '-1 day', '+1 day');

        $this->assertClientRejected($this->requestToken($this->assertion('key-1')));
        $this->assertTokenIssued($this->requestToken($this->assertion('key-2')));
    }

    public function testAssertionWorksOnlyOnce(): void
    {
        $this->addKey($this->privateKeyJwtClient(), 'key-1', '-1 day', '+1 day');
        $assertion = $this->assertion('key-1');

        $this->assertTokenIssued($this->requestToken($assertion));
        $this->assertClientRejected($this->requestToken($assertion));
    }

    public function testJtiCannotBeUsedAgainInAnotherAssertionOfTheSameClient(): void
    {
        $this->addKey($this->privateKeyJwtClient(), 'key-1', '-1 day', '+1 day');

        $this->assertTokenIssued($this->requestToken($this->assertion('key-1', true, ['jti' => 'same-jti'])));
        $this->assertClientRejected($this->requestToken($this->assertion('key-1', true, ['jti' => 'same-jti', 'exp' => time() + 120])));
    }

    public function testTwoClientsCanUseTheSameJti(): void
    {
        $this->addKey($this->privateKeyJwtClient(), 'key-1', '-1 day', '+1 day');
        $this->addKey($this->privateKeyJwtClient(self::OtherClientId), 'key-2', '-1 day', '+1 day');

        $this->assertTokenIssued($this->requestToken($this->assertion('key-1', true, ['jti' => 'same-jti'])));
        // only service clients can use this grant: that answer comes after the client was authenticated
        $response = $this->requestToken($this->assertion('key-2', true, [
            'iss' => self::OtherClientId,
            'sub' => self::OtherClientId,
            'jti' => 'same-jti',
        ]));
        $this->assertStringContainsString('client type must be', $response->error_description);
    }

    public function testRejectedAssertionDoesNotUseUpTheJti(): void
    {
        $this->addKey($this->privateKeyJwtClient(), 'key-1', '-1 day', '+1 day');

        // anybody can send an assertion with the jti of somebody else, but not sign it
        $forged = $this->assertion('key-2', true, ['jti' => 'same-jti'], 'key-1');
        $this->assertClientRejected($this->requestToken($forged));

        $this->assertTokenIssued($this->requestToken($this->assertion('key-1', true, ['jti' => 'same-jti'])));
    }

    public static function waysToWriteAnAssertion(): array
    {
        $header = ['alg', 'typ', 'kid'];
        $claims = ['iss', 'sub', 'aud', 'iat', 'exp', 'jti'];
        return [
            'jti before iat'      => [$header, ['iss', 'sub', 'aud', 'jti', 'iat', 'exp']],
            'jti first'           => [$header, ['jti', 'exp', 'aud', 'iat', 'sub', 'iss']],
            'kid before typ'      => [['alg', 'kid', 'typ'], $claims],
            'without typ'         => [['alg', 'kid'], $claims],
            'escaped slashes'     => [$header, $claims, 0],
            'line breaks'         => [$header, $claims, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT],
        ];
    }

    /**
     * Each library writes the header and the claims in its own order and format.
     */
    #[DataProvider('waysToWriteAnAssertion')]
    public function testAssertionGetsATokenHoweverItIsWritten(
        array $header_names,
        array $claim_names,
        int $json_flags = JSON_UNESCAPED_SLASHES
    ): void
    {
        $this->addKey($this->privateKeyJwtClient(), 'key-1', '-1 day', '+1 day');

        $header    = ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'key-1'];
        $claims    = $this->claims();
        $assertion = $this->sign(self::encode(
            array_map(fn($name) => $header[$name], array_combine($header_names, $header_names)),
            array_map(fn($name) => $claims[$name], array_combine($claim_names, $claim_names)),
            $json_flags
        ), 'key-1');

        $this->assertTokenIssued($this->requestToken($assertion));
        $this->assertClientRejected($this->requestToken($assertion));
    }

    public function testAssertionChangedAfterSigningItIsRejected(): void
    {
        $this->addKey($this->privateKeyJwtClient(), 'key-1', '-1 day', '+1 day');

        $header    = ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'key-1'];
        $claims    = $this->claims();
        $assertion = $this->sign(self::encode($header, $claims), 'key-1');
        $signature = substr($assertion, strrpos($assertion, '.'));

        foreach ([
            'another exp'               => self::encode($header, ['exp' => $claims['exp'] + 60] + $claims),
            'same claims, other order'  => self::encode($header, array_reverse($claims, true)),
            'one more header parameter' => self::encode($header + ['x' => 1], $claims),
        ] as $change => $input) {
            $response = $this->requestToken($input . $signature);
            $this->assertObjectNotHasProperty('access_token', $response, $change);
            $this->assertClientRejected($response);
        }

        $this->assertTokenIssued($this->requestToken($assertion));
    }

    public static function clocksAheadOfOurs(): array
    {
        return [
            '10 seconds' => [10, true],
            '60 seconds' => [60, false],
            '10 minutes' => [600, false],
        ];
    }

    #[DataProvider('clocksAheadOfOurs')]
    public function testClockOfTheClientCanOnlyBeAFewSecondsAhead(int $seconds, bool $accepted): void
    {
        $this->addKey($this->privateKeyJwtClient(), 'key-1', '-1 day', '+1 day');

        $now      = time() + $seconds;
        $response = $this->requestToken($this->assertion('key-1', true, ['iat' => $now, 'exp' => $now + 60]));

        $accepted ? $this->assertTokenIssued($response) : $this->assertClientRejected($response);
    }

    public static function badAssertions(): array
    {
        return [
            'signed with another key' => ['key-2', []],
            'another audience'        => ['key-1', ['aud' => 'https://another.example.com/oauth2/token']],
            'expired'                 => ['key-1', ['iat' => time() - 60, 'exp' => time() - 30]],
            'issued too long ago'     => ['key-1', ['iat' => time() - 300]],
        ];
    }

    #[DataProvider('badAssertions')]
    public function testBadAssertionIsRejected(string $signed_with, array $claims): void
    {
        $this->addKey($this->privateKeyJwtClient(), 'key-1', '-1 day', '+1 day');

        $this->assertClientRejected($this->requestToken($this->assertion($signed_with, true, $claims, 'key-1')));
    }

    public function testClientSecretJwtAssertionWorksOnlyOnce(): void
    {
        $this->clientWithAuthMethod(OAuth2Protocol::TokenEndpoint_AuthMethod_ClientSecretJwt);
        $assertion = $this->assertionFor(OAuth2Protocol::TokenEndpoint_AuthMethod_ClientSecretJwt);

        $this->assertTokenIssued($this->requestToken($assertion));
        $this->assertClientRejected($this->requestToken($assertion));
    }

    /**
     * @param array $cases name => arguments
     * @return array each case with private_key_jwt and with client_secret_jwt
     */
    private static function withBothAuthMethods(array $cases): array
    {
        $result = [];
        foreach ([
            OAuth2Protocol::TokenEndpoint_AuthMethod_PrivateKeyJwt,
            OAuth2Protocol::TokenEndpoint_AuthMethod_ClientSecretJwt,
        ] as $method)
            foreach ($cases as $name => $arguments)
                $result["$method, $name"] = [$method, ...$arguments];
        return $result;
    }

    public static function missingClaims(): array
    {
        return self::withBothAuthMethods(['sub' => ['sub'], 'aud' => ['aud'], 'iat' => ['iat'], 'exp' => ['exp'], 'jti' => ['jti']]);
    }

    #[DataProvider('missingClaims')]
    public function testAssertionWithoutARequiredClaimIsRejected(string $method, string $claim): void
    {
        $this->clientWithAuthMethod($method);

        $this->assertClientRejected($this->requestToken($this->assertionFor($method, [$claim => null, 'jti' => $claim === 'jti' ? null : 'same-jti'])));

        $this->assertTokenIssued($this->requestToken($this->assertionFor($method, ['jti' => 'same-jti'])));
    }

    public static function assertionsOfAnUnknownClient(): array
    {
        return self::withBothAuthMethods([
            'without iss'                => [['iss' => null], []],
            'typ JOSE'                   => [[], ['typ' => 'JOSE']],
            'without iss, bad signature' => [['iss' => null], [], true],
            'typ JOSE, bad signature'    => [[], ['typ' => 'JOSE'], true],
        ]);
    }

    /**
     * Without iss nobody knows which client sent the assertion, so it fails before the signature is checked.
     */
    #[DataProvider('assertionsOfAnUnknownClient')]
    public function testAssertionThatDoesNotTellItsClientIsRejected(
        string $method,
        array $claims,
        array $header,
        bool $bad_signature = false
    ): void
    {
        $this->clientWithAuthMethod($method);
        $assertion = $this->assertionFor($method, $claims + ['jti' => 'same-jti'], $header);
        if ($bad_signature) $assertion = substr($assertion, 0, strrpos($assertion, '.') + 1) . self::base64Url('not a signature');

        $response = $this->requestToken($assertion);
        $this->assertResponseStatus(400);
        $this->assertObjectNotHasProperty('access_token', $response);
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_UnauthorizedClient, $response->error);

        $response = $this->postWithAssertion('introspection', ['token' => 'a-token'], $assertion);
        $this->assertResponseStatus(400);
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_UnauthorizedClient, $response->error);

        // this endpoint answers 200 to every error
        $this->postWithAssertion('revoke', ['token' => 'a-token'], $assertion);
        $this->assertResponseStatus(200);

        $this->assertTokenIssued($this->requestToken($this->assertionFor($method, ['jti' => 'same-jti'])));
    }

    public static function acceptedAudiences(): array
    {
        return self::withBothAuthMethods([
            'the token endpoint'                  => [['token']],
            'the issuer'                          => [['issuer']],
            'a list with the token endpoint'      => [['token'], true],
            'a list with the issuer'              => [['issuer'], true],
            'a list with both'                    => [['issuer', 'token'], true],
            'a list with the issuer and a server' => [['https://another.example.com', 'issuer'], true],
        ]);
    }

    #[DataProvider('acceptedAudiences')]
    public function testAssertionForThisServerGetsAToken(string $method, array $audience, bool $as_list = false): void
    {
        $this->clientWithAuthMethod($method);
        $assertion = $this->assertionFor($method, ['aud' => $this->audience($audience, $as_list)]);

        $this->assertTokenIssued($this->requestToken($assertion));
        $this->assertClientRejected($this->requestToken($assertion));
    }

    public static function otherAudiences(): array
    {
        return self::withBothAuthMethods([
            'another server'          => ['https://another.example.com'],
            'a list without this one' => [['https://another.example.com', 'https://another.example.com/oauth2/token']],
            'an empty list'           => [[]],
            'a list inside a list'    => [[['https://localhost']]],
            'the start of the issuer' => ['https://'],
            'a number'                => [0],
        ]);
    }

    #[DataProvider('otherAudiences')]
    public function testAssertionForAnotherServerIsRejected(string $method, mixed $audience): void
    {
        $this->clientWithAuthMethod($method);

        $this->assertClientRejected($this->requestToken($this->assertionFor($method, ['aud' => $audience, 'jti' => 'same-jti'])));

        $this->assertTokenIssued($this->requestToken($this->assertionFor($method, ['jti' => 'same-jti'])));
    }

    /**
     * Replaces a key with no downtime, only through the API that the console uses.
     */
    public function testKeyRotation(): void
    {
        $this->withoutMiddleware();
        $this->be(EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']), 'web');
        $client = $this->privateKeyJwtClient();

        $old = $this->createKeyThroughTheApi($client, 'key-1');
        $this->assertTrue($old->active);
        $this->assertTokenIssued($this->requestToken($this->assertion('key-1')));

        // it overlaps with the active one, so it has to be activated explicitly
        $new = $this->createKeyThroughTheApi($client, 'key-2');
        $this->assertFalse($new->active);
        $this->assertClientRejected($this->requestToken($this->assertion('key-2')));

        $this->action('PUT', 'Api\\ClientPublicKeyApiController@_update',
            ['id' => $client->getId(), 'public_key_id' => $new->id],
            ['id' => $new->id, 'active' => true]);
        $this->assertResponseStatus(201);

        $this->assertTokenIssued($this->requestToken($this->assertion('key-1')));
        $this->assertTokenIssued($this->requestToken($this->assertion('key-2')));

        $this->action('DELETE', 'Api\\ClientPublicKeyApiController@_delete',
            ['id' => $client->getId(), 'public_key_id' => $old->id]);
        $this->assertResponseStatus(204);
        EntityManager::clear();

        $this->assertClientRejected($this->requestToken($this->assertion('key-1')));
        $this->assertTokenIssued($this->requestToken($this->assertion('key-2')));
    }

    private function clientById(string $client_id): Client
    {
        return EntityManager::getRepository(Client::class)->findOneBy(['client_id' => $client_id]);
    }

    private function privateKeyJwtClient(string $client_id = self::ServiceClientId): Client
    {
        $client = $this->clientById($client_id);
        $client->setTokenEndpointAuthMethod(OAuth2Protocol::TokenEndpoint_AuthMethod_PrivateKeyJwt);
        $client->setTokenEndpointAuthSigningAlg(JSONWebSignatureAndEncryptionAlgorithms::RS256);
        EntityManager::flush();
        return $client;
    }

    private function clientWithAuthMethod(string $method): void
    {
        if ($method === OAuth2Protocol::TokenEndpoint_AuthMethod_PrivateKeyJwt) {
            $this->addKey($this->privateKeyJwtClient(), 'key-1', '-1 day', '+1 day');
            return;
        }
        $client = $this->clientById(self::ServiceClientId);
        $client->setTokenEndpointAuthMethod($method);
        $client->setTokenEndpointAuthSigningAlg(JSONWebSignatureAndEncryptionAlgorithms::HS256);
        EntityManager::flush();
    }

    /**
     * @param string[] $audience "token" and "issuer" stand for the URLs of this server
     */
    private function audience(array $audience, bool $as_list): string|array
    {
        $configuration = app(IOpenIDProviderConfigurationService::class);
        $urls = ['token' => $configuration->getTokenEndpoint(), 'issuer' => $configuration->getIssuerUrl()];
        $audience = array_map(fn($name) => $urls[$name] ?? $name, $audience);
        return $as_list ? $audience : $audience[0];
    }

    private function addKey(
        Client $client,
        string $name,
        string $valid_from,
        string $valid_to,
        string $alg = JSONWebSignatureAndEncryptionAlgorithms::RS256
    ): void
    {
        $utc = new DateTimeZone('UTC');
        $client->addPublicKey(ClientPublicKey::buildFromPEM(
            $name,
            JSONWebKeyTypes::RSA,
            JSONWebKeyPublicKeyUseValues::Signature,
            self::$public_keys[$name],
            $alg,
            true,
            new DateTime($valid_from, $utc),
            new DateTime($valid_to, $utc)
        ));
        EntityManager::flush();
    }

    private function createKeyThroughTheApi(Client $client, string $name): object
    {
        $response = $this->action('POST', 'Api\\ClientPublicKeyApiController@_create', ['id' => $client->getId()], [
            'kid'         => $name,
            'pem_content' => self::$public_keys[$name],
            'usage'       => JSONWebKeyPublicKeyUseValues::Signature,
            'type'        => JSONWebKeyTypes::RSA,
            'alg'         => JSONWebSignatureAndEncryptionAlgorithms::RS256,
            'active'      => true,
            'valid_from'  => (new DateTime('-1 day'))->format('m/d/Y'),
            'valid_to'    => (new DateTime('+30 days'))->format('m/d/Y'),
        ]);
        $this->assertResponseStatus(201);
        return json_decode($response->getContent());
    }

    /**
     * @param string $signed_with name of the key that signs
     * @param array $claims replaces the default ones, null removes the claim
     * @param string|null $kid kid to send, when it is not the one of the key that signs
     */
    private function assertion(string $signed_with, bool $with_kid = true, array $claims = [], ?string $kid = null): string
    {
        return $this->sign($this->signingInput('RS256', $with_kid ? ($kid ?? $signed_with) : null, $claims), $signed_with);
    }

    /**
     * @param string $method authentication method of the client: how to sign
     * @param array $claims replaces the default ones, null removes the claim
     */
    private function assertionFor(string $method, array $claims = [], array $header = []): string
    {
        $private_key = $method === OAuth2Protocol::TokenEndpoint_AuthMethod_PrivateKeyJwt;
        $input = self::encode($header + ['alg' => $private_key ? 'RS256' : 'HS256', 'typ' => 'JWT'], $this->claims($claims));
        return $private_key ?
            $this->sign($input, 'key-1') :
            $input . '.' . self::base64Url(hash_hmac('sha256', $input, $this->clientById(self::ServiceClientId)->getClientSecret(), true));
    }

    private function sign(string $input, string $key_name): string
    {
        openssl_sign($input, $signature, self::$private_keys[$key_name], OPENSSL_ALGO_SHA256);
        return $input . '.' . self::base64Url($signature);
    }

    private function signingInput(string $alg, ?string $kid, array $claims): string
    {
        return self::encode(array_filter(['alg' => $alg, 'typ' => 'JWT', 'kid' => $kid]), $this->claims($claims));
    }

    private function claims(array $claims = []): array
    {
        return array_filter(array_merge([
            'iss' => self::ServiceClientId,
            'sub' => self::ServiceClientId,
            'aud' => URL::action('OAuth2\OAuth2ProviderController@token'),
            'iat' => time(),
            'exp' => time() + 60,
            'jti' => bin2hex(random_bytes(16)),
        ], $claims), fn($value) => !is_null($value));
    }

    private static function encode(array $header, array $claims, int $json_flags = JSON_UNESCAPED_SLASHES): string
    {
        return self::base64Url(json_encode($header, $json_flags)) . '.' . self::base64Url(json_encode($claims, $json_flags));
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function requestToken(string $assertion): object
    {
        return $this->postWithAssertion('token', [
            OAuth2Protocol::OAuth2Protocol_GrantType => OAuth2Protocol::OAuth2Protocol_GrantType_ClientCredentials,
            OAuth2Protocol::OAuth2Protocol_Scope     => sprintf('%s/resource-server/read', Config::get('app.url')),
        ], $assertion);
    }

    private function postWithAssertion(string $endpoint, array $params, string $assertion): mixed
    {
        $response = $this->action('POST', 'OAuth2\OAuth2ProviderController@' . $endpoint, $params + [
            OAuth2Protocol::OAuth2Protocol_ClientAssertionType => ClientAssertionAuthenticationContext::RegisteredAssertionType,
            OAuth2Protocol::OAuth2Protocol_ClientAssertion     => $assertion,
        ]);
        return json_decode($response->getContent());
    }

    private function assertTokenIssued(object $response): void
    {
        $this->assertResponseStatus(200);
        $this->assertNotEmpty($response->access_token);
    }

    private function assertClientRejected(object $response): void
    {
        $this->assertResponseStatus(400);
        $this->assertObjectNotHasProperty('access_token', $response);
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_UnauthorizedClient, $response->error);
        $this->assertStringContainsString('Invalid credentials for client id', $response->error_description);
    }
}
