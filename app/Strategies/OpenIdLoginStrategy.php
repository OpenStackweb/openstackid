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

use App\libs\Auth\SocialLoginProviders;
use App\libs\OAuth2\Strategies\LoginHintProcessStrategy;
use OpenId\OpenIdMessage;
use OpenId\OpenIdProtocol;
use OpenId\Requests\OpenIdAuthenticationRequest;
use OpenId\Services\IMementoOpenIdSerializerService;
use Services\IUserActionService;
use Utils\IPHelper;
use Utils\Services\IAuthService;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
/**
 * Class OpenIdLoginStrategy
 * @package Strategies
 */
final class OpenIdLoginStrategy extends DefaultLoginStrategy
{

    /**
     * @var IMementoOpenIdSerializerService
     */
    private $memento_service;

    /**
     * @param IMementoOpenIdSerializerService $memento_service
     * @param IUserActionService $user_action_service
     * @param IAuthService $auth_service
     * @param LoginHintProcessStrategy $login_hint_process_strategy
     */
    public function __construct(
        IMementoOpenIdSerializerService $memento_service,
        IUserActionService $user_action_service,
        IAuthService $auth_service,
        LoginHintProcessStrategy $login_hint_process_strategy
    ) {
        $this->memento_service = $memento_service;

        parent::__construct($user_action_service, $auth_service, $login_hint_process_strategy);
    }

    public function getLogin(array $params = [])
    {
        if (Auth::guest()) {
            $msg          = OpenIdMessage::buildFromMemento($this->memento_service->load());
            $auth_request = new OpenIdAuthenticationRequest($msg);
            $view_data    = array('realm' => $auth_request->getRealm());

            if (!$auth_request->isIdentitySelectByOP()) {
                $view_data['claimed_id']      = $auth_request->getClaimedId();
                $view_data['identity']        = $auth_request->getIdentity();
                $view_data['identity_select'] = false;
            } else {
                $view_data['identity_select'] = true;
            }
            $view_data['supported_providers'] = SocialLoginProviders::buildSupportedProviders();
            $this->login_hint_process_strategy->process();

            $chooser = $this->accountChooserRedirect($params);
            if (!is_null($chooser)) return $chooser;

            return View::make("auth.login", $view_data);
        }
        return Redirect::action("UserController@getProfile");
    }

    public function  postLogin(array $params = [])
    {
        //go to authentication flow again
        $msg = OpenIdMessage::buildFromMemento($this->memento_service->load());

        $realm = "From ".  $msg->getParam(OpenIdProtocol::OpenIDProtocol_Realm);
        if(isset($params['provider']))
            $realm .= " using ".strtoupper($params['provider']);

        $this->user_action_service->addUserAction
        (
            $this->auth_service->getCurrentUser()->getId(),
            IPHelper::getUserIp(),
            IUserActionService::LoginAction,
            $realm
        );

        // the sign-in belongs to the relying party: a protected page asked for before it
        // must not come up the next time the user opens one
        Session::forget('backurl');

        return Redirect::action("OpenId\OpenIdProviderController@endpoint");
    }

    public function  cancelLogin()
    {
        $this->auth_service->setUserAuthenticationResponse(IAuthService::AuthenticationResponse_Cancel);

        return Redirect::action("OpenId\OpenIdProviderController@endpoint");
    }
}