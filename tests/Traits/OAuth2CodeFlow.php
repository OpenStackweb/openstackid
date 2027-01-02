<?php namespace Tests\Traits;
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
use Illuminate\Support\Facades\Session;
use LaravelDoctrine\ORM\Facades\EntityManager;
use OAuth2\OAuth2Protocol;
use Tests\StubServerConfigurationService;
use Utils\Services\IAuthService;
use Utils\Services\UtilsServiceCatalog;

/**
 * Trait OAuth2CodeFlow
 * Runs the authorization code flow (offline access, refresh token rotation) of a seeded client for a seeded user,
 * and the token endpoint calls a client makes afterwards.
 * @package Tests\Traits
 */
trait OAuth2CodeFlow
{
    private const ClientId     = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';
    private const ClientSecret = 'ITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhg';

    private User $user;

    private string $current_realm;

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        // do not depend on the SSL_ENABLED of the environment (the ssl middleware would redirect to https)
        Config::set('server.ssl_enabled', false);
        $this->current_realm = Config::get('app.url');
        $this->user = EntityManager::getRepository(User::class)->findOneBy(['email' => 'sebastian@tipit.net']);
        Session::start();
        $this->be($this->user, 'web');
    }

    public function createApplication()
    {
        $app = parent::createApplication();
        $app->singleton(UtilsServiceCatalog::ServerConfigurationService, StubServerConfigurationService::class);
        return $app;
    }

    private function clientAuthHeader(): array
    {
        return ["HTTP_Authorization" => " Basic " . base64_encode(self::ClientId . ':' . self::ClientSecret)];
    }

    /**
     * Runs the authorization endpoint (offline access by default) for the current user.
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    private function authorize(string $access_type = OAuth2Protocol::OAuth2Protocol_AccessType_Offline)
    {
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);

        return $this->action("POST", "OAuth2\OAuth2ProviderController@auth", [
            OAuth2Protocol::OAuth2Protocol_ClientId     => self::ClientId,
            OAuth2Protocol::OAuth2Protocol_RedirectUri  => 'https://www.test.com/oauth2',
            OAuth2Protocol::OAuth2Protocol_ResponseType => OAuth2Protocol::OAuth2Protocol_ResponseType_Code,
            OAuth2Protocol::OAuth2Protocol_Scope        => sprintf('%s/resource-server/read', $this->current_realm),
            OAuth2Protocol::OAuth2Protocol_AccessType   => $access_type,
        ], [], [], []);
    }

    /**
     * @return string the authorization code issued to the current user
     */
    private function issueCode(string $access_type = OAuth2Protocol::OAuth2Protocol_AccessType_Offline): string
    {
        $response = $this->authorize($access_type);
        $query = [];
        parse_str(parse_url($response->getTargetUrl())['query'], $query);
        $this->assertArrayHasKey('code', $query);
        return $query['code'];
    }

    private function exchangeCode(string $code)
    {
        return $this->action("POST", "OAuth2\OAuth2ProviderController@token", [
            'code'         => $code,
            'redirect_uri' => 'https://www.test.com/oauth2',
            'grant_type'   => OAuth2Protocol::OAuth2Protocol_GrantType_AuthCode,
        ], [], [], [], $this->clientAuthHeader());
    }

    /**
     * Runs the auth code flow (offline access) for the current user.
     * @return array [access_token, refresh_token]
     */
    private function issueTokens(): array
    {
        $response = $this->exchangeCode($this->issueCode());

        $this->assertResponseStatus(200);
        $content = json_decode($response->getContent());
        $this->assertNotEmpty($content->access_token);
        $this->assertNotEmpty($content->refresh_token);

        return [$content->access_token, $content->refresh_token];
    }

    /**
     * Each HTTP request (or queue worker) of production starts with an empty entity manager: reload the user
     * so the tokens issued by the previous steps of the test are seen.
     */
    private function freshRequestContext(): void
    {
        EntityManager::refresh($this->user);
        $this->be($this->user, 'web');
    }

    /**
     * The token endpoint and the introspection endpoint are called by clients (client credentials),
     * never with a web session of the user.
     */
    private function asClientOnly(): void
    {
        $this->app['auth']->forgetGuards();
    }

    private function refresh(string $refresh_token)
    {
        $this->asClientOnly();
        return $this->action("POST", "OAuth2\OAuth2ProviderController@token", [
            'refresh_token' => $refresh_token,
            'grant_type'    => OAuth2Protocol::OAuth2Protocol_GrantType_RefreshToken,
        ], [], [], [], $this->clientAuthHeader());
    }

    private function introspect(string $access_token)
    {
        $this->asClientOnly();
        return $this->action("POST", "OAuth2\OAuth2ProviderController@introspection", [
            'token' => $access_token,
        ], [], [], [], $this->clientAuthHeader());
    }
}
