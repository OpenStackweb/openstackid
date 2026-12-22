<?php namespace App\Listeners;
/*
 * Copyright 2024 OpenStack Foundation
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

use App\Jobs\PostLoginUser;
use Auth\UserSessionsInvalidation;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Utils\Services\IAuthService;
/**
 * Class OnUserLogin
 * @package App\Listeners
 */
class OnUserLogin
{
    /**
     * @var IAuthService
     */
    private $auth_service;

    /**
     * @param IAuthService $auth_service
     */
    public function __construct(IAuthService $auth_service)
    {
        $this->auth_service = $auth_service;
    }

    /**
     * Handle the event.
     *
     * @param  object  $event
     * @return void
     */
    public function handle(Login $event)
    {
        $user = $event->user;
        Log::debug(sprintf("OnUserLogin::handle user %s (%s)", $user->getEmail(), $user->getId()));
        // the epoch of the sessions of the user when this one signed in: a lock of the account after it ends
        // the session for good, even if the account is unlocked before the next request (see
        // UserSessionsInvalidation)
        Session::put(UserSessionsInvalidation::SessionEpochKey, UserSessionsInvalidation::epochOf($user));
        // A "remember me" cookie signed the user in on a new session (SessionGuard::user()
        // through the recaller): no Auth::login(), so no sign-in path registered the
        // principal. Without it the session has no auth_time and the logout cutoff
        // (AuthService::reloadSession()) compares its id_token hints against epoch 0.
        // The principal is marked as recalled: the user did not authenticate now, so
        // max_age still makes them sign in.
        // The id_token_hint reload logs in with remember = false, so it keeps the hint's
        // auth_time. An Auth::login($user, true) after a recall in the same request also
        // matches; every such sign-in path registers the principal again right after.
        if ($event->remember && Auth::guard($event->guard)->viaRemember()) {
            $this->auth_service->registerRecalledPrincipal($user);
        }
        PostLoginUser::dispatch($user)->afterResponse();
    }
}