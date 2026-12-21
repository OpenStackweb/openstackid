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
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Laminas\Crypt\Hash;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Models\OAuth2\Client;
use OAuth2\OAuth2Protocol;
use OAuth2\Repositories\IClientRepository;
use OAuth2\Services\IClientService;
use OAuth2\Services\ITokenService;
use Utils\Services\IAuthService;
use Utils\Services\UtilsServiceCatalog;

/**
 * Class OAuth2RefreshTokenLifetimeTest
 * Per-client refresh token lifetime override vs the global OAuth2.RefreshToken.Lifetime.
 * @package Tests
 */
final class OAuth2RefreshTokenLifetimeTest extends OpenStackIDBaseTestCase
{
    private const GLOBAL_LIFETIME = 7200;

    private User $user;

    private Client $client_a;

    private Client $client_b;

    public function createApplication()
    {
        $app = parent::createApplication();
        $app->singleton(UtilsServiceCatalog::ServerConfigurationService, StubServerConfigurationService::class);
        // Client::getEffectiveRefreshTokenLifetime() reads the global through the ServerConfigurationService
        // facade, which resolves its own binding: point it at the same stub
        $app->singleton('serverconfigurationservice', function ($app) {
            return $app->make(UtilsServiceCatalog::ServerConfigurationService);
        });
        return $app;
    }

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        $_ENV['refresh.token.lifetime'] = self::GLOBAL_LIFETIME;
        $this->user = EntityManager::getRepository(User::class)->findOneBy(['email' => 'sebastian@tipit.net']);
        $repo = EntityManager::getRepository(Client::class);
        $this->client_a = $repo->findOneBy(['client_id' => '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client']);
        $this->client_b = $repo->findOneBy(['client_id' => '1234/Vcvr6fvQbH4HyNgwKlfSpkce.openstack.client']);
    }

    protected function tearDown(): void
    {
        unset($_ENV['refresh.token.lifetime']);
        parent::tearDown();
    }

    /**
     * Issues a refresh token for the given client and returns [token lifetime, persisted row lifetime]
     */
    private function issueRefreshToken(Client $client): array
    {
        $token_service = app()->make(ITokenService::class);
        $access_token = $token_service->createAccessTokenFromParams(
            $client->getClientId(),
            'openid',
            Config::get('app.url'),
            $this->user->getId()
        );
        $refresh_token = $token_service->createRefreshToken($access_token);
        $row = DB::table('oauth2_refresh_token')
            ->where('value', Hash::compute('sha256', $refresh_token->getValue()))
            ->first();
        $this->assertNotNull($row);
        return [$refresh_token->getLifetime(), intval($row->lifetime)];
    }

    private function setClientLifetime(Client $client, ?int $lifetime): void
    {
        $client->setRefreshTokenLifetime($lifetime);
        EntityManager::persist($client);
        EntityManager::flush();
    }

    public function testClientWithoutOverrideUsesGlobalLifetime(): void
    {
        $this->setClientLifetime($this->client_a, null);
        [$lifetime, $persisted] = $this->issueRefreshToken($this->client_a);
        $this->assertSame(self::GLOBAL_LIFETIME, $lifetime);
        $this->assertSame(self::GLOBAL_LIFETIME, $persisted);
    }

    public function testClientOverrideTakesPrecedenceOverGlobalAndOnlyForThatClient(): void
    {
        $this->setClientLifetime($this->client_a, 600);
        $this->setClientLifetime($this->client_b, null);

        [$lifetime_a, $persisted_a] = $this->issueRefreshToken($this->client_a);
        [$lifetime_b, $persisted_b] = $this->issueRefreshToken($this->client_b);

        $this->assertSame(600, $lifetime_a);
        $this->assertSame(600, $persisted_a);
        $this->assertSame(self::GLOBAL_LIFETIME, $lifetime_b);
        $this->assertSame(self::GLOBAL_LIFETIME, $persisted_b);
    }

    public function testClientOverrideZeroMeansNeverExpiresEvenWithFiniteGlobal(): void
    {
        $this->setClientLifetime($this->client_a, 0);
        [$lifetime, $persisted] = $this->issueRefreshToken($this->client_a);
        $this->assertSame(0, $lifetime);
        $this->assertSame(0, $persisted);
    }

    /**
     * Grants load the client through getClientByIdCacheable() (10 min result cache) and that managed
     * instance is the one the refresh token is built from. An update through the service must evict the
     * cache, otherwise a lifetime that was just changed is ignored until the TTL expires.
     */
    public function testClientUpdateTakesEffectOnTheNextIssuanceDespiteTheClientResultCache(): void
    {
        $client_repository = app()->make(IClientRepository::class);
        $client_id = $this->client_a->getClientId();
        $this->setClientLifetime($this->client_a, null);

        // a previous grant populated the result cache with the client as it was
        $client_repository->evictClientByIdCache($client_id);
        EntityManager::clear();
        $this->assertNull($client_repository->getClientByIdCacheable($client_id)->getRefreshTokenLifetime());

        EntityManager::clear();
        // the user must be managed by the entity manager that runs the update (clear() detached it)
        $this->be(EntityManager::getRepository(User::class)->find($this->user->getId()));
        app()->make(IClientService::class)->update($this->client_a->getId(), [
            'application_type'       => $this->client_a->getApplicationType(),
            'refresh_token_lifetime' => 3600,
        ]);

        // next request: the grant loads the client first, then issues the refresh token
        EntityManager::clear();
        $client_repository->getClientByIdCacheable($client_id);
        $token_service = app()->make(ITokenService::class);
        $access_token = $token_service->createAccessTokenFromParams(
            $client_id,
            'openid',
            Config::get('app.url'),
            $this->user->getId()
        );
        $refresh_token = $token_service->createRefreshToken($access_token);

        $this->assertSame(3600, $refresh_token->getLifetime());
        $row = DB::table('oauth2_refresh_token')
            ->where('value', Hash::compute('sha256', $refresh_token->getValue()))
            ->first();
        $this->assertSame(3600, intval($row->lifetime));

        // leave no stale entry behind for other tests
        DB::table('oauth2_client')->where('client_id', $client_id)->update(['refresh_token_lifetime' => null]);
        $client_repository->evictClientByIdCache($client_id);
    }

    public function testGlobalZeroIsInheritedWhenNoOverride(): void
    {
        $_ENV['refresh.token.lifetime'] = 0;
        $this->setClientLifetime($this->client_a, null);
        [$lifetime] = $this->issueRefreshToken($this->client_a);
        $this->assertSame(0, $lifetime);
    }

    /**
     * Runs the real authorization_code grant (auth endpoint + token endpoint) for $client_a and returns
     * the persisted lifetime of the refresh token issued on the code exchange.
     * Regression: with an override, createAccessToken() must flush the access token before
     * createRefreshToken() looks it up (no getConfigValue() transaction flushes it anymore).
     */
    private function authCodeGrantRefreshTokenLifetime(): int
    {
        $client_id = $this->client_a->getClientId();
        $client_secret = $this->client_a->getClientSecret();
        Session::start();
        $this->be($this->user);
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);

        $response = $this->action("POST", "OAuth2\\OAuth2ProviderController@auth", [
            OAuth2Protocol::OAuth2Protocol_ClientId => $client_id,
            OAuth2Protocol::OAuth2Protocol_RedirectUri => 'https://www.test.com/oauth2',
            OAuth2Protocol::OAuth2Protocol_ResponseType => OAuth2Protocol::OAuth2Protocol_ResponseType_Code,
            OAuth2Protocol::OAuth2Protocol_Scope => sprintf('%s/resource-server/read', Config::get('app.url')),
            OAuth2Protocol::OAuth2Protocol_AccessType => OAuth2Protocol::OAuth2Protocol_AccessType_Offline
        ], [], [], []);

        $output = [];
        parse_str(@parse_url($response->getTargetUrl())['query'], $output);

        $response = $this->action("POST", "OAuth2\\OAuth2ProviderController@token", [
            'code' => $output['code'],
            'redirect_uri' => 'https://www.test.com/oauth2',
            'grant_type' => OAuth2Protocol::OAuth2Protocol_GrantType_AuthCode,
        ], [], [], [],
            ["HTTP_Authorization" => " Basic " . base64_encode($client_id . ':' . $client_secret)]);

        $this->assertResponseStatus(200);
        $json = json_decode($response->getContent());
        $this->assertNotEmpty($json->refresh_token);
        $row = DB::table('oauth2_refresh_token')
            ->where('value', Hash::compute('sha256', $json->refresh_token))
            ->first();
        $this->assertNotNull($row);
        return intval($row->lifetime);
    }

    public function testAuthCodeGrantWithClientOverrideZero(): void
    {
        $this->setClientLifetime($this->client_a, 0);
        $this->assertSame(0, $this->authCodeGrantRefreshTokenLifetime());
    }

    public function testAuthCodeGrantWithClientOverride(): void
    {
        $this->setClientLifetime($this->client_a, 3600);
        $this->assertSame(3600, $this->authCodeGrantRefreshTokenLifetime());
    }

    public function testAuthCodeGrantWithoutOverrideUsesGlobalLifetime(): void
    {
        $this->setClientLifetime($this->client_a, null);
        $this->assertSame(self::GLOBAL_LIFETIME, $this->authCodeGrantRefreshTokenLifetime());
    }
}
