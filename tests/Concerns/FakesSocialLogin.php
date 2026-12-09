<?php namespace Tests\Concerns;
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

use App\libs\Auth\Factories\UserFactory;
use Auth\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Session;
use Laravel\Socialite\Facades\Socialite;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Mockery;
use OAuth2\OAuth2Protocol;

/**
 * Trait FakesSocialLogin
 * A faked social provider and the two legs of its sign-in (redirect and callback),
 * plus users as a social sign-up leaves them.
 * @package Tests\Concerns
 */
trait FakesSocialLogin
{
    /**
     * A user as SocialLoginController registers it: the provider it came from, no password.
     */
    protected function createSocialUser(string $label, string $provider, string $domain = 'test.invalid'): User
    {
        $user = UserFactory::build([
            'first_name'        => ucfirst($label),
            'last_name'         => 'Social',
            'email'             => $label . '.' . uniqid() . '@' . $domain,
            'active'            => true,
            'email_verified'    => true,
            'identifier'        => $label . '.' . uniqid(),
            'external_id'       => uniqid(),
            'external_provider' => $provider,
        ]);
        EntityManager::persist($user);
        EntityManager::flush();
        $this->assertFalse($user->hasPasswordSet(), 'fixture: a social sign-up has no password');
        return $user;
    }

    /**
     * Fake the provider: its authorize redirect, and the account it returns on the callback.
     */
    protected function fakeProvider(string $provider, string $returned_email, bool $expects_login_hint = false, ?string $hint = null)
    {
        Config::set("services.$provider.client_id", 'test-client-id');
        Config::set("services.$provider.client_secret", 'test-client-secret');

        $driver = Mockery::mock(\Laravel\Socialite\Two\AbstractProvider::class);
        // like Socialite: a fresh OAuth state in the session and in the authorize URL
        $driver->shouldReceive('redirect')->andReturnUsing(function () {
            Session::put('state', $state = \Illuminate\Support\Str::random(40));
            return redirect('https://provider.test/authorize?state=' . $state);
        });
        if ($expects_login_hint) {
            $driver->shouldReceive('with')->once()->with([OAuth2Protocol::OAuth2Protocol_LoginHint => $hint])->andReturnSelf();
        } else {
            $driver->shouldNotReceive('with');
        }
        $driver->shouldReceive('user')->andReturn((new \Laravel\Socialite\Two\User())->map([
            'id' => 'social-' . uniqid(), 'email' => $returned_email, 'name' => 'Social User', 'avatar' => null,
        ]));
        Socialite::shouldReceive('driver')->with($provider)->andReturn($driver);
    }

    protected function socialRedirect(string $provider, array $query = [])
    {
        return $this->action('GET', 'SocialLoginController@redirect', array_merge(['provider' => $provider], $query));
    }

    /**
     * The OAuth state the provider would send back for that redirect.
     */
    protected function stateOf($redirect_response): string
    {
        parse_str((string)parse_url($redirect_response->getTargetUrl(), PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['state'] ?? null);
        return $query['state'];
    }

    protected function socialCallback(string $provider, string $state)
    {
        return $this->action('GET', 'SocialLoginController@callback', ['provider' => $provider, 'state' => $state]);
    }
}
