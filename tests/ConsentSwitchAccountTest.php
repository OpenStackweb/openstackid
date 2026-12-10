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

use App\libs\OAuth2\Repositories\IOAuth2OTPRepository;
use Auth\User;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use LaravelDoctrine\ORM\Facades\EntityManager;
use OAuth2\OAuth2Protocol;
use OAuth2\Services\IMementoOAuth2SerializerService;
use Tests\Concerns\CreatesPlainUsers;
use Tests\Concerns\FakesSocialLogin;
use Tests\Concerns\RememberedAccountsCookie;
use Utils\Services\IAuthService;
use Utils\Services\UtilsServiceCatalog;

/**
 * Class ConsentSwitchAccountTest
 *
 * "Not you? Switch account" on the OAuth2 consent screen: the IDP session of the current user is ended
 * but the pending authorization request (the memento) must survive so the flow resumes for whoever logs
 * in next. With remembered accounts, the login route then shows the account chooser.
 */
final class ConsentSwitchAccountTest extends OpenStackIDBaseTestCase
{
    use CreatesPlainUsers;
    use FakesSocialLogin;
    use RememberedAccountsCookie;

    // seeded by TestSeeder
    private const ClientId = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';
    private const RedirectUri = 'https://www.test.com/oauth2';

    private User $userA;
    private User $userB;

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        App::singleton(UtilsServiceCatalog::ServerConfigurationService, StubServerConfigurationService::class);
        Session::start();
        $this->userA = $this->createPlainUser('alice');
        $this->userB = $this->createPlainUser('bruno');
    }

    private function authorizeParams(array $extra = []): array
    {
        return array_merge([
            'client_id' => self::ClientId,
            'redirect_uri' => self::RedirectUri,
            'response_type' => 'code',
            'scope' => 'openid profile email',
            'state' => 's123',
        ], $extra);
    }

    private function mementoState(): ?array
    {
        $memento = app(IMementoOAuth2SerializerService::class)->load();
        return is_null($memento) ? null : $memento->getState();
    }

    /**
     * Starts an authorize request as a guest, logs in with the given user and resumes it,
     * leaving the user on the consent screen.
     */
    private function loginAndReachConsent(User $user, array $extra = []): void
    {
        $this->action('POST', 'OAuth2\OAuth2ProviderController@auth', $this->authorizeParams($extra));
        $this->assertResponseStatus(302);

        $this->loginAndResume($user);
    }

    private function loginAndResume(User $user): void
    {
        $response = $this->action('POST', 'UserController@postLogin', [
            'username' => $user->getEmail(),
            'password' => self::$plainUserPassword,
            'flow' => 'password',
            '_token' => Session::token(),
        ]);
        $this->assertResponseStatus(302);
        $this->assertTrue(Auth::check(), sprintf('login failed for %s: %s', $user->getEmail(), $response->getTargetUrl()));

        $response = $this->action('GET', 'OAuth2\OAuth2ProviderController@auth');
        $this->assertResponseStatus(302);
        $this->assertStringContainsString('/accounts/user/consent', $response->getTargetUrl());
    }

    private function postSwitchAccount()
    {
        return $this->action('POST', 'UserController@switchAccount', ['_token' => Session::token()]);
    }

    private function consentAndGetCode(): array
    {
        $this->action('POST', 'UserController@postConsent', [
            'trust' => IAuthService::AuthorizationResponse_AllowOnce,
            '_token' => Session::token(),
        ]);
        $this->assertResponseStatus(302);

        $response = $this->action('GET', 'OAuth2\OAuth2ProviderController@auth');
        $this->assertResponseStatus(302);
        $this->assertStringStartsWith(self::RedirectUri, $response->getTargetUrl());

        parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY), $query);
        return $query;
    }

    public function testSwitchAccountKeepsAuthorizationRequestAndResumesForNewUser(): void
    {
        $this->loginAndReachConsent($this->userA);

        $response = $this->action('GET', 'UserController@getConsent');
        $this->assertResponseStatus(200);
        $this->assertStringContainsString('Not you?', $response->getContent());
        $this->assertStringContainsString('Switch account', $response->getContent());
        // reactapp_layout sets <base target="_blank">: without its own target the switch opens a new tab
        $this->assertMatchesRegularExpression(
            '#<form(?=[^>]*switch-account)(?=[^>]*target="_self")[^>]*>#',
            $response->getContent()
        );

        $response = $this->postSwitchAccount();

        $this->assertResponseStatus(302);
        $this->assertStringContainsString('/auth/login', $response->getTargetUrl());
        $this->assertTrue(Auth::guest());

        $state = $this->mementoState();
        $this->assertNotNull($state, 'the pending authorization request must survive the switch');
        $this->assertSame(self::ClientId, $state['client_id']);
        $this->assertSame(self::RedirectUri, $state['redirect_uri']);
        $this->assertSame('s123', $state['state']);

        // the new user logs in and the same request resumes for them
        $this->loginAndResume($this->userB);
        $this->assertSame($this->userB->getEmail(), Auth::user()->getEmail());

        $query = $this->consentAndGetCode();
        $this->assertArrayHasKey('code', $query);
        $this->assertSame('s123', $query['state']);
    }

    /**
     * With remembered accounts the switch lands on the chooser; picking another account
     * pre-fills the login and the original request (state, client, redirect_uri) resumes.
     */
    public function testSwitchAccountLandsOnTheChooserAndPickingAnotherAccountResumesTheRequest(): void
    {
        $this->loginAndReachConsent($this->userA);
        $cookies = $this->rememberedAccountsCookie([$this->userA->getId(), $this->userB->getId()]);

        $response = $this->postSwitchAccount();
        $this->assertResponseStatus(302);

        // the browser follows the redirect to the login route, carrying idp_acc
        $this->call('GET', $response->getTargetUrl(), [], $cookies);
        $this->assertResponseStatus(302);
        $this->assertStringEndsWith('/auth/select-account', $this->response->headers->get('Location'));

        $this->call('GET', '/auth/select-account', [], $cookies);
        $this->assertResponseStatus(200);
        $this->assertStringContainsString($this->userB->getEmail(), $this->response->getContent());

        // pick B: the chooser links to the login pre-filled with B's email
        $this->call('GET', '/auth/login', [OAuth2Protocol::OAuth2Protocol_LoginHint => $this->userB->getEmail()], $cookies);
        $this->assertResponseStatus(200, 'a picked account must reach the login form, not bounce back to the chooser');

        $this->loginAndResume($this->userB);
        $this->assertSame($this->userB->getId(), Auth::user()->getId());

        $query = $this->consentAndGetCode();
        $this->assertArrayHasKey('code', $query);
        $this->assertSame('s123', $query['state']);
    }

    /**
     * Picking an account that must pass 2FA from the chooser never skips the challenge:
     * no session exists until the code is verified, and only then does the original
     * request resume, for that account.
     */
    public function testSwitchToAnEnforced2FAAccountRequiresTheChallengeBeforeTheRequestResumes(): void
    {
        // seeded super admin: member of an enforced 2FA group
        $admin = EntityManager::getRepository(User::class)->getByEmailOrName('sebastian@tipit.net');
        $this->assertNotNull($admin);
        $this->loginAndReachConsent($this->userA);
        $cookies = $this->rememberedAccountsCookie([$this->userA->getId(), $admin->getId()]);

        $response = $this->postSwitchAccount();
        $this->call('GET', $response->getTargetUrl(), [], $cookies);
        $this->assertStringEndsWith('/auth/select-account', $this->response->headers->get('Location'));

        $this->call('GET', '/auth/login', [OAuth2Protocol::OAuth2Protocol_LoginHint => $admin->getEmail()], $cookies);
        $this->assertResponseStatus(200);

        $this->action('POST', 'UserController@postLogin', [
            'username' => $admin->getEmail(),
            'password' => self::$plainUserPassword,
            'flow'     => 'password',
            '_token'   => Session::token(),
        ]);
        $this->assertResponseStatus(302);
        $this->assertTrue(Auth::guest(), 'no session before the second factor');
        $this->assertSame('2fa', Session::get('flow'));

        EntityManager::clear();
        $otps = App::make(IOAuth2OTPRepository::class)->getByUserNameNotRedeemed($admin->getEmail());
        $this->assertNotEmpty($otps, 'the challenge must have issued a code');
        $this->action('POST', 'UserController@verify2FA', [
            'otp_value'    => end($otps)->getValue(),
            'method'       => User::MFAMethod_OTP,
            'trust_device' => '0',
            '_token'       => Session::token(),
        ]);
        $this->assertTrue(Auth::check(), 'the verified code signs the picked account in');
        $this->assertSame($admin->getId(), Auth::user()->getId());

        $response = $this->action('GET', 'OAuth2\OAuth2ProviderController@auth');
        $this->assertStringContainsString('/accounts/user/consent', $response->getTargetUrl());
        $query = $this->consentAndGetCode();
        $this->assertArrayHasKey('code', $query);
        $this->assertSame('s123', $query['state']);
    }

    /**
     * A request that names a provider sends the login straight to it. After "Switch account"
     * that would hand the user back to the provider session they are leaving, so the provider
     * counts as served for this request: the login shows the chooser, and the picked account
     * signs in on the login form.
     */
    public function testSwitchAccountOnARequestThatNamesAProviderLandsOnTheChooser(): void
    {
        $this->loginAndReachConsent($this->userA, [OAuth2Protocol::OAuth2Protocol_Provider => 'facebook']);
        $cookies = $this->rememberedAccountsCookie([$this->userA->getId(), $this->userB->getId()]);

        $response = $this->postSwitchAccount();
        $this->assertResponseStatus(302);
        $this->assertContains(
            OAuth2Protocol::OAuth2Protocol_Provider,
            explode(' ', $this->mementoState()['processed_params'] ?? ''),
            'the mark must survive the logout with the pending request'
        );

        $this->call('GET', $response->getTargetUrl(), [], $cookies);
        $this->assertResponseStatus(302);
        $this->assertStringEndsWith('/auth/select-account', $this->response->headers->get('Location'));

        $this->call('GET', '/auth/login', [OAuth2Protocol::OAuth2Protocol_LoginHint => $this->userB->getEmail()], $cookies);
        $this->assertResponseStatus(200, 'a picked account must reach the login form, not the provider');

        $this->loginAndResume($this->userB);
        $this->assertSame($this->userB->getId(), Auth::user()->getId());

        $query = $this->consentAndGetCode();
        $this->assertArrayHasKey('code', $query);
        $this->assertSame('s123', $query['state']);
    }

    public function testSwitchAccountOnARequestThatNamesAProviderShowsTheLoginFormWithoutRememberedAccounts(): void
    {
        $this->loginAndReachConsent($this->userA, [OAuth2Protocol::OAuth2Protocol_Provider => 'facebook']);

        $response = $this->postSwitchAccount();
        $this->call('GET', $response->getTargetUrl());

        $this->assertResponseStatus(200, 'the user must be able to sign in as someone else, not be sent back to the provider');
    }

    /**
     * The provider is served for the switched request only: a request started afterwards
     * that names it goes to the provider again.
     */
    public function testARequestStartedAfterASwitchIsStillSentToTheProviderItNames(): void
    {
        $this->loginAndReachConsent($this->userA, [OAuth2Protocol::OAuth2Protocol_Provider => 'facebook']);
        $this->postSwitchAccount();

        $response = $this->action(
            'POST',
            'OAuth2\OAuth2ProviderController@auth',
            $this->authorizeParams([OAuth2Protocol::OAuth2Protocol_Provider => 'facebook'])
        );
        // with remembered accounts, so the chooser gate reads the new request too
        $this->call('GET', $response->getTargetUrl(), [], $this->rememberedAccountsCookie([$this->userA->getId(), $this->userB->getId()]));

        $this->assertResponseStatus(302);
        $this->assertStringEndsWith('/auth/login/facebook', $this->response->headers->get('Location'));
    }

    /**
     * After the switch the other account can still sign in through the provider, from the
     * chooser's link to a social-only account, and the original request resumes for it.
     */
    public function testAfterASwitchOnAProviderRequestTheChosenAccountSignsInThroughTheProvider(): void
    {
        $beto = $this->createSocialUser('beto', 'facebook');
        $this->fakeProvider('facebook', $beto->getEmail());
        $this->loginAndReachConsent($this->userA, [OAuth2Protocol::OAuth2Protocol_Provider => 'facebook']);
        $this->postSwitchAccount();

        $state = $this->stateOf($this->socialRedirect('facebook', [OAuth2Protocol::OAuth2Protocol_LoginHint => $beto->getEmail()]));
        $this->socialCallback('facebook', $state);
        $this->assertTrue(Auth::check());
        $this->assertSame($beto->getId(), Auth::user()->getId());

        $response = $this->action('GET', 'OAuth2\OAuth2ProviderController@auth');
        $this->assertStringContainsString('/accounts/user/consent', $response->getTargetUrl());
        $query = $this->consentAndGetCode();
        $this->assertArrayHasKey('code', $query);
        $this->assertSame('s123', $query['state']);
    }

    /**
     * The provider still holds the session of the account being left and returns it instead
     * of the chosen one: no one is signed in, and the login it falls back to shows the form
     * with the notice instead of sending the user to the provider again.
     */
    public function testAfterASwitchTheProviderReturningTheAccountBeingLeftSignsNoOneIn(): void
    {
        $beto = $this->createSocialUser('beto', 'facebook');
        $this->fakeProvider('facebook', $this->userA->getEmail());
        $this->loginAndReachConsent($this->userA, [OAuth2Protocol::OAuth2Protocol_Provider => 'facebook']);
        $this->postSwitchAccount();

        $state = $this->stateOf($this->socialRedirect('facebook', [OAuth2Protocol::OAuth2Protocol_LoginHint => $beto->getEmail()]));
        $response = $this->socialCallback('facebook', $state);
        $this->assertFalse(Auth::check(), 'the account being left must not be signed back in');
        $this->assertStringContainsString('use_another=1', $response->getTargetUrl());
        $this->assertStringContainsString('different account', (string)Session::get('flash_notice'));

        $this->call('GET', $response->getTargetUrl(), [], $this->rememberedAccountsCookie([$this->userA->getId(), $beto->getId()]));
        $this->assertResponseStatus(200, 'the login form with the notice, not a redirect back to the provider');
    }

    /**
     * An account that must pass 2FA, picked after a switch on a request that names a
     * provider: the challenge is shown on the login page and nothing sends the user to
     * the provider.
     */
    public function testSwitchOnAProviderRequestStillChallengesAnEnforced2FAAccount(): void
    {
        // seeded super admin: member of an enforced 2FA group
        $admin = EntityManager::getRepository(User::class)->getByEmailOrName('sebastian@tipit.net');
        $this->assertNotNull($admin);
        $this->loginAndReachConsent($this->userA, [OAuth2Protocol::OAuth2Protocol_Provider => 'facebook']);
        $cookies = $this->rememberedAccountsCookie([$this->userA->getId(), $admin->getId()]);
        $this->postSwitchAccount();

        $this->call('GET', '/auth/login', [OAuth2Protocol::OAuth2Protocol_LoginHint => $admin->getEmail()], $cookies);
        $this->assertResponseStatus(200);
        $response = $this->action('POST', 'UserController@postLogin', [
            'username' => $admin->getEmail(),
            'password' => self::$plainUserPassword,
            'flow'     => 'password',
            '_token'   => Session::token(),
        ]);
        $this->assertTrue(Auth::guest(), 'no session before the second factor');
        $this->assertSame('2fa', Session::get('flow'));

        $this->call('GET', $response->getTargetUrl(), [], $cookies);
        $this->assertResponseStatus(200, 'the challenge is rendered on the login page');

        EntityManager::clear();
        $otps = App::make(IOAuth2OTPRepository::class)->getByUserNameNotRedeemed($admin->getEmail());
        $this->assertNotEmpty($otps, 'the challenge must have issued a code');
        $this->action('POST', 'UserController@verify2FA', [
            'otp_value'    => end($otps)->getValue(),
            'method'       => User::MFAMethod_OTP,
            'trust_device' => '0',
            '_token'       => Session::token(),
        ]);
        $this->assertTrue(Auth::check(), 'the verified code signs the picked account in');
        $this->assertSame($admin->getId(), Auth::user()->getId());

        $response = $this->action('GET', 'OAuth2\OAuth2ProviderController@auth');
        $this->assertStringContainsString('/accounts/user/consent', $response->getTargetUrl());
        $query = $this->consentAndGetCode();
        $this->assertArrayHasKey('code', $query);
        $this->assertSame('s123', $query['state']);
    }

    public function testSwitchAccountReopensConsentPromptButKeepsLoginPromptProcessed(): void
    {
        $this->loginAndReachConsent($this->userA, [
            OAuth2Protocol::OAuth2Protocol_Prompt => 'login consent',
        ]);

        $before = explode(' ', $this->mementoState()['processed_params'] ?? '');
        $this->assertContains(OAuth2Protocol::OAuth2Protocol_Prompt_Consent, $before);

        $this->postSwitchAccount();
        $this->assertResponseStatus(302);

        $after = explode(' ', $this->mementoState()['processed_params'] ?? '');
        $this->assertNotContains(OAuth2Protocol::OAuth2Protocol_Prompt_Consent, $after);
        $this->assertContains(OAuth2Protocol::OAuth2Protocol_Prompt_Login, $after);
    }

    public function testConsentHidesSwitchAccountWhenRequestIsPinnedToAUser(): void
    {
        $this->loginAndReachConsent($this->userA, [
            OAuth2Protocol::OAuth2Protocol_LoginHint => $this->userA->getEmail(),
        ]);

        $response = $this->action('GET', 'UserController@getConsent');
        $this->assertResponseStatus(200);
        $this->assertStringNotContainsString('Switch account', $response->getContent());
    }

    public function testSwitchAccountIsRefusedWhenRequestIsPinnedToAUser(): void
    {
        $this->loginAndReachConsent($this->userA, [
            OAuth2Protocol::OAuth2Protocol_LoginHint => $this->userA->getEmail(),
        ]);
        $state = $this->mementoState();

        $this->postSwitchAccount();

        $this->assertResponseStatus(400);
        $this->assertTrue(Auth::check(), 'a pinned request must not log the user out');
        $this->assertSame($state, $this->mementoState());
    }

    public function testSwitchAccountWithoutPendingOAuth2RequestIsRejected(): void
    {
        Auth::login($this->userA);

        $this->postSwitchAccount();

        $this->assertResponseStatus(400);
        $this->assertTrue(Auth::check());
    }

    public function testSwitchAccountDoesNotRespondToGet(): void
    {
        $this->loginAndReachConsent($this->userA);

        $this->call('GET', '/accounts/user/consent/switch-account');

        $this->assertResponseStatus(405);
        $this->assertTrue(Auth::check());
    }
}
