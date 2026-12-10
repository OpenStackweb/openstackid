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

use App\Services\Auth\IUserService;
use Auth\User;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Session;
use LaravelDoctrine\ORM\Facades\EntityManager;
use OAuth2\OAuth2Protocol;
use RyanChandler\LaravelCloudflareTurnstile\Facades\Turnstile;
use Tests\Concerns\CreatesPlainUsers;
use Tests\Concerns\FakesSocialLogin;
use Tests\Concerns\RememberedAccountsCookie;
use Utils\Services\IAuthService;
use Utils\Services\UtilsServiceCatalog;

/**
 * Class AccountChooserTest
 *
 * Remembered accounts (idp_acc cookie of user ids) and the account chooser page.
 *
 * @package Tests
 */
final class AccountChooserTest extends OpenStackIDBaseTestCase
{
    use CreatesPlainUsers;
    use FakesSocialLogin;
    use RememberedAccountsCookie;

    // seeded confidential client allowed to redirect to ChooserTestRedirectUri
    private const ChooserTestClientId = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';
    private const ChooserTestRedirectUri = 'https://www.test.com/oauth2';

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        Session::start();
    }

    private function postLogin(string $username, string $password)
    {
        return $this->action('POST', 'UserController@postLogin', [
            'username' => $username,
            'password' => $password,
            'flow'     => 'password',
            '_token'   => Session::token(),
        ]);
    }

    private function getLogin(array $query = [], array $cookies = [])
    {
        return $this->call('GET', '/auth/login', $query, $cookies);
    }

    // -------------------------------------------------------------------------
    // getLogin gate: guests with remembered accounts land on the chooser
    // -------------------------------------------------------------------------

    public function testGuestWithRememberedAccountsIsRedirectedToChooser(): void
    {
        $user = $this->createPlainUser('carol');

        $this->getLogin([], $this->rememberedAccountsCookie([$user->getId()]));

        $this->assertResponseStatus(302);
        $this->assertStringEndsWith('/auth/select-account', $this->response->headers->get('Location'));
    }

    public function testGuestWithoutRememberedAccountsSeesLoginForm(): void
    {
        $this->getLogin();

        $this->assertResponseStatus(200);
    }

    /**
     * @dataProvider bypassProvider
     */
    public function testChooserIsBypassedWhenTheLoginAlreadyHasAContext(array $query, array $session): void
    {
        $user = $this->createPlainUser('dave');
        foreach ($session as $k => $v) Session::put($k, $v);

        $this->getLogin($query, $this->rememberedAccountsCookie([$user->getId()]));

        $this->assertResponseStatus(200);
    }

    public static function bypassProvider(): array
    {
        return [
            'login_hint in the query'           => [['login_hint' => 'someone@test.invalid'], []],
            'use another account'               => [['use_another' => '1'], []],
            'identity already in the session'   => [[], ['username' => 'someone@test.invalid']],
            'pending 2FA / OTP flow'            => [[], ['flow' => '2fa']],
        ];
    }

    public function testUseAnotherAccountSurvivesRefreshWithoutTheQueryString(): void
    {
        $user = $this->createPlainUser('erin');
        $cookies = $this->rememberedAccountsCookie([$user->getId()]);

        $this->getLogin(['use_another' => '1'], $cookies);
        $this->getLogin([], $cookies);

        $this->assertResponseStatus(200, 'the form must not bounce back to the chooser while the user is adding another account');
    }

    public function testAuthenticatedUserIsNotSentToChooser(): void
    {
        $user = $this->createPlainUser('frank');
        $this->postLogin($user->getEmail(), self::$plainUserPassword);
        $this->assertTrue(Auth::check());

        $this->getLogin([], $this->rememberedAccountsCookie([$user->getId()]));

        $location = (string)$this->response->headers->get('Location');
        $this->assertStringNotContainsString('select-account', $location);
    }

    public function testALoginThatFailsValidationShowsItsErrorInsteadOfTheChooser(): void
    {
        $user = $this->createPlainUser('vera');

        $response = $this->postLogin($user->getEmail(), '   ');
        $this->assertResponseStatus(302);
        $this->assertFalse(Auth::check());

        $this->call('GET', $response->getTargetUrl(), [], $this->rememberedAccountsCookie([$user->getId()]));

        $this->assertResponseStatus(200, 'the login page must show the error, not bounce to the chooser');
        $this->assertStringContainsString('The password field is required.', $this->response->getContent());
    }

    // -------------------------------------------------------------------------
    // Chooser page
    // -------------------------------------------------------------------------

    public function testChooserListsRememberedAccountsNewestFirst(): void
    {
        $older = $this->createPlainUser('gina');
        $newer = $this->createPlainUser('hank');

        $this->call('GET', '/auth/select-account', [], $this->rememberedAccountsCookie([$newer->getId(), $older->getId()]));

        $this->assertResponseStatus(200, substr(strip_tags((string)$this->response->getContent()), 0, 600));
        $content = $this->response->getContent();
        $this->assertStringContainsString($newer->getEmail(), $content);
        $this->assertStringContainsString($older->getEmail(), $content);
        $this->assertLessThan(strpos($content, $older->getEmail()), strpos($content, $newer->getEmail()));
    }

    public function testChooserPageLoadsItsBundleAndStylesheet(): void
    {
        $user = $this->createPlainUser('ivan');

        $this->call('GET', '/auth/select-account', [], $this->rememberedAccountsCookie([$user->getId()]));

        $this->assertResponseStatus(200);
        $content = $this->response->getContent();
        $this->assertStringContainsString('assets/selectAccount.js', $content);
        // webpack extracts the page's styles to their own file; without it the card renders unstyled
        $this->assertStringContainsString('assets/css/selectAccount.css', $content);
    }

    public function testChooserPrunesUnknownUsersAndFallsBackToTheLoginForm(): void
    {
        $this->call('GET', '/auth/select-account', [], $this->rememberedAccountsCookie([999999991, 999999992]));

        $this->assertResponseStatus(302);
        $this->assertStringContainsString('use_another=1', $this->response->headers->get('Location'));
        $this->assertSame([], $this->responseAccountIds(), 'stale ids must be dropped so /auth/login can never loop');
    }

    public function testChooserKeepsOnlyUsersThatCanStillLogin(): void
    {
        $alive = $this->createPlainUser('ivy');
        $gone = $this->createPlainUser('jack');
        $gone->deActivate();
        EntityManager::flush();

        $this->call('GET', '/auth/select-account', [], $this->rememberedAccountsCookie([$gone->getId(), $alive->getId()]));

        $this->assertResponseStatus(200);
        $this->assertSame([$alive->getId()], $this->responseAccountIds());
        $this->assertStringNotContainsString($gone->getEmail(), $this->response->getContent());
    }

    public function testChooserConfigIsEscapedForTheScriptContext(): void
    {
        $user = $this->createPlainUser('kate');
        $user->setFirstName("O'Brien\\</script><b>");
        EntityManager::flush();

        $this->call('GET', '/auth/select-account', [], $this->rememberedAccountsCookie([$user->getId()]));

        $this->assertResponseStatus(200);
        $content = $this->response->getContent();
        $this->assertStringNotContainsString("O'Brien\\</script>", $content, 'a name must not be able to close the config script');
        $this->assertStringContainsString('\u003C\/script\u003E', $content, 'the name must be JSON-escaped inside the config');
        $this->assertStringNotContainsString('<b>', $content);
    }

    // -------------------------------------------------------------------------
    // Accounts created through a social provider, without a password
    // -------------------------------------------------------------------------

    private function enableProvider(string $provider, string $tenants = ''): void
    {
        Config::set("services.$provider.client_id", 'test-client-id');
        Config::set("services.$provider.client_secret", 'test-client-secret');
        Config::set("services.$provider.tenants", $tenants);
    }

    /**
     * The config the chooser page hands to its React bundle.
     */
    private function chooserConfig(array $cookies, array $query = []): array
    {
        $this->call('GET', '/auth/select-account', $query, $cookies);
        $this->assertResponseStatus(200);
        $this->assertSame(1, preg_match('/const config = (.*);/', (string)$this->response->getContent(), $m));
        return json_decode($m[1], true);
    }

    /**
     * The chooser's accounts, keyed by user id.
     */
    private function chooserAccounts(array $cookies, array $query = []): array
    {
        return array_column($this->chooserConfig($cookies, $query)['accounts'], null, 'id');
    }

    private function socialLinkFor(User $user, string $provider, array $extra = []): string
    {
        return route('social_login', array_merge(
            ['provider' => $provider, OAuth2Protocol::OAuth2Protocol_LoginHint => $user->getEmail()],
            $extra
        ));
    }

    public function testSocialAccountWithoutAPasswordLinksStraightToItsProvider(): void
    {
        $this->enableProvider('facebook');
        $social = $this->createSocialUser('sofi', 'facebook');
        $plain = $this->createPlainUser('pablo');

        $accounts = $this->chooserAccounts($this->rememberedAccountsCookie([$social->getId(), $plain->getId()]));

        $this->assertSame(
            $this->socialLinkFor($social, 'facebook'),
            $accounts[$social->getId()]['login_url'],
            'a password step is a dead end for an account that has no password; the link names the chosen account'
        );
        $this->assertStringContainsString(
            'login_hint=' . urlencode($plain->getEmail()),
            $accounts[$plain->getId()]['login_url'],
            'accounts with a password keep the pre-filled login'
        );
    }

    public function testSocialAccountWithAPasswordKeepsThePreFilledLogin(): void
    {
        $this->enableProvider('facebook');
        $user = $this->createSocialUser('sara', 'facebook');
        $user->setPassword(self::$plainUserPassword);
        EntityManager::flush();

        $accounts = $this->chooserAccounts($this->rememberedAccountsCookie([$user->getId()]));

        $this->assertStringContainsString('login_hint=', $accounts[$user->getId()]['login_url']);
    }

    public function testSocialAccountWhoseProviderIsNotOfferedKeepsThePreFilledLogin(): void
    {
        Config::set('services.facebook.client_id', null);
        $user = $this->createSocialUser('susi', 'facebook');

        $accounts = $this->chooserAccounts($this->rememberedAccountsCookie([$user->getId()]));

        $this->assertStringContainsString(
            'login_hint=',
            $accounts[$user->getId()]['login_url'],
            'a provider the login page does not offer must not be linked'
        );
    }

    public function testSocialLinkFollowsTheTenantOfThePendingOAuth2Request(): void
    {
        App::singleton(
            UtilsServiceCatalog::ServerConfigurationService,
            StubServerConfigurationService::class
        );
        // the provider is exclusive to tenant "acme", as the login page would apply it
        $this->enableProvider('facebook', 'acme');
        $user = $this->createSocialUser('sol', 'facebook');
        $cookies = $this->rememberedAccountsCookie([$user->getId()]);

        $this->assertStringContainsString(
            'login_hint=',
            $this->chooserAccounts($cookies)[$user->getId()]['login_url'],
            'without the tenant the login page would not offer the provider'
        );

        $response = $this->action('POST', 'OAuth2\OAuth2ProviderController@auth', [
            'client_id'     => self::ChooserTestClientId,
            'redirect_uri'  => self::ChooserTestRedirectUri,
            'response_type' => 'code',
            'scope'         => 'openid profile email',
            'state'         => 'tenant-state',
            'tenant'        => 'acme',
        ]);

        // the login strategy reads the tenant from the memento and hands it to the chooser
        $this->call('GET', $response->getTargetUrl(), [], $cookies);
        $this->assertStringEndsWith('/auth/select-account?tenant=acme', (string)$this->response->headers->get('Location'));

        $this->assertSame(
            $this->socialLinkFor($user, 'facebook', ['tenant' => 'acme']),
            $this->chooserAccounts($cookies, ['tenant' => 'acme'])[$user->getId()]['login_url']
        );
    }

    public function testExplicitTenantSurvivesTheChooser(): void
    {
        // a standalone login (no OAuth2 request) whose tenant decides the social providers
        $this->enableProvider('facebook', 'acme');
        $social = $this->createSocialUser('sami', 'facebook');
        $plain = $this->createPlainUser('pepa');
        $cookies = $this->rememberedAccountsCookie([$social->getId(), $plain->getId()]);

        $this->getLogin(['tenant' => 'acme'], $cookies);
        $this->assertStringEndsWith('/auth/select-account?tenant=acme', (string)$this->response->headers->get('Location'));

        $config = $this->chooserConfig($cookies, ['tenant' => 'acme']);
        $accounts = array_column($config['accounts'], null, 'id');

        $this->assertSame(
            $this->socialLinkFor($social, 'facebook', ['tenant' => 'acme']),
            $accounts[$social->getId()]['login_url'],
            'the provider is offered for tenant acme'
        );
        $this->assertStringContainsString('tenant=acme', $accounts[$plain->getId()]['login_url']);
        $this->assertStringContainsString('tenant=acme', $config['useAnotherUrl']);
        $this->assertStringContainsString('tenant=acme', $config['removeAccountEndpoint']);
    }

    public function testRemoveEndpointKeepsAnExplicitTenantInTheLinksItReturns(): void
    {
        $this->enableProvider('facebook', 'acme');
        $social = $this->createSocialUser('seba', 'facebook');
        $plain = $this->createPlainUser('paco');

        $this->call('POST', '/auth/select-account/remove?tenant=acme', ['id' => $plain->getId(), '_token' => Session::token()],
            $this->rememberedAccountsCookie([$social->getId(), $plain->getId()]));

        $this->assertResponseStatus(200);
        $accounts = json_decode($this->response->getContent(), true)['accounts'];
        $this->assertSame($this->socialLinkFor($social, 'facebook', ['tenant' => 'acme']), $accounts[0]['login_url']);
    }

    // -------------------------------------------------------------------------
    // The social hand-off signs in the account that was chosen, or no one
    // -------------------------------------------------------------------------

    public function testSocialCallbackSignsInTheChosenAccount(): void
    {
        $beto = $this->createSocialUser('beto', 'facebook');
        $this->fakeProvider('facebook', $beto->getEmail());

        $state = $this->stateOf($this->socialRedirect('facebook', [OAuth2Protocol::OAuth2Protocol_LoginHint => $beto->getEmail()]));
        $this->socialCallback('facebook', $state);

        $this->assertTrue(Auth::check());
        $this->assertSame($beto->getId(), Auth::user()->getId());
    }

    public function testChosenAccountMatchesWhateverFormOfAnInternationalDomainTheProviderReturns(): void
    {
        $user = $this->createSocialUser('ines', 'facebook', 'bücher.example');
        $this->assertStringContainsString('@bücher.example', $user->getEmail(), 'fixture: the chooser hint is the decoded address');
        $this->fakeProvider('facebook', str_replace('@bücher.example', '@xn--bcher-kva.example', $user->getEmail()));

        $state = $this->stateOf($this->socialRedirect('facebook', [OAuth2Protocol::OAuth2Protocol_LoginHint => $user->getEmail()]));
        $this->socialCallback('facebook', $state);

        $this->assertTrue(Auth::check(), 'the same account in its punycode form is not "another account"');
        $this->assertSame($user->getId(), Auth::user()->getId());
    }

    public function testSocialCallbackRefusesAnotherAccountThanTheChosenOne(): void
    {
        // the browser is still signed in to the provider as ana; the user picked beto
        $ana = $this->createSocialUser('ana', 'facebook');
        $beto = $this->createSocialUser('beto', 'facebook');
        $this->fakeProvider('facebook', $ana->getEmail());

        $state = $this->stateOf($this->socialRedirect('facebook', [OAuth2Protocol::OAuth2Protocol_LoginHint => $beto->getEmail(), 'tenant' => 'acme']));
        $response = $this->socialCallback('facebook', $state);

        $this->assertFalse(Auth::check(), 'another account than the chosen one must not be signed in');
        $this->assertStringContainsString('/auth/login?', $response->getTargetUrl());
        $this->assertStringContainsString('use_another=1', $response->getTargetUrl(), 'back to the plain login, with its provider buttons');
        $this->assertStringContainsString('tenant=acme', $response->getTargetUrl());
        $this->assertStringContainsString('different account', (string)Session::get('flash_notice'));
    }

    public function testSocialCallbackDoesNotRegisterAnUnknownAccountInsteadOfTheChosenOne(): void
    {
        $beto = $this->createSocialUser('beto', 'facebook');
        $stranger = 'stranger.' . uniqid() . '@test.invalid';
        $this->fakeProvider('facebook', $stranger);

        $state = $this->stateOf($this->socialRedirect('facebook', [OAuth2Protocol::OAuth2Protocol_LoginHint => $beto->getEmail()]));
        $this->socialCallback('facebook', $state);

        $this->assertFalse(Auth::check());
        $this->assertNull(
            EntityManager::getRepository(User::class)->findOneBy(['email' => $stranger]),
            'no account is created for the provider\'s other user'
        );
    }

    public function testGenericSocialButtonIsNotHeldToAnEarlierChoice(): void
    {
        // the user picked beto, came back, and used the plain "Continue with Facebook" button
        $ana = $this->createSocialUser('ana', 'facebook');
        $beto = $this->createSocialUser('beto', 'facebook');
        $this->fakeProvider('facebook', $ana->getEmail());

        $this->socialRedirect('facebook', [OAuth2Protocol::OAuth2Protocol_LoginHint => $beto->getEmail()]);
        $generic = $this->stateOf($this->socialRedirect('facebook'));
        $this->socialCallback('facebook', $generic);

        $this->assertTrue(Auth::check());
        $this->assertSame($ana->getId(), Auth::user()->getId());
    }

    public function testAChoiceSurvivesAGenericSignInStartedInAnotherTab(): void
    {
        // tab 1 picks beto (apple, whose callback outlives a later redirect); tab 2 uses the
        // plain facebook button; apple then returns ana to tab 1
        $ana = $this->createSocialUser('ana', 'apple');
        $beto = $this->createSocialUser('beto', 'apple');
        $this->fakeProvider('apple', $ana->getEmail());
        $this->fakeProvider('facebook', $ana->getEmail());

        $tab1 = $this->stateOf($this->socialRedirect('apple', [OAuth2Protocol::OAuth2Protocol_LoginHint => $beto->getEmail()]));
        $this->socialRedirect('facebook');
        $this->socialCallback('apple', $tab1);

        $this->assertFalse(Auth::check(), 'tab 1 is still held to the account it chose');
    }

    public function testEachChoiceIsCheckedAgainstItsOwnAccount(): void
    {
        // tab 1 picks ana (apple), tab 2 then picks beto (facebook); tab 1 finishes first
        $ana = $this->createSocialUser('ana', 'apple');
        $beto = $this->createSocialUser('beto', 'facebook');
        $this->fakeProvider('apple', $ana->getEmail());
        $this->fakeProvider('facebook', $beto->getEmail());

        $tab1 = $this->stateOf($this->socialRedirect('apple', [OAuth2Protocol::OAuth2Protocol_LoginHint => $ana->getEmail()]));
        $this->socialRedirect('facebook', [OAuth2Protocol::OAuth2Protocol_LoginHint => $beto->getEmail()]);
        $this->socialCallback('apple', $tab1);

        $this->assertTrue(Auth::check(), 'a later choice in another tab does not refuse this one');
        $this->assertSame($ana->getId(), Auth::user()->getId());
    }

    public function testChosenAccountIsForwardedToOidcProvidersAsLoginHint(): void
    {
        $user = $this->createSocialUser('olga', 'okta');
        $this->fakeProvider('okta', $user->getEmail(), true, $user->getEmail());

        $response = $this->socialRedirect('okta', [OAuth2Protocol::OAuth2Protocol_LoginHint => $user->getEmail()]);

        $this->assertStringStartsWith('https://provider.test/authorize', $response->getTargetUrl());
    }

    public function testChosenAccountIsNotForwardedToProvidersWithoutLoginHint(): void
    {
        $user = $this->createSocialUser('fede', 'facebook');
        $this->fakeProvider('facebook', $user->getEmail());

        $response = $this->socialRedirect('facebook', [OAuth2Protocol::OAuth2Protocol_LoginHint => $user->getEmail()]);

        $this->assertStringStartsWith('https://provider.test/authorize', $response->getTargetUrl());
    }

    // -------------------------------------------------------------------------
    // Remove endpoint
    // -------------------------------------------------------------------------

    public function testRemoveEndpointIsCsrfProtected(): void
    {
        $route = app('router')->getRoutes()->getByAction('App\Http\Controllers\UserController@removeRememberedAccount');

        $this->assertNotNull($route, 'the remove route must exist');
        $this->assertSame(['POST'], array_values(array_diff($route->methods(), ['HEAD'])));
        $this->assertContains('csrf', $route->gatherMiddleware());
    }

    public function testRemoveEndpointDropsOnlyThatAccount(): void
    {
        $a = $this->createPlainUser('leo');
        $b = $this->createPlainUser('mia');

        $this->action('POST', 'UserController@removeRememberedAccount', [
            'id'     => $a->getId(),
            '_token' => Session::token(),
        ], [], $this->rememberedAccountsCookie([$a->getId(), $b->getId()]));

        $this->assertResponseStatus(200);
        $this->assertSame([$b->getId()], $this->responseAccountIds());
        $payload = json_decode($this->response->getContent(), true);
        $this->assertSame([$b->getEmail()], array_column($payload['accounts'], 'username'));
    }

    public function testRemoveEndpointRejectsAMissingId(): void
    {
        $this->action('POST', 'UserController@removeRememberedAccount', ['_token' => Session::token()]);

        $this->assertResponseStatus(412);
    }

    public function testPasswordLoginRecordsAccount(): void
    {
        $user = $this->createPlainUser('alice');

        $this->postLogin($user->getEmail(), self::$plainUserPassword);

        $this->assertResponseStatus(302);
        $this->assertTrue(Auth::check(), 'a plain user must sign in with the password');
        $this->assertSame([$user->getId()], $this->responseAccountIds());
    }

    public function testFailedPasswordLoginDoesNotRecordAccount(): void
    {
        $user = $this->createPlainUser('bob');

        $this->postLogin($user->getEmail(), 'wrong-password');

        $this->assertFalse(Auth::check());
        $this->assertNull($this->responseAccountIds(), 'only a successful sign-in may touch idp_acc');
    }

    public function testRegistrationThatSignsTheUserInRecordsAccount(): void
    {
        $email = 'register.' . uniqid() . '@test.invalid';

        $this->action('POST', 'Auth\RegisterController@register', [
            'first_name'            => 'Reg',
            'last_name'             => 'Istered',
            'country_iso_code'      => 'US',
            'email'                 => $email,
            'password'              => self::$plainUserPassword,
            'password_confirmation' => self::$plainUserPassword,
            'cf-turnstile-response' => Turnstile::fake()->dummy(),
            'agree_code_of_conduct' => 'true',
            // RegisterController signs the new user in only when it continues a relying party's flow
            'client_id'             => self::ChooserTestClientId,
            'redirect_uri'          => self::ChooserTestRedirectUri,
            '_token'                => Session::token(),
        ]);

        $this->assertTrue(Auth::check(), 'registration with a client must sign the new user in');
        $this->assertSame([Auth::user()->getId()], $this->responseAccountIds());
    }

    public function testInvitationPasswordSetRecordsAccount(): void
    {
        $email = 'invited.' . uniqid() . '@test.invalid';
        $request = App::make(IUserService::class)->createRegistrationRequest(self::ChooserTestClientId, [
            'email'      => $email,
            'first_name' => 'Invi',
            'last_name'  => 'Ted',
        ]);

        $this->action('POST', 'Auth\PasswordSetController@setPassword', [
            'token'                 => $request->getHash(),
            'first_name'            => 'Invi',
            'last_name'             => 'Ted',
            'country_iso_code'      => 'US',
            'password'              => self::$plainUserPassword,
            'password_confirmation' => self::$plainUserPassword,
            'cf-turnstile-response' => Turnstile::fake()->dummy(),
            '_token'                => Session::token(),
        ]);

        $this->assertTrue(Auth::check(), 'setting the password must sign the invited user in');
        $this->assertSame($email, Auth::user()->getEmail());
        $this->assertSame([Auth::user()->getId()], $this->responseAccountIds());
    }

    // -------------------------------------------------------------------------
    // End to end: picking an account never skips authentication, and an OAuth2
    // request survives the detour through the chooser.
    // -------------------------------------------------------------------------

    public function testPickingAnEnforced2FAAccountStillRequiresTheChallenge(): void
    {
        // seeded super admin: member of an enforced 2FA group
        $admin = EntityManager::getRepository(User::class)->getByEmailOrName('sebastian@tipit.net');
        $this->assertNotNull($admin);
        $cookies = $this->rememberedAccountsCookie([$admin->getId()]);

        $this->getLogin([], $cookies);
        $this->assertStringEndsWith('/auth/select-account', $this->response->headers->get('Location'));

        // the chooser row links to the login pre-filled with that email
        $this->getLogin([OAuth2Protocol::OAuth2Protocol_LoginHint => $admin->getEmail()], $cookies);
        $this->assertResponseStatus(200);

        $this->postLogin($admin->getEmail(), self::$plainUserPassword);

        $this->assertResponseStatus(302);
        $this->assertFalse(Auth::check(), 'no session before the second factor, chooser or not');
        $this->assertSame('2fa', Session::get('flow'));
        $this->assertNull($this->responseAccountIds(), 'a pending challenge is not a sign-in yet');
    }

    public function testOAuth2RequestGoesThroughTheChooserAndResumesWithItsOriginalState(): void
    {
        App::singleton(
            UtilsServiceCatalog::ServerConfigurationService,
            StubServerConfigurationService::class
        );
        $user = $this->createPlainUser('olga');
        $cookies = $this->rememberedAccountsCookie([$user->getId()]);

        $response = $this->action('POST', 'OAuth2\OAuth2ProviderController@auth', [
            'client_id'     => self::ChooserTestClientId,
            'redirect_uri'  => self::ChooserTestRedirectUri,
            'response_type' => 'code',
            'scope'         => 'openid profile email',
            'state'         => 'chooser-state',
        ]);
        $this->assertResponseStatus(302);

        // the browser follows the redirect to the login route and lands on the chooser
        $this->call('GET', $response->getTargetUrl(), [], $cookies);
        $this->assertStringEndsWith('/auth/select-account', $this->response->headers->get('Location'));

        $this->call('GET', '/auth/select-account', [], $cookies);
        $this->assertResponseStatus(200);
        $this->assertStringContainsString($user->getEmail(), $this->response->getContent());

        $this->getLogin([OAuth2Protocol::OAuth2Protocol_LoginHint => $user->getEmail()], $cookies);
        $this->assertResponseStatus(200);

        $this->postLogin($user->getEmail(), self::$plainUserPassword);
        $this->assertTrue(Auth::check());

        $response = $this->action('GET', 'OAuth2\OAuth2ProviderController@auth');
        $this->assertStringContainsString('/accounts/user/consent', $response->getTargetUrl());

        $this->action('POST', 'UserController@postConsent', [
            'trust'  => IAuthService::AuthorizationResponse_AllowOnce,
            '_token' => Session::token(),
        ]);
        $response = $this->action('GET', 'OAuth2\OAuth2ProviderController@auth');

        $this->assertStringStartsWith(self::ChooserTestRedirectUri, $response->getTargetUrl());
        parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query);
        $this->assertSame('chooser-state', $query['state']);
    }

    public function testPromptSelectAccountShowsTheChooserAfterAnEarlierHintedAuthorization(): void
    {
        App::singleton(
            UtilsServiceCatalog::ServerConfigurationService,
            StubServerConfigurationService::class
        );
        $alice = $this->createPlainUser('alma');
        $bob = $this->createPlainUser('beto');
        $cookies = $this->rememberedAccountsCookie([$alice->getId(), $bob->getId()]);

        // an earlier authorization in this browser session named alice (login_hint)
        $response = $this->action('POST', 'OAuth2\OAuth2ProviderController@auth', [
            'client_id'     => self::ChooserTestClientId,
            'redirect_uri'  => self::ChooserTestRedirectUri,
            'response_type' => 'code',
            'scope'         => 'openid profile email',
            'state'         => 'hinted-state',
            OAuth2Protocol::OAuth2Protocol_LoginHint => $alice->getEmail(),
        ]);
        $this->call('GET', $response->getTargetUrl(), [], $cookies);
        $this->assertStringContainsString('code=', $this->signInAndConsent($alice->getEmail()));

        // a later request asks the user to pick an account and names no one
        $response = $this->action('POST', 'OAuth2\OAuth2ProviderController@auth', [
            'client_id'     => self::ChooserTestClientId,
            'redirect_uri'  => self::ChooserTestRedirectUri,
            'response_type' => 'code',
            'scope'         => 'openid profile email',
            'state'         => 'select-state',
            'prompt'        => OAuth2Protocol::OAuth2Protocol_Prompt_SelectAccount,
        ]);
        $this->call('GET', $response->getTargetUrl(), [], $cookies);
        $this->assertStringEndsWith(
            '/auth/select-account',
            (string)$this->response->headers->get('Location'),
            'the user named by the earlier request must not pin this one'
        );

        $this->getLogin([OAuth2Protocol::OAuth2Protocol_LoginHint => $bob->getEmail()], $cookies);
        $url = $this->signInAndConsent($bob->getEmail());
        $this->assertStringStartsWith(self::ChooserTestRedirectUri, $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query, 'picking another account must complete the request');
        $this->assertSame('select-state', $query['state']);
    }

    /**
     * An authorize request with prompt=select_account, sent by whoever is signed in (or no one).
     */
    private function requestAccountSelection(array $extra = [])
    {
        App::singleton(
            UtilsServiceCatalog::ServerConfigurationService,
            StubServerConfigurationService::class
        );
        return $this->action('POST', 'OAuth2\OAuth2ProviderController@auth', array_merge([
            'client_id'     => self::ChooserTestClientId,
            'redirect_uri'  => self::ChooserTestRedirectUri,
            'response_type' => 'code',
            'scope'         => 'openid profile email',
            'state'         => 'select-state',
            'prompt'        => OAuth2Protocol::OAuth2Protocol_Prompt_SelectAccount,
        ], $extra));
    }

    /**
     * prompt=select_account asks the user to pick an account. A provider the request also
     * names would send the login straight to it, back into the session it already has, so
     * it is skipped for that request.
     */
    public function testPromptSelectAccountShowsTheChooserForARequestThatNamesAProvider(): void
    {
        $alice = $this->createPlainUser('alma');
        $bob = $this->createPlainUser('beto');
        $cookies = $this->rememberedAccountsCookie([$alice->getId(), $bob->getId()]);
        $this->postLogin($alice->getEmail(), self::$plainUserPassword);
        $this->assertTrue(Auth::check());

        $response = $this->requestAccountSelection([OAuth2Protocol::OAuth2Protocol_Provider => 'facebook']);
        $this->assertFalse(Auth::check(), 'prompt=select_account ends the session');

        $this->call('GET', $response->getTargetUrl(), [], $cookies);
        $this->assertStringEndsWith(
            '/auth/select-account',
            (string)$this->response->headers->get('Location'),
            'the provider must not skip the account selection the request asked for'
        );

        $this->getLogin([OAuth2Protocol::OAuth2Protocol_LoginHint => $bob->getEmail()], $cookies);
        $this->assertResponseStatus(200, 'a picked account must reach the login form, not the provider');
        $url = $this->signInAndConsent($bob->getEmail());
        $this->assertStringStartsWith(self::ChooserTestRedirectUri, $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query);
        $this->assertSame('select-state', $query['state']);
    }

    public function testPromptSelectAccountWithAProviderShowsTheLoginFormWithoutRememberedAccounts(): void
    {
        $alice = $this->createPlainUser('alma');
        $this->postLogin($alice->getEmail(), self::$plainUserPassword);

        $response = $this->requestAccountSelection([OAuth2Protocol::OAuth2Protocol_Provider => 'facebook']);
        $this->call('GET', $response->getTargetUrl());

        $this->assertResponseStatus(200, 'the user must be able to sign in as someone else, not be sent back to the provider');
    }

    /**
     * A request that names the user leaves nothing to select: it keeps its provider.
     */
    public function testPromptSelectAccountKeepsTheProviderOfARequestThatNamesTheUser(): void
    {
        $alice = $this->createPlainUser('alma');
        $bob = $this->createPlainUser('beto');
        $cookies = $this->rememberedAccountsCookie([$alice->getId(), $bob->getId()]);
        $this->postLogin($alice->getEmail(), self::$plainUserPassword);

        $response = $this->requestAccountSelection([
            OAuth2Protocol::OAuth2Protocol_Provider  => 'facebook',
            OAuth2Protocol::OAuth2Protocol_LoginHint => $alice->getEmail(),
        ]);
        $this->call('GET', $response->getTargetUrl(), [], $cookies);

        $this->assertResponseStatus(302);
        $this->assertStringEndsWith('/auth/login/facebook', (string)$this->response->headers->get('Location'));
    }

    public function testPromptSelectAccountWithAnUnusableIdTokenHintNeedsASingleSignIn(): void
    {
        App::singleton(
            UtilsServiceCatalog::ServerConfigurationService,
            StubServerConfigurationService::class
        );
        $user = $this->createPlainUser('dora');
        $this->postLogin($user->getEmail(), self::$plainUserPassword);
        $this->assertTrue(Auth::check());

        // the hint cannot be used (expired, forged, garbage): its recovery logs the user out
        $response = $this->action('POST', 'OAuth2\OAuth2ProviderController@auth', [
            'client_id'     => self::ChooserTestClientId,
            'redirect_uri'  => self::ChooserTestRedirectUri,
            'response_type' => 'code',
            'scope'         => 'openid profile email',
            'state'         => 'bad-hint-state',
            'prompt'        => OAuth2Protocol::OAuth2Protocol_Prompt_SelectAccount,
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => 'not-a-jwt',
        ]);
        $this->assertStringContainsString('/auth/login', $response->getTargetUrl());
        $this->assertFalse(Auth::check());

        $url = $this->signInAndConsent($user->getEmail());
        $this->assertStringStartsWith(self::ChooserTestRedirectUri, $url, 'one sign-in must satisfy the prompt');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query);
        $this->assertSame('bad-hint-state', $query['state']);
    }

    /**
     * Sign in with the password, consent once, and return where the authorization ends.
     */
    private function signInAndConsent(string $email): string
    {
        $this->postLogin($email, self::$plainUserPassword);
        $response = $this->action('GET', 'OAuth2\OAuth2ProviderController@auth');
        if (str_contains($response->getTargetUrl(), '/accounts/user/consent')) {
            $this->action('POST', 'UserController@postConsent', [
                'trust'  => IAuthService::AuthorizationResponse_AllowOnce,
                '_token' => Session::token(),
            ]);
            $response = $this->action('GET', 'OAuth2\OAuth2ProviderController@auth');
        }
        return $response->getTargetUrl();
    }

    public function testOAuth2RequestThatNamesAProviderSkipsTheChooser(): void
    {
        App::singleton(
            UtilsServiceCatalog::ServerConfigurationService,
            StubServerConfigurationService::class
        );
        $user = $this->createPlainUser('pia');

        $response = $this->action('POST', 'OAuth2\OAuth2ProviderController@auth', [
            'client_id'     => self::ChooserTestClientId,
            'redirect_uri'  => self::ChooserTestRedirectUri,
            'response_type' => 'code',
            'scope'         => 'openid profile email',
            'state'         => 'provider-state',
            'provider'      => 'facebook',
        ]);
        $this->assertResponseStatus(302);

        $this->call('GET', $response->getTargetUrl(), [], $this->rememberedAccountsCookie([$user->getId()]));

        $this->assertStringNotContainsString(
            'select-account',
            (string)$this->response->headers->get('Location'),
            'the relying party chose the provider: the chooser must not get in the way'
        );
    }

    public function testNativeDisplayRequestSkipsTheChooserAndGetsTheJsonLoginResponse(): void
    {
        App::singleton(
            UtilsServiceCatalog::ServerConfigurationService,
            StubServerConfigurationService::class
        );
        $user = $this->createPlainUser('nina');

        $response = $this->action('POST', 'OAuth2\OAuth2ProviderController@auth', [
            'client_id'     => self::ChooserTestClientId,
            'redirect_uri'  => self::ChooserTestRedirectUri,
            'response_type' => 'code',
            'scope'         => 'openid profile email',
            'state'         => 'native-state',
            'display'       => OAuth2Protocol::OAuth2Protocol_Display_Native,
        ]);
        $this->assertResponseStatus(302);

        // a native client keeps its cookie jar, so it carries idp_acc after its first login
        $this->call('GET', $response->getTargetUrl(), [], $this->rememberedAccountsCookie([$user->getId()]));

        $this->assertResponseStatus(412, 'a native client reads the JSON login response, not the HTML chooser');
        $payload = json_decode($this->response->getContent(), true);
        $this->assertSame('POST', $payload['method']);
        $this->assertArrayHasKey('_token', $payload['required_params_valid_values']);
        $this->assertArrayNotHasKey(
            \Strategies\ILoginStrategy::AccountChooserUrlParam,
            $payload,
            'the chooser is an HTML page: the JSON login response must not point at it'
        );
    }
}
