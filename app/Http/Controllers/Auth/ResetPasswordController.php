<?php namespace App\Http\Controllers\Auth;
/**
 * Copyright 2019 OpenStack Foundation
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
use App\Http\Controllers\Controller;
use App\libs\Auth\Repositories\IUserPasswordResetRequestRepository;
use RyanChandler\LaravelCloudflareTurnstile\Rules\Turnstile;
use App\Services\Auth\IUserService;
use Auth\Exceptions\UserPasswordResetRequestVoidException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\Request as LaravelRequest;
use models\exceptions\EntityNotFoundException;
use models\exceptions\ValidationException;
use Utils\Services\IAuthService;
/**
 * Class ResetPasswordController
 * @package App\Http\Controllers\Auth
 */
final class ResetPasswordController extends Controller
{
    /**
     * @var IUserService
     */
    private $user_service;

    /**
     * @var IUserPasswordResetRequestRepository
     */
    private $user_password_reset_request_repository;

    /**
     * @var IAuthService
     */
    private $auth_service;

    /**
     * ResetPasswordController constructor.
     * @param IUserPasswordResetRequestRepository $user_password_reset_request_repository
     * @param IUserService $user_service
     * @param IAuthService $auth_service
     */
    public function __construct
    (
        IUserPasswordResetRequestRepository $user_password_reset_request_repository,
        IUserService $user_service,
        IAuthService $auth_service
    )
    {
        // showResetForm is open to authenticated users: following someone else's
        // reset link while logged in must log the current user out, not bounce to "/"
        $this->middleware('guest')->except('showResetForm');
        $this->auth_service = $auth_service;
        $this->user_service = $user_service;
        $this->user_password_reset_request_repository = $user_password_reset_request_repository;
    }


    /**
     * @param $token
     * @return \Illuminate\Contracts\View\Factory|\Illuminate\View\View
     */
    public function showResetForm($token)
    {
        $request = null;
        try {
            $request = $this->user_password_reset_request_repository->getByToken($token);

            if(is_null($request))
                throw new EntityNotFoundException(sprintf("Request not found for token %s.", $token));

            if(!$request->isValid())
                throw new UserPasswordResetRequestVoidException("Request is void.");

            if($request->isRedeem()){
                throw new ValidationException("Request is already redeem.");
            }

            // the token is valid: drop any session that belongs to somebody else
            // (done after the checks so an invalid link never logs anyone out)
            if (Auth::check()) {
                $this->auth_service->logout();
            }

            return view('auth.passwords.reset')->with(
                [
                    'token' => $token,
                    'email' => $request->getOwner()->getEmail()
                ]);
        }
        catch (UserPasswordResetRequestVoidException $ex){
            Log::warning($ex);
            $params = [
                'email' => ''
            ];

            if(!is_null($request)){
                $params['email'] = $request->getOwner()->getEmail();
            }
            return view("auth.passwords.reset_error_void", $params);
        }
        catch (EntityNotFoundException $ex){
            Log::warning($ex);
        }
        catch (ValidationException $ex){
            Log::warning($ex);
        }
        catch(\Exception $ex){
            Log::error($ex);
        }
        return view("auth.passwords.reset_error");
    }

    /**
     * Get a validator for an incoming registration request.
     *
     * @param  array  $data
     * @return \Illuminate\Contracts\Validation\Validator
     */
    protected function validator(array $data)
    {
        return Validator::make($data, [
            'token'                    => 'required',
            'password'                 => 'required|string|confirmed|password_policy',
            'cf-turnstile-response'    => ['required', new Turnstile()],
        ]);
    }

    /**
     * Reset the given user's password.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Http\JsonResponse
     */
    public function reset(LaravelRequest $request)
    {
        try {
            $payload = $request->all();
            $validator = $this->validator($payload);

            if (!$validator->passes()) {
                return back()
                    ->withInput($request->only(['token', 'email']))
                    ->withErrors($validator);
            }

            $this->user_service->resetPassword($payload['token'], $payload['password']);

            return view("auth.passwords.reset_success", ['email'  => $payload['email']]);
        }
        catch (ValidationException $ex){
            Log::warning($ex);
            foreach ($ex->getMessages() as $message){
                $validator->getMessageBag()->add('validation', $message);
            }
            return back()
                ->withInput($request->only(['token', 'email']))
                ->withErrors($validator);
        }
        catch(\Exception $ex){
            Log::warning($ex);
        }
        return view("auth.passwords.reset_error");

    }

}