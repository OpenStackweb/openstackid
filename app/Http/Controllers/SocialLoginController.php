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
     * The account the user picked in the account chooser ({email, tenant}), held from
     * the redirect to the provider until its callback.
     */
    const ExpectedAccountSessionKey = 'social_login.expected_account';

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
            $expected = $this->rememberExpectedAccount();
            $driver = Socialite::driver($provider);
            // OIDC providers take the chosen account as a hint, so it is preselected there
            if (!is_null($expected) && in_array($provider, self::LoginHintProviders, true)) {
                $driver = $driver->with([OAuth2Protocol::OAuth2Protocol_LoginHint => $expected['email']]);
            }
            return $driver->redirect();
        }
        catch (\Exception $ex){
            Log::error($ex);
        }
        return view("auth.social_login_error");
    }

    /**
     * A redirect that names an account (the chooser's link) expects the callback to return
     * that account; any other redirect (the login page's provider buttons) drops an earlier
     * expectation, so it cannot refuse a later, unrelated social sign-in.
     * @return array|null
     */
    private function rememberExpectedAccount(): ?array
    {
        $hint = Request::query(OAuth2Protocol::OAuth2Protocol_LoginHint);
        if (!is_string($hint) || !EmailUtils::isValidEmail($hint)) {
            Session::forget(self::ExpectedAccountSessionKey);
            return null;
        }
        $tenant = Request::query('tenant');
        $expected = [
            'email'  => $hint,
            'tenant' => is_string($tenant) ? trim($tenant) : '',
        ];
        Session::put(self::ExpectedAccountSessionKey, $expected);
        return $expected;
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
                    return Socialite::driver($provider)->reRequest()->redirect();
                }
                throw new ValidationException("User email is null");
            }

            // the account chooser named the account: a provider session for anyone else
            // must not sign that other account in, nor register it
            $expected = Session::pull(self::ExpectedAccountSessionKey);
            if (is_array($expected) && strcasecmp((string)$expected['email'], (string)$user_email) !== 0) {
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
