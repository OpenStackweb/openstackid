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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Models\OAuth2\Client;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Class OAuth2EndSessionTest
 * @package Tests
 */
final class OAuth2EndSessionTest extends OpenStackIDBaseTestCase
{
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
            'as this server writes it' => [['alg' => 'RS256', 'typ' => 'JWT'], false],
            'claims in another order'  => [['alg' => 'RS256', 'typ' => 'JWT'], true],
            'without typ'              => [['alg' => 'RS256'], false],
        ];
    }

    #[DataProvider('idTokenHints')]
    public function testEndSessionWithIdTokenHintSignsTheUserOut(array $header, bool $reverse_claims)
    {
        $client = $this->nativeClient();
        $user   = $this->signIn();
        $claims = $this->idTokenClaims($client, $user);

        $this->endSession($client, $this->idToken($header, $reverse_claims ? array_reverse($claims, true) : $claims));

        $this->assertResponseStatus(302);
        $this->assertEquals('com.example.app:/logout?state=xyz', $this->response->headers->get('Location'));
        $this->assertTrue(Auth::guest());
    }

    public static function idTokenHintsOfOthers(): array
    {
        return [
            'another issuer' => [['iss' => 'https://another.example.com']],
            'another client' => [['aud' => 'another.openstack.client']],
        ];
    }

    #[DataProvider('idTokenHintsOfOthers')]
    public function testEndSessionWithTheIdTokenHintOfAnotherIssuerOrClientKeepsTheSession(array $claims)
    {
        $client = $this->nativeClient();
        $user   = $this->signIn();

        $this->endSession($client, $this->idToken(['alg' => 'RS256', 'typ' => 'JWT'], $claims + $this->idTokenClaims($client, $user)));

        $this->assertStringNotContainsString('com.example.app', (string)$this->response->headers->get('Location'));
        $this->assertTrue(Auth::check());
    }

    private function nativeClient(): Client
    {
        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $client->setPostLogoutRedirectUris('com.example.app:/logout');
        EntityManager::flush();
        return $client;
    }

    private function signIn(): User
    {
        $user = EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']);
        Auth::login($user);
        return $user;
    }

    private function idTokenClaims(Client $client, User $user): array
    {
        return [
            'iss' => 'https://' . parse_url(Config::get('app.url'), PHP_URL_HOST),
            'sub' => (string)$user->getId(),
            'aud' => $client->getClientId(),
            'iat' => time(),
            'exp' => time() + 600,
            'jti' => 'id-token',
        ];
    }

    private function idToken(array $header, array $claims): string
    {
        $encode = fn(string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $input  = $encode(json_encode($header)) . '.' . $encode(json_encode($claims, JSON_UNESCAPED_SLASHES));
        openssl_sign($input, $signature, openssl_pkey_new(['private_key_bits' => 2048]), OPENSSL_ALGO_SHA256);
        return $input . '.' . $encode($signature);
    }

    private function endSession(Client $client, string $id_token_hint): void
    {
        $this->call('GET', '/oauth2/end-session', [
            'client_id'                => $client->getClientId(),
            'id_token_hint'            => $id_token_hint,
            'post_logout_redirect_uri' => 'com.example.app:/logout',
            'state'                    => 'xyz',
        ]);
    }
}
