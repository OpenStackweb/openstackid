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
use Illuminate\Support\Facades\Session;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Mockery;
use OAuth2\OAuth2Protocol;
use Utils\Services\IServerConfigurationService;

/**
 * POST /admin/server-config (AdminController@saveServerConfig) bounds OAuth2.IdToken.Lifetime.
 * The upper bound is the TTL of the logout revocation markers (AuthService): a longer id_token
 * would outlive them and its id_token_hint could log the user back in after logout.
 *
 * The configuration service is mocked so nothing is persisted.
 *
 * @package Tests
 */
final class AdminServerConfigIdTokenLifetimeTest extends BrowserKitTestCase
{
    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        $this->withoutMiddleware();
        $admin = EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']);
        $this->be($admin);
        Session::start();
    }

    private function payload(int|string $id_token_lifetime): array
    {
        return [
            'general-max-failed-login-attempts'                                 => 10,
            'general-max-failed-login-attempts-captcha'                         => 3,
            'openid-private-association-lifetime'                               => 120,
            'openid-session-association-lifetime'                               => 21600,
            'openid-nonce-lifetime'                                             => 360,
            'oauth2-auth-code-lifetime'                                         => 240,
            'oauth2-refresh-token-lifetime'                                     => 0,
            'oauth2-access-token-lifetime'                                      => 3600,
            'oauth2-access-token-refresh-jitter'                                => 0,
            'oauth2-id-token-lifetime'                                          => $id_token_lifetime,
            'oauth2-id-access-token-revoked-lifetime'                           => 3600,
            'oauth2-id-access-token-void-lifetime'                              => 3600,
            'oauth2-id-refresh-token-revoked-lifetime'                          => 3600,
            'oauth2-id-security-policy-minutes-without-exceptions'              => 10,
            'oauth2-id-security-policy-max-bearer-token-disclosure-attempts'    => 3,
            'oauth2-id-security-policy-max-invalid-client-exception-attempts'   => 3,
            'oauth2-id-security-policy-max-invalid-redeem-auth-code-attempts'   => 3,
            'oauth2-id-security-policy-max-invalid-client-credentials-attempts' => 3,
        ];
    }

    private function expectNothingSaved(): void
    {
        $mock = Mockery::mock(IServerConfigurationService::class);
        $mock->shouldNotReceive('saveConfigValue');
        $this->app->instance(IServerConfigurationService::class, $mock);
    }

    private function save(int|string $id_token_lifetime)
    {
        return $this->action('POST', 'AdminController@saveServerConfig', [], $this->payload($id_token_lifetime), [], []);
    }

    public function testRejectsLifetimeAboveTheRevocationMarkerTtl(): void
    {
        $this->expectNothingSaved();
        $this->save(OAuth2Protocol::MaxIdTokenLifetime + 1); // e.g. 40 days = 3456000
        $this->assertSessionHasErrors('oauth2-id-token-lifetime');
    }

    public function testRejectsLifetimeBelowTheMinimum(): void
    {
        $this->expectNothingSaved();
        $this->save(OAuth2Protocol::MinIdTokenLifetime - 1);
        $this->assertSessionHasErrors('oauth2-id-token-lifetime');
    }

    public function testAcceptsTheLimits(): void
    {
        $saved = [];
        $mock = Mockery::mock(IServerConfigurationService::class);
        $mock->shouldReceive('saveConfigValue')->andReturnUsing(function ($key, $value) use (&$saved) {
            if ($key === 'OAuth2.IdToken.Lifetime') $saved[] = (int)$value;
        });
        $this->app->instance(IServerConfigurationService::class, $mock);

        $limits = [OAuth2Protocol::MinIdTokenLifetime, 3600, OAuth2Protocol::MaxIdTokenLifetime];
        foreach ($limits as $lifetime) {
            $this->save($lifetime);
            $this->assertSessionMissing('errors');
        }
        $this->assertSame($limits, $saved);
    }
}
