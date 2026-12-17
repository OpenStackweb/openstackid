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

use App\libs\OAuth2\Strategies\ILoginHintProcessStrategy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use OAuth2\Endpoints\AuthorizationEndpoint;
use OAuth2\Factories\OAuth2AuthorizationRequestFactory;
use OAuth2\OAuth2Message;
use OAuth2\Requests\OAuth2AuthenticationRequest;
use OAuth2\Requests\OAuth2AuthorizationRequest;
use OAuth2\Services\IMementoOAuth2SerializerService;
use Services\IUserActionService;
use Utils\IPHelper;
use Utils\Services\IAuthService;
use Illuminate\Support\Facades\Redirect;
/**
 * Class OAuth2LoginStrategy
 * @package Strategies
 */
class OAuth2LoginStrategy extends DefaultLoginStrategy
{

    /**
     * @var IMementoOAuth2SerializerService
     */
    private $memento_service;



    /**
     * @param IAuthService $auth_service
     * @param IMementoOAuth2SerializerService $memento_service
     * @param IUserActionService $user_action_service
     * @param ILoginHintProcessStrategy $login_hint_process_strategy
     */
    public function __construct
    (
        IAuthService $auth_service,
        IMementoOAuth2SerializerService $memento_service,
        IUserActionService $user_action_service,
        ILoginHintProcessStrategy $login_hint_process_strategy
    )
    {
        parent::__construct($user_action_service, $auth_service, $login_hint_process_strategy);
        $this->memento_service = $memento_service;
    }

    public function getLogin(array $params = [])
    {
        Log::debug("OAuth2LoginStrategy::getLogin");

        if (!Auth::guest()) {
            Log::debug("OAuth2LoginStrategy::getLogin user already authenticated, redirecting to auth endpoint");
            return Redirect::action("OAuth2\OAuth2ProviderController@auth");
        }

        $this->login_hint_process_strategy->process();

        $auth_request = OAuth2AuthorizationRequestFactory::getInstance()->build(
            OAuth2Message::buildFromMemento(
                $this->memento_service->load()
            )
        );

        Log::debug("OAuth2LoginStrategy::getLogin", ['auth_request' => (string)$auth_request ]);

        $response_strategy = DisplayResponseStrategyFactory::build($auth_request->getDisplay());

        // null once "Switch account" marked the provider as served for this request
        $provider = $auth_request instanceof OAuth2AuthenticationRequest ? $auth_request->getPendingProvider() : null;

        // A pending 2FA challenge means challengeRequired() sent us here to RENDER
        // the login page so login.js can show the 2FA screen. The memento still
        // carries the provider the relying party asked for (e.g. provider=facebook),
        // so re-dispatching to it would send the user straight back to the provider,
        // whose callback would issue a fresh challenge on every round trip until the
        // resend rate-limit fails the login outright - the 2FA screen would never
        // be reached.
        if (!empty($provider) && Session::get('flow') === IAuthService::AuthenticationFlowMFA) {
            Log::debug("OAuth2LoginStrategy::getLogin 2FA challenge pending, rendering login page instead of dispatching to provider", ['provider' => $provider]);
            $provider = null;
        }

        $data = [
            'provider' => $provider,
            'tenant' => $auth_request instanceof OAuth2AuthorizationRequest ? $auth_request->getTenant() : null
        ];
        // the response strategy decides whether the chooser applies: after the provider,
        // and never for a native client's JSON
        if (!empty($params[ILoginStrategy::AccountChooserUrlParam]))
            $data[ILoginStrategy::AccountChooserUrlParam] = $params[ILoginStrategy::AccountChooserUrlParam];

        return $response_strategy->getLoginResponse($data);
    }

    public function postLogin(array $params = [])
    {
        Log::debug(sprintf("OAuth2LoginStrategy::postLogin params %s", json_encode($params)));

        $auth_request = OAuth2AuthorizationRequestFactory::getInstance()->build(
            OAuth2Message::buildFromMemento(
                $this->memento_service->load()
            )
        );

        $realm = "From ".$auth_request->getRedirectUri();
        if(isset($params['provider']))
            $realm .= " using ".strtoupper($params['provider']);

        $this->user_action_service->addUserAction($this->auth_service->getCurrentUser()->getId(), IPHelper::getUserIp(),
            IUserActionService::LoginAction, $realm);

        // the sign-in belongs to the relying party: a protected page asked for before it
        // must not come up the next time the user opens one
        Session::forget('backurl');

        return Redirect::action("OAuth2\OAuth2ProviderController@auth");
    }

    public function cancelLogin()
    {
        $this->auth_service->setUserAuthenticationResponse(IAuthService::AuthenticationResponse_Cancel);

        return Redirect::action("OAuth2\OAuth2ProviderController@auth");
    }

    /**
     * @param array $params
     * @return mixed
     */
    public function errorLogin(array $params)
    {
        $auth_request = OAuth2AuthorizationRequestFactory::getInstance()->build(
            OAuth2Message::buildFromMemento(
                $this->memento_service->load()
            )
        );

        $response_strategy = DisplayResponseStrategyFactory::build($auth_request->getDisplay());

        return $response_strategy->getLoginErrorResponse($params);
    }

    /**
     * @param array $params
     * @return mixed
     */
    public function challengeRequired(array $params)
    {
        $auth_request = OAuth2AuthorizationRequestFactory::getInstance()->build(
            OAuth2Message::buildFromMemento(
                $this->memento_service->load()
            )
        );

        $response_strategy = DisplayResponseStrategyFactory::build($auth_request->getDisplay());

        return $response_strategy->getChallengeRequiredResponse($params);
    }
}