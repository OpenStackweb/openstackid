<?php namespace Strategies;
/**
 * Copyright 2015 OpenStack Foundation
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

use App\libs\OAuth2\Strategies\LoginHintProcessStrategy;
use App\libs\Auth\SocialLoginProviders;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Utils\IPHelper;
use Services\IUserActionService;
use Utils\Services\IAuthService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\URL;
/**
 * Class DefaultLoginStrategy
 * @package Strategies
 */
class DefaultLoginStrategy implements ILoginStrategy
{

    /**
     * @var IUserActionService
     */
    protected $user_action_service;
    /**
     * @var IAuthService
     */
    protected $auth_service;

    /**
     * @var LoginHintProcessStrategy
     */
    protected $login_hint_process_strategy;

    public function __construct
    (
        IUserActionService $user_action_service,
        IAuthService $auth_service,
        LoginHintProcessStrategy $login_hint_process_strategy
    )
    {
        $this->user_action_service = $user_action_service;
        $this->auth_service        = $auth_service;
        $this->login_hint_process_strategy = $login_hint_process_strategy;
    }

    public function getLogin(array $params = [])
    {
        Log::debug(sprintf("DefaultLoginStrategy::getLogin"));

        $this->login_hint_process_strategy->process();

        if (Auth::guest()) {
            $chooser = $this->accountChooserRedirect($params);
            if (!is_null($chooser)) return $chooser;

            return View::make("auth.login", [
                'supported_providers' => SocialLoginProviders::buildSupportedProviders()
            ]);
        }
        return Redirect::action("UserController@getProfile");
    }

    /**
     * The account chooser takes the place of the HTML login form when getLogin() was given
     * its URL (ILoginStrategy::AccountChooserUrlParam).
     * @param array $params
     * @return \Illuminate\Http\RedirectResponse|null
     */
    protected function accountChooserRedirect(array $params)
    {
        $url = $params[ILoginStrategy::AccountChooserUrlParam] ?? null;
        return empty($url) ? null : Redirect::to($url);
    }

    public function  postLogin(array $params = [])
    {
        $user = $this->auth_service->getCurrentUser();
        $identifier = $user->getIdentifier();
        $realm = "From Site";
        if(isset($params['provider']))
            $realm .= " using ".strtoupper($params['provider']);
        $this->user_action_service->addUserAction
        (
            $this->auth_service->getCurrentUser()->getId(),
            IPHelper::getUserIp(),
            IUserActionService::LoginAction,
            $realm
        );
        $default_url = URL::action("UserController@getIdentity", array("identifier" => $identifier));
        return Redirect::intended($default_url);
    }

    public function cancelLogin()
    {
        return Redirect::action("HomeController@index");
    }

    /**
     * @param array $params
     * @return mixed
     */
    public function errorLogin(array $params)
    {
        $response = Redirect::action('UserController@getLogin');

        if(isset($params['error_message']))
            $response = $response->with('flash_notice', $params['error_message']);

        if(isset($params['validator'])) {
            $response = $response->withErrors($params['validator']);
            // remove validator from data bc should not be serialized on session
            unset($params['validator']);
        }

        foreach ($params as $key => $val)
            $response = $response->with($key, $val);
        return $response;
    }

    /**
     * @param array $params
     * @return mixed
     */
    public function challengeRequired(array $params)
    {
        // The login form submits as a native form POST, so this must redirect
        // like every other outcome (errorLogin()) rather than return JSON.
        // Persistent (not one-shot flash) so the state survives repeated
        // refreshes while the challenge is still pending. error_code mirrors
        // what DisplayResponseJsonStrategy sends native clients in JSON.
        Session::put('error_code', ILoginStrategy::MFA_REQUIRED);
        foreach ($params as $key => $val) {
            Session::put($key, $val);
        }
        return Redirect::action('UserController@getLogin');
    }
}