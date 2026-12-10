<?php namespace App\Http\Controllers;
/**
 * Copyright 2021 OpenStack Foundation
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

use App\Http\Controllers\Traits\MFACookieManager;
use App\libs\Auth\SocialLoginProviders;
use App\libs\Utils\EmailUtils;
use App\libs\Utils\PunnyCodeHelper;
use App\Services\Auth\IRememberedAccountsService;
use App\Services\Auth\ITwoFactorChallengeService;
use App\Services\Auth\IUserService;
use Auth\Exceptions\AuthenticationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Session;
use Laravel\Socialite\Facades\Socialite;
use models\exceptions\ValidationException;
use OAuth2\OAuth2Protocol;
use OAuth2\Services\IMementoOAuth2SerializerService;
use Strategies\ILoginStrategy;
use Strategies\ILoginStrategyFactory;
use Utils\Services\IAuthService;
/**
 * Class SocialLoginController
 * @package App\Http\Controllers
 */
final class SocialLoginController extends Controller
{
    use MFACookieManager;

    /**
     * The accounts picked in the account chooser, keyed by the OAuth state of their
     * redirect ({state: {email, tenant}}), held until that redirect's callback. Keyed by
     * state so sign-ins running in other tabs neither drop nor replace each other's choice.
     */
    const ExpectedAccountsSessionKey = 'social_login.expected_accounts';

    /**
     * Pending choices kept at once; older ones are dropped.
     */
    const MaxExpectedAccounts = 5;

    /**
     * Providers whose authorize endpoint accepts an OIDC login_hint.
     */
    const LoginHintProviders = [SocialLoginProviders::OKTA, SocialLoginProviders::LFID];

    /**
     * @var IAuthService
     */
    private $auth_service;
    /**
     * @var IUserService
     */
    private $user_service;
    /**
     * @var ILoginStrategy
     */
    private $login_strategy;

    /**
     * @var IMementoOAuth2SerializerService
     */
    private $memento_service;

    /**
     * @var ITwoFactorChallengeService
     */
    private $two_factor_challenge_service;

    /**
     * @var IRememberedAccountsService
     */
    private $remembered_accounts_service;

    /**
     * SocialLoginController constructor.
     * @param IAuthService $auth_service
     * @param IUserService $user_service
     * @param IMementoOAuth2SerializerService $memento_service
     * @param ILoginStrategyFactory $login_strategy_factory
     * @param ITwoFactorChallengeService $two_factor_challenge_service
     * @param IRememberedAccountsService $remembered_accounts_service
     */
    public function __construct(
        IAuthService $auth_service,
        IUserService $user_service,
        IMementoOAuth2SerializerService $memento_service,
        ILoginStrategyFactory $login_strategy_factory,
        ITwoFactorChallengeService $two_factor_challenge_service,
        IRememberedAccountsService $remembered_accounts_service
    ){
        $this->remembered_accounts_service = $remembered_accounts_service;
        $this->auth_service = $auth_service;
        $this->user_service = $user_service;
        $this->memento_service = $memento_service;
        $this->two_factor_challenge_service = $two_factor_challenge_service;
        $this->middleware(function ($request, $next) use($login_strategy_factory){
            // we do it here just to ensure that user session is loaded
            Log::debug(sprintf("SocialLoginController::middleware"));
            $this->login_strategy = $login_strategy_factory->build();
            return $next($request);
        });
    }

    /**
     * @param $provider
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|\Symfony\Component\HttpFoundation\RedirectResponse
     */
    public function redirect($provider)
    {
        try {
            Log::debug(sprintf("SocialLoginController::redirect provider %s", $provider));
            if(!SocialLoginProviders::isSupportedProvider($provider))
                throw new ValidationException(sprintf("Provider %s is not supported.", $provider));
            // if we already logged in ... continue flow
            if(Auth::check()){
                return $this->login_strategy->postLogin([ 'provider'=> $provider ]);
            }
            $expected = $this->chosenAccount();
            $driver = Socialite::driver($provider);
            // OIDC providers take the chosen account as a hint, so it is preselected there
            if (!is_null($expected) && in_array($provider, self::LoginHintProviders, true)) {
                $driver = $driver->with([OAuth2Protocol::OAuth2Protocol_LoginHint => $expected['email']]);
            }
            $response = $driver->redirect();
            $this->holdExpectedAccount($expected);
            return $response;
        }
        catch (\Exception $ex){
            Log::error($ex);
        }
        return view("auth.social_login_error");
    }

    /**
     * The account the chooser's link names, if any. The login page's provider buttons
     * name none, so their callback is not held to any account.
     * @return array|null
     */
    private function chosenAccount(): ?array
    {
        $hint = Request::query(OAuth2Protocol::OAuth2Protocol_LoginHint);
        if (!is_string($hint) || !EmailUtils::isValidEmail($hint)) return null;
        $tenant = Request::query('tenant');
        return [
            'email'  => $hint,
            'tenant' => is_string($tenant) ? trim($tenant) : '',
        ];
    }

    /**
     * Holds the chosen account under the OAuth state Socialite just put in the session
     * for this redirect.
     */
    private function holdExpectedAccount(?array $expected): void
    {
        $state = Session::get('state');
        if (is_null($expected) || !is_string($state) || $state === '') return;
        $pending = Session::get(self::ExpectedAccountsSessionKey, []);
        if (!is_array($pending)) $pending = [];
        unset($pending[$state]);
        $pending[$state] = $expected;
        Session::put(self::ExpectedAccountsSessionKey, array_slice($pending, -self::MaxExpectedAccounts, null, true));
    }

    /**
     * The account chosen for the redirect this callback answers. Call it only after
     * Socialite validated the callback's state.
     * @return array|null
     */
    private function pullExpectedAccount(): ?array
    {
        $state = Request::input('state');
        $pending = Session::get(self::ExpectedAccountsSessionKey, []);
        if (!is_string($state) || !is_array($pending) || !array_key_exists($state, $pending)) return null;
        $expected = $pending[$state];
        unset($pending[$state]);
        Session::put(self::ExpectedAccountsSessionKey, $pending);
        return is_array($expected) ? $expected : null;
    }

    private static function isSameEmail(string $a, string $b): bool
    {
        // stored addresses are punycode; the chooser shows (and hints) the decoded form
        return strcasecmp((string)PunnyCodeHelper::encodeEmail($a), (string)PunnyCodeHelper::encodeEmail($b)) === 0;
    }

    /**
     * Back to the plain login (its provider buttons, no chooser) with a message: the user
     * can sign in to the provider as the chosen account, or pick another way in.
     */
    private function anotherAccountThanChosen(string $provider, array $expected)
    {
        $params = ['use_another' => '1'];
        if (!empty($expected['tenant'])) $params['tenant'] = $expected['tenant'];
        $name = ucfirst($provider);
        return Redirect::action('UserController@getLogin', $params)->with(
            'flash_notice',
            sprintf("You signed in to %s with a different account than the one you chose. Sign in to %s with that account, or choose another way to sign in.", $name, $name)
        );
    }

    /**
     * @param $provider
     * @return \Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View|mixed
     */
    public function callback($provider)
    {
        try {
            Log::debug(sprintf("SocialLoginController::callback provider %s", $provider));
            // validate provider
            if(!SocialLoginProviders::isSupportedProvider($provider))
                throw new ValidationException(sprintf("Provider %s is not supported.", $provider));
            if(!SocialLoginProviders::isEnabledProvider($provider))
                throw new ValidationException(sprintf("Provider %s is not enabled.", $provider));

            $social_user = Socialite::driver($provider)->user();
            $expected = $this->pullExpectedAccount();
            // try to get user by primary email from our db
            Log::debug(sprintf("SocialLoginController::callback provider %s trying to get user using email %s", $provider, $social_user->getEmail()));
            $user_email = $social_user->getEmail();

            if(is_null($user_email))
            {
                Log::warning
                (
                    sprintf
                    (
                        "SocialLoginController::callback user email is null provider %s user id %s user name %s user nick name %s",
                        $provider,
                        $social_user->getId(),
                        $social_user->getName(),
                        $social_user->getNickname()
                    )
                );
                // special facebook case
                // @see https://developers.facebook.com/docs/facebook-login/guides/advanced/re-authentication
                if($provider === 'facebook'){
                    $response = Socialite::driver($provider)->reRequest()->redirect();
                    // the re-request runs under a new state: keep the choice with it
                    $this->holdExpectedAccount($expected);
                    return $response;
                }
                throw new ValidationException("User email is null");
            }

            // the account chooser named the account: a provider session for anyone else
            // must not sign that other account in, nor register it
            if (is_array($expected) && !self::isSameEmail((string)$expected['email'], (string)$user_email)) {
                Log::warning("SocialLoginController::callback provider returned another account than the chosen one", ['provider' => $provider]);
                return $this->anotherAccountThanChosen($provider, $expected);
            }

            $user = $this->auth_service->getUserByUsername($user_email);

            if (is_null($user)) {
                Log::debug(sprintf("SocialLoginController::callback provider %s user does not exists for email %s, creating ...", $provider, $social_user->getEmail()));
                // if does not exists , registered it with email verified and active

                $user = $this->user_service->registerUser([
                    'email' => $social_user->getEmail(),
                    'full_name' => $social_user->getName(),
                    'external_pic' => $social_user->getAvatar(),
                    'external_id' => $social_user->getId(),
                    'email_verified' => true,
                    // dont send email
                    'send_email_verified_notice' => false,
                    'active' => true,
                    'external_provider' => $provider
                ]);
            }

            // do login
            if(!$user->canLogin()) {
                throw new AuthenticationException
                (
                    "We are sorry, your username does not match an existing record."
                );
            }

            // Social login is primary authentication only - the local MFA
            // policy still applies on return from the provider, exactly as
            // it does for the password flow. An enforced user gets the same
            // challenge (rate-limited, audited, session-flashed) instead of
            // an immediate session.
            $payload = $this->two_factor_challenge_service->issueChallengeIfRequired($user, $this->getCookieToken(), true);
            if (!is_null($payload)) {
                $payload = array_merge($payload, [
                    'username'       => $user_email,
                    'user_fullname'  => $user->getFullName(),
                    'user_pic'       => $user->getPic(),
                    'user_verified'  => true,
                    'user_is_active' => $user->isActive() ? 1 : 0,
                ]);

                return $this->login_strategy->challengeRequired($payload);
            }

            Auth::login($user, true);
            $this->auth_service->registerPrincipal($user);
            $this->remembered_accounts_service->add($user);
            // and continue the usual flow
            return $this->login_strategy->postLogin(['provider' => $provider]);
        }
        catch (\Exception $ex){

            Log::error($ex);
        }
        return view("auth.social_login_error");
    }

}
