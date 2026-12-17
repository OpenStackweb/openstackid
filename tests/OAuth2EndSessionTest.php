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
use Database\Seeders\TestSeeder;
use DateTime;
use DateTimeZone;
use Illuminate\Support\Facades\Auth;
use jwa\JSONWebSignatureAndEncryptionAlgorithms as Algorithms;
use jwe\IJWE;
use jwe\impl\JWEFactory;
use jwe\impl\specs\JWE_ParamsSpecification;
use jwk\impl\RSAJWKFactory;
use jwk\impl\RSAJWKPEMPrivateKeySpecification;
use jwk\JSONWebKeyPublicKeyUseValues;
use jwk\JSONWebKeyTypes;
use jwt\utils\JWTClaimSetFactory;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Models\OAuth2\Client;
use Models\OAuth2\ServerPrivateKey;
use OAuth2\Builders\IdTokenBuilder;
use OAuth2\OAuth2Protocol;
use PHPUnit\Framework\Attributes\DataProvider;
use utils\factories\BasicJWTFactory;
use utils\json_types\StringOrURI;

/**
 * Class OAuth2EndSessionTest
 * @package Tests
 */
final class OAuth2EndSessionTest extends OpenStackIDBaseTestCase
{
    private const LogoutUri = 'https://www.test.com/logout';
    private const ServerKid = 'server-key';

    private static ?string $server_private_key = null;

    public function testEndSessionRedirectsVerbatimToAuthorityLessPostLogoutUri()
    {
        // RFC 8252 SS7.1 authority-less URIs (com.example.app:/logout) fail Laravel's
        // UrlGenerator::isValidUrl() (FILTER_VALIDATE_URL-based), so Redirect::to() inside
        // IndirectResponseQueryStringStrategy used to treat the approved post-logout target as a
        // RELATIVE path and prefix the site URL (Location: http://<idp>/com.example.app:/logout) -
        // corrupting the redirect at the emitter even once the runtime allow-gates accept the
        // authority-less form. The Location header must carry the registered URI verbatim, with the
        // state round-tripped on the query string.
        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $client->setPostLogoutRedirectUris('com.example.app:/logout');
        EntityManager::persist($client);
        EntityManager::flush();

        $this->call('GET', '/oauth2/end-session', [
            'client_id'                => $client->getClientId(),
            'post_logout_redirect_uri' => 'com.example.app:/logout',
            'state'                    => 'xyz',
        ]);

        $this->assertResponseStatus(302);
        $this->assertEquals('com.example.app:/logout?state=xyz', $this->response->headers->get('Location'));
    }

    public static function idTokenHints(): array
    {
        return [
            'as this server writes it' => [['alg' => 'RS256', 'typ' => 'JWT', 'kid' => self::ServerKid], false],
            'claims in another order'  => [['alg' => 'RS256', 'typ' => 'JWT', 'kid' => self::ServerKid], true],
            'without typ'              => [['alg' => 'RS256', 'kid' => self::ServerKid], false],
        ];
    }

    #[DataProvider('idTokenHints')]
    public function testEndSessionWithIdTokenHintSignsTheUserOut(array $header, bool $reverse_claims)
    {
        $client = $this->signedIdTokensClient();
        $claims = $this->idTokenClaims($client, $this->signIn());

        $this->endSession($client, self::idToken($header, $reverse_claims ? array_reverse($claims, true) : $claims));

        $this->assertSignedOut();
    }

    public static function clients(): array
    {
        $clients = [
            'RS256'                 => ['oauth2_native_app', Algorithms::RS256],
            'HS512'                 => ['oauth2_test_app3', Algorithms::HS512],
            'none'                  => ['oauth2_native_app', Algorithms::None],
            'RS256, then encrypted' => ['oauth2_test_app', Algorithms::RS256],
            'HS512, then encrypted' => ['oauth2_test_app', Algorithms::HS512],
            'none, then encrypted'  => ['oauth2_test_app', Algorithms::None],
        ];
        $cases = [];
        foreach ($clients as $name => $client) {
            $cases[$name]            = [...$client, time() + 600];
            $cases["$name, expired"] = [...$client, time() - 600];
        }
        return $cases;
    }

    #[DataProvider('clients')]
    public function testIdTokenThatTheServerIssuedSignsTheUserOut(string $app_name, string $alg, int $exp)
    {
        $client = $this->client($app_name, $alg);

        $this->endSession($client, $this->issueIdToken($client, $this->idTokenClaims($client, $this->signIn(), ['exp' => $exp])));

        $this->assertSignedOut();
    }

    public static function signingAlgorithms(): array
    {
        return ['RS256' => [Algorithms::RS256], 'HS512' => [Algorithms::HS512], 'none' => [Algorithms::None]];
    }

    /**
     * The client decrypts its ID token and encrypts it again with the public key of this server.
     */
    #[DataProvider('signingAlgorithms')]
    public function testIdTokenEncryptedForTheServerSignsTheUserOut(string $alg)
    {
        $client   = $this->client('oauth2_test_app', $alg);
        $id_token = $this->issueIdToken($client, $this->idTokenClaims($client, $this->signIn()));

        $this->endSession($client, $this->encryptForTheServer($id_token));

        $this->assertSignedOut();
    }

    public static function encryptionKeyRotations(): array
    {
        return [
            'both active, with the old key'        => [true, 'server-encryption-key'],
            'both active, with the new key'        => [true, 'new-server-encryption-key'],
            'old one not active, with the old key' => [false, 'server-encryption-key'],
        ];
    }

    /**
     * The client could have read the keys of this server before the rotation, so the kid of the hint tells which one
     * decrypts it (OpenID Connect Core 10.2.1).
     */
    #[DataProvider('encryptionKeyRotations')]
    public function testIdTokenEncryptedDuringAKeyRotationSignsTheUserOut(bool $old_key_is_active, string $kid)
    {
        $client   = $this->client('oauth2_test_app', Algorithms::RS256);
        $id_token = $this->issueIdToken($client, $this->idTokenClaims($client, $this->signIn()));

        $this->serverEncryptionKey('server-encryption-key')->setActive($old_key_is_active);
        $this->serverEncryptionKey('new-server-encryption-key');

        $this->endSession($client, $this->encryptForTheServer($id_token, $kid));

        $this->assertSignedOut();
    }

    public function testIdTokenSignedBeforeAKeyRotationSignsTheUserOut()
    {
        $client   = $this->signedIdTokensClient();
        $id_token = $this->issueIdToken($client, $this->idTokenClaims($client, $this->signIn()));

        EntityManager::getRepository(ServerPrivateKey::class)->findOneBy(['kid' => self::ServerKid])->setActive(false);
        $this->addServerKey('new-server-key', JSONWebKeyPublicKeyUseValues::Signature, Algorithms::RS256, self::newPrivateKey());

        $this->endSession($client, $id_token);

        $this->assertSignedOut();
    }

    public static function badClaims(): array
    {
        return [
            'another issuer' => [['iss' => 'https://another.example.com']],
            'another client' => [['aud' => 'another.openstack.client']],
            'without iss'    => [['iss' => null]],
            'without aud'    => [['aud' => null]],
            'a list in aud'  => [['aud' => ['another.openstack.client']]],
            'typ JOSE'       => [[], ['typ' => 'JOSE']],
        ];
    }

    #[DataProvider('badClaims')]
    public function testSignedHintWithBadClaimsKeepsTheSession(array $claims, array $header = [])
    {
        $client = $this->signedIdTokensClient();

        $this->endSession($client, self::idToken(
            $header + ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => self::ServerKid],
            $this->idTokenClaims($client, $this->signIn(), $claims)
        ));

        $this->assertRejected();
    }

    #[DataProvider('badClaims')]
    public function testUnsignedHintWithBadClaimsKeepsTheSession(array $claims, array $header = [])
    {
        $client = $this->client('oauth2_native_app', Algorithms::None);

        $this->endSession($client, self::unsignedIdToken($this->idTokenClaims($client, $this->signIn(), $claims), $header));

        $this->assertRejected();
    }

    public function testHintThatTheServerDidNotSignKeepsTheSession()
    {
        $client = $this->signedIdTokensClient();
        $claims = $this->idTokenClaims($client, $this->signIn());
        $header = ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => self::ServerKid];
        $hint   = self::idToken($header, $claims);

        foreach ([
            'signed with another key'          => self::idToken($header, $claims, self::newPrivateKey()),
            'another key, without its kid'     => self::idToken(array_diff_key($header, ['kid' => 1]), $claims, self::newPrivateKey()),
            'another key, with an unknown kid' => self::idToken(['kid' => 'unknown'] + $header, $claims, self::newPrivateKey()),
            'changed after signing it'         => self::encode($header, ['sub' => '1'] + $claims) . substr($hint, strrpos($hint, '.')),
            'without signature'                => substr($hint, 0, strrpos($hint, '.') + 1),
            'unsigned'                         => self::unsignedIdToken($claims),
            'unsigned, then encrypted'         => $this->encryptForTheServer(self::unsignedIdToken($claims)),
            'signed, encrypted by a client that does not encrypt' => $this->encryptForTheServer($hint),
            'another algorithm'                => self::hmacIdToken($claims, $client->getClientSecret()),
        ] as $case => $bad_hint) {
            $this->endSession($client, $bad_hint);
            $this->assertRejected($case);
        }

        $this->endSession($client, $hint);
        $this->assertSignedOut();
    }

    public function testSignedHintOfAClientWithUnsignedIdTokensKeepsTheSession()
    {
        $this->signedIdTokensClient();
        $client = $this->client('oauth2_native_app', Algorithms::None);

        $this->endSession($client, self::idToken(
            ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => self::ServerKid],
            $this->idTokenClaims($client, $this->signIn())
        ));

        $this->assertRejected();
    }

    public function testHmacHintSignedWithAnotherSecretKeepsTheSession()
    {
        $client = $this->client('oauth2_test_app3', Algorithms::HS512);
        $claims = $this->idTokenClaims($client, $this->signIn());

        $this->endSession($client, self::hmacIdToken($claims, str_repeat('x', 64)));
        $this->assertRejected();

        $this->endSession($client, self::hmacIdToken($claims, $client->getClientSecret()));
        $this->assertSignedOut();
    }

    public function testEncryptedHintThatCannotBeDecryptedKeepsTheSession()
    {
        $client    = $this->client('oauth2_test_app', Algorithms::HS512);
        $id_token  = $this->issueIdToken($client, $this->idTokenClaims($client, $this->signIn()));
        $encrypted = explode('.', $this->encryptForTheServer($id_token));

        foreach (['encrypted key' => 1, 'iv' => 2, 'text' => 3, 'tag' => 4] as $part => $position) {
            $changed = $encrypted;
            $changed[$position] = self::base64Url(strrev(base64_decode(strtr($changed[$position], '-_', '+/'))));
            $this->endSession($client, implode('.', $changed));
            $this->assertRejected($part);
        }
    }

    private function client(string $app_name, string $id_token_alg): Client
    {
        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => $app_name]);
        $client->setIdTokenSignedResponseAlg($id_token_alg);
        $client->setPostLogoutRedirectUris(self::LogoutUri);
        EntityManager::flush();
        if ($id_token_alg === Algorithms::RS256)
            $this->addServerKey(self::ServerKid, JSONWebKeyPublicKeyUseValues::Signature, Algorithms::RS256, self::serverPrivateKey());
        return $client;
    }

    private function signedIdTokensClient(): Client
    {
        return $this->client('oauth2_native_app', Algorithms::RS256);
    }

    private function addServerKey(string $kid, string $use, string $alg, string $pem): ServerPrivateKey
    {
        $utc = new DateTimeZone('UTC');
        $key = ServerPrivateKey::build($kid, new DateTime('-1 day', $utc), new DateTime('+30 days', $utc), JSONWebKeyTypes::RSA, $use, $alg, true, $pem);
        EntityManager::persist($key);
        EntityManager::flush();
        return $key;
    }

    private static function newPrivateKey(): string
    {
        openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]), $pem);
        return $pem;
    }

    private static function serverPrivateKey(): string
    {
        return self::$server_private_key ??= self::newPrivateKey();
    }

    private function signIn(): User
    {
        $user = EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']);
        Auth::login($user);
        return $user;
    }

    /**
     * @param array $claims replaces the default ones, null removes the claim
     */
    private function idTokenClaims(Client $client, User $user, array $claims = []): array
    {
        return array_filter(array_merge([
            'iss' => 'https://' . parse_url($this->baseUrl, PHP_URL_HOST),
            'sub' => (string)$user->getId(),
            'aud' => $client->getClientId(),
            'iat' => time() - 1200,
            'exp' => time() + 600,
            'jti' => 'id-token',
        ], $claims), fn($value) => !is_null($value));
    }

    /**
     * The ID token as this server issues it, decrypted by the client when it is encrypted.
     */
    private function issueIdToken(Client $client, array $claims): string
    {
        $id_token = app(IdTokenBuilder::class)
            ->buildJWT(JWTClaimSetFactory::build($claims), $client->getIdTokenResponseInfo(), $client)
            ->toCompactSerialization();
        $jwt = BasicJWTFactory::build($id_token);
        if (!$jwt instanceof IJWE) return $id_token;

        $key = RSAJWKFactory::build(new RSAJWKPEMPrivateKeySpecification
        (
            TestSeeder::$client_private_key_1,
            RSAJWKPEMPrivateKeySpecification::WithoutPassword,
            $jwt->getJOSEHeader()->getAlgorithm()->getString()
        ));
        $key->setKeyUse(JSONWebKeyPublicKeyUseValues::Encryption)->setId('recipient_public_key');
        return $jwt->setRecipientKey($key)->getPlainText();
    }

    private function serverEncryptionKey(string $kid): ServerPrivateKey
    {
        return EntityManager::getRepository(ServerPrivateKey::class)->findOneBy(['kid' => $kid])
            ?? $this->addServerKey($kid, JSONWebKeyPublicKeyUseValues::Encryption, Algorithms::RSA_OAEP_256, self::newPrivateKey());
    }

    private function encryptForTheServer(string $id_token, string $kid = 'server-encryption-key'): string
    {
        return JWEFactory::build(new JWE_ParamsSpecification
        (
            $this->serverEncryptionKey($kid)->toJWK(),
            new StringOrURI(Algorithms::RSA_OAEP_256),
            new StringOrURI(Algorithms::A256CBC_HS512),
            $id_token
        ))->toCompactSerialization();
    }

    private static function idToken(array $header, array $claims, ?string $private_key = null): string
    {
        $input = self::encode($header, $claims);
        openssl_sign($input, $signature, $private_key ?? self::serverPrivateKey(), OPENSSL_ALGO_SHA256);
        return $input . '.' . self::base64Url($signature);
    }

    private static function hmacIdToken(array $claims, string $secret): string
    {
        $input = self::encode(['alg' => 'HS512', 'typ' => 'JWT', 'kid' => 'shared_secret'], $claims);
        return $input . '.' . self::base64Url(hash_hmac('sha512', $input, $secret, true));
    }

    private static function unsignedIdToken(array $claims, array $header = []): string
    {
        return self::encode($header + ['alg' => 'none', 'typ' => 'JWT'], $claims) . '.';
    }

    private static function encode(array $header, array $claims): string
    {
        return self::base64Url(json_encode($header)) . '.' . self::base64Url(json_encode($claims, JSON_UNESCAPED_SLASHES));
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function endSession(Client $client, string $id_token_hint): void
    {
        $this->call('GET', '/oauth2/end-session', [
            'client_id'                => $client->getClientId(),
            'id_token_hint'            => $id_token_hint,
            'post_logout_redirect_uri' => self::LogoutUri,
            'state'                    => 'xyz',
        ]);
    }

    private function assertSignedOut(): void
    {
        $this->assertResponseStatus(302);
        $this->assertEquals(self::LogoutUri . '?state=xyz', $this->response->headers->get('Location'));
        $this->assertTrue(Auth::guest());
    }

    private function assertRejected(string $case = ''): void
    {
        $this->assertEquals(400, $this->response->getStatusCode(), $case);
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidRequest, json_decode($this->response->getContent())?->error, $case);
        $this->assertTrue(Auth::check(), $case);
    }
}
