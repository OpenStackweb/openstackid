<?php namespace App\Http\Middleware;
/**
 * Copyright 2016 OpenStack Foundation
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
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\URL;
use Utils\Services\IAuthService;
/**
 * Class Authenticate
 * @package App\Http\Middleware
 */
class Authenticate
{
    /**
     * Session key of the page a guest asked for, to return to it after login.
     */
    const BackurlSessionKey = 'backurl';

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
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @param  string|null  $guard
     * @return mixed
     */
    public function handle($request, Closure $next, $guard = null)
    {
        // a session opened before the user was locked (deactivated) is ended: the user is sent to the
        // login as a guest, and the login refuses locked users
        $current_user = Auth::guard($guard)->user();
        if (!is_null($current_user) && $this->auth_service->isSessionOfLockedUser($current_user)) {
            Log::warning
            (
                sprintf
                (
                    "Authenticate::handle current user %s is not active, or was locked after this session was opened, ending the session",
                    $current_user->getId()
                )
            );
            // this device only: logout() would rotate the remember me token and sign the user out of the
            // devices that signed in after an unlock
            $this->auth_service->logoutCurrentDevice();
        }

       if (Auth::guard($guard)->guest()) {
            Session::put(self::BackurlSessionKey, URL::full());
            Session::save();
            return Redirect::action('UserController@getLogin');
        }

        // log debug info about the user and his request
        $url = $request->getRequestUri();
        $method = $request->getMethod();
        $current_user = Auth::user();
        Log::debug
        (
            sprintf
            (
                "Authenticate::handle method %s url %s current user %s (%s) groups %s",
                $method,
                $url,
                $current_user->getEmail(),
                $current_user->getId(),
                $current_user->getGroupsNice()
            )
        );
        // An XHR that expects JSON must reach its controller: the first
        // authenticated request after a deep-link sign-in would otherwise be
        // answered with a 302 to backurl, and the caller would read an HTML page
        // instead of its JSON (e.g. the recovery-code enrollment call made by
        // the login page). backurl stays in the session for the real navigation.
        if ($request->expectsJson()) {
            return $next($request);
        }

        $redirect = Session::get(self::BackurlSessionKey);
        if (!empty($redirect)) {
            Session::forget(self::BackurlSessionKey);
            Session::save();
            Log::debug
            (
                sprintf
                (
                    "Authenticate::handle method %s url %s current user %s (%s) groups %s redirecting to %s",
                    $method,
                    $url,
                    $current_user->getEmail(),
                    $current_user->getId(),
                    $current_user->getGroupsNice(),
                    $redirect
                )
            );
            return Redirect::to($redirect);
        }

        return $next($request);
    }
}
