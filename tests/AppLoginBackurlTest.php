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

use App\Http\Middleware\Authenticate;
use Auth\User;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use OAuth2\OAuth2Protocol;
use OpenId\OpenIdProtocol;
use Tests\Concerns\CreatesPlainUsers;
use Utils\Services\IAuthService;
use Utils\Services\UtilsServiceCatalog;

/**
 * Class AppLoginBackurlTest
 *
 * A guest who opens a protected IDP page is sent to login and the page is kept in the session
 * ("backurl") to return to it. When the guest signs in from an application instead, the sign-in
 * belongs to the application: the kept page must neither replace its consent screen nor come up
 * later.
 */
final class AppLoginBackurlTest extends OpenStackIDBaseTestCase
{
    use CreatesPlainUsers;

    // seeded by TestSeeder
    private const ClientId = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';
    private const RedirectUri = 'https://www.test.com/oauth2';

    private const ProfilePath = '/accounts/user/profile';
    private const EarlierPage = self::ProfilePath . '?from=earlier';

    private User $user;

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        App::singleton(UtilsServiceCatalog::ServerConfigurationService, StubServerConfigurationService::class);
        Session::start();
        $this->user = $this->createPlainUser('carla');
    }

    private function openProtectedPageAsGuest(): void
    {
        $this->assertTrue(Auth::guest());
        $response = $this->call('GET', self::EarlierPage);
        $this->assertResponseStatus(302);
        $this->assertStringContainsString('/auth/login', $response->getTargetUrl());
        $this->assertStringEndsWith(self::EarlierPage, Session::get(Authenticate::BackurlSessionKey));
    }

    private function authorize(array $extra = [])
    {
        $response = $this->action('POST', 'OAuth2\OAuth2ProviderController@auth', array_merge([
            'client_id'     => self::ClientId,
            'redirect_uri'  => self::RedirectUri,
            'response_type' => 'code',
            'scope'         => 'openid profile email',
            'state'         => 's123',
        ], $extra));
        $this->assertResponseStatus(302);
        return $response;
    }

    private function postLogin()
    {
        $response = $this->action('POST', 'UserController@postLogin', [
            'username' => $this->user->getEmail(),
            'password' => self::$plainUserPassword,
            'flow'     => 'password',
            '_token'   => Session::token(),
        ]);
        $this->assertResponseStatus(302);
        $this->assertTrue(Auth::check(), sprintf('login failed: %s', $response->getTargetUrl()));
        return $response;
    }

    private function resumeAuthorization()
    {
        $response = $this->action('GET', 'OAuth2\OAuth2ProviderController@auth');
        $this->assertResponseStatus(302);
        return $response;
    }

    private function assertConsentScreenIsShown(string $url): void
    {
        $this->assertStringEndsWith('/accounts/user/consent', $url);
        $response = $this->call('GET', $url);
        $this->assertSame
        (
            200,
            $response->getStatusCode(),
            sprintf('consent was replaced by a redirect to %s', $response->headers->get('Location'))
        );
    }

    private function allowAndReturnToTheApplication(): void
    {
        $this->action('POST', 'UserController@postConsent', [
            'trust'  => IAuthService::AuthorizationResponse_AllowOnce,
            '_token' => Session::token(),
        ]);
        $this->assertResponseStatus(302);
        $this->assertReturnsToTheApplication($this->resumeAuthorization()->getTargetUrl());
    }

    private function assertReturnsToTheApplication(string $url): void
    {
        $this->assertStringStartsWith(self::RedirectUri, $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query);
        $this->assertSame('s123', $query['state']);
    }

    private function giveConsentAndSignOut(): void
    {
        $this->authorize();
        $this->postLogin();
        $this->assertConsentScreenIsShown($this->resumeAuthorization()->getTargetUrl());
        $this->allowAndReturnToTheApplication();
        $this->call('GET', '/accounts/user/logout');
    }

    /**
     * An id_token_hint, an inline one-time code or setting a password do it.
     */
    private function signInWithoutTheLoginForm(): void
    {
        Auth::login($this->user);
        app(IAuthService::class)->registerPrincipal($this->user);
    }

    private function assertProfileIsShown(): void
    {
        $response = $this->call('GET', self::ProfilePath);
        $this->assertSame
        (
            200,
            $response->getStatusCode(),
            sprintf('the page was replaced by a redirect to %s', $response->headers->get('Location'))
        );
    }

    public function testOAuth2LoginShowsConsentAndReturnsToTheApplication(): void
    {
        $this->openProtectedPageAsGuest();

        $this->authorize();
        $this->postLogin();

        $this->assertConsentScreenIsShown($this->resumeAuthorization()->getTargetUrl());
        $this->allowAndReturnToTheApplication();
    }

    public function testConsentIsShownToAUserSignedInWithoutTheLoginForm(): void
    {
        $this->openProtectedPageAsGuest();

        $this->signInWithoutTheLoginForm();

        $this->assertConsentScreenIsShown($this->authorize()->getTargetUrl());
        $this->allowAndReturnToTheApplication();
    }

    /**
     * The user already consented, so the sign-in never goes through a protected page.
     */
    public function testLoginWithoutConsentDoesNotLeaveTheEarlierPagePending(): void
    {
        $this->giveConsentAndSignOut();

        $this->openProtectedPageAsGuest();
        $this->authorize();
        $this->postLogin();
        $this->assertReturnsToTheApplication($this->resumeAuthorization()->getTargetUrl());

        $this->assertProfileIsShown();
    }

    public function testSignInWithoutLoginFormNorConsentDoesNotLeaveTheEarlierPagePending(): void
    {
        $this->giveConsentAndSignOut();

        $this->openProtectedPageAsGuest();
        $this->signInWithoutTheLoginForm();
        $this->assertReturnsToTheApplication($this->authorize()->getTargetUrl());

        $this->assertProfileIsShown();
    }

    public function testOpenIdLoginShowsConsent(): void
    {
        $this->openProtectedPageAsGuest();

        $this->action('POST', 'OpenId\OpenIdProviderController@endpoint', [
            OpenIdProtocol::param(OpenIdProtocol::OpenIDProtocol_NS)        => OpenIdProtocol::OpenID2MessageType,
            OpenIdProtocol::param(OpenIdProtocol::OpenIDProtocol_Mode)      => OpenIdProtocol::SetupMode,
            OpenIdProtocol::param(OpenIdProtocol::OpenIDProtocol_Realm)     => 'https://www.newsite.com/',
            OpenIdProtocol::param(OpenIdProtocol::OpenIDProtocol_ReturnTo)  => 'https://www.newsite.com/return_to/',
            OpenIdProtocol::param(OpenIdProtocol::OpenIDProtocol_Identity)  => 'http://specs.openid.net/auth/2.0/identifier_select',
            OpenIdProtocol::param(OpenIdProtocol::OpenIDProtocol_ClaimedId) => 'http://specs.openid.net/auth/2.0/identifier_select',
        ]);
        $this->assertResponseStatus(302);
        $this->postLogin();

        $response = $this->action('GET', 'OpenId\OpenIdProviderController@endpoint');
        $this->assertResponseStatus(302);
        $this->assertConsentScreenIsShown($response->getTargetUrl());
    }

    public function testLoginOnTheIdpStillReturnsToTheProtectedPage(): void
    {
        $this->openProtectedPageAsGuest();

        $response = $this->call('GET', $this->postLogin()->getTargetUrl());

        $this->assertResponseStatus(302);
        $this->assertStringEndsWith(self::EarlierPage, $response->getTargetUrl());
    }

    /**
     * prompt=none: an application checks in the background whether there is a session.
     */
    public function testSilentRequestOfAnApplicationKeepsTheProtectedPageOfAGuest(): void
    {
        $this->openProtectedPageAsGuest();

        $response = $this->authorize([OAuth2Protocol::OAuth2Protocol_Prompt => OAuth2Protocol::OAuth2Protocol_Prompt_None]);
        $this->assertStringContainsString('login_required', $response->getTargetUrl());

        $response = $this->call('GET', $this->postLogin()->getTargetUrl());

        $this->assertResponseStatus(302);
        $this->assertStringEndsWith(self::EarlierPage, $response->getTargetUrl());
    }
}
