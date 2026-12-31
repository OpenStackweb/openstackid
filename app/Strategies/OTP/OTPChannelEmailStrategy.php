<?php namespace App\Strategies\OTP;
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

use App\Mail\OAuth2PasswordlessOTPMail;
use App\Services\Auth\IUserService;
use Auth\User;
use Doctrine\DBAL\Exception\RetryableException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Models\OAuth2\OAuth2OTP;
use Auth\Repositories\IUserRepository;
use libs\utils\ITransactionService;
/**
 * Class OTPChannelEmailStrategy
 * @package App\Strategies\OTP
 */
final class OTPChannelEmailStrategy
implements IOTPChannelStrategy
{
    /**
     * @var IUserRepository
     */
    private $user_repository;

    /**
     * @var IUserService
     */
    private $user_service;

    /**
     * @var ITransactionService
     */
    private $tx_service;

    /**
     * @param IUserService $user_service
     * @param IUserRepository $user_repository
     */
    public function __construct
    (
        IUserService $user_service,
        IUserRepository $user_repository,
        ITransactionService $tx_service
    )
    {
        $this->tx_service = $tx_service;
        $this->user_repository = $user_repository;
        $this->user_service = $user_service;
    }
    /**
     * @param IOTPTypeBuilderStrategy $typeBuilderStrategy
     * @param OAuth2OTP $otp
     * @return bool
     */
    public function send(IOTPTypeBuilderStrategy $typeBuilderStrategy, OAuth2OTP $otp): bool
    {
        $value = $typeBuilderStrategy->generate($otp);
        // send email
        try{
            $reset_password_link = null;
            $user = $this->user_repository->getByEmailOrName($otp->getUserName());
            if($user instanceof User && !$user->hasPasswordSet() && $user->isEmailVerified()){
                // create a password reset request
                Log::debug
                (
                    sprintf
                    (
                        "OTPChannelEmailStrategy::send user %s has no password set, trying to generate a reset link ...",
                        $user->getId()
                    )
                );
                $request =  $this->user_service->generatePasswordResetRequest($user->getEmail());
                $reset_password_link = $request->getResetLink();
            }

            $client_app_name = null;
            $client_terms_of_services_uri = null;
            $client_policy_uri = null;
            $client_scope_descriptions = null;

            if ($otp->hasClient()) {
                $client = $otp->getClient();
                $client_app_name = $client->getApplicationName();
                $client_terms_of_services_uri = $client->getTermOfServiceUri();
                $client_policy_uri = $client->getPolicyUri();
                $client_scope_descriptions = array_map(function($scope) { return $scope->getShortDescription(); }, $client->getClientScopes());
            }

            $mail = new OAuth2PasswordlessOTPMail
            (
                $otp->getUserName(),
                $value,
                $otp->getLifetime(),
                $reset_password_link,
                $client_app_name,
                $client_terms_of_services_uri,
                $client_policy_uri,
                $client_scope_descriptions
            );
            // send() runs inside a transaction that can be retried
            $this->tx_service->afterCommit(fn() => Mail::queue($mail));
        }
        catch (RetryableException $ex){
            // a deadlock or a lock timeout: the transaction that runs send() has to be retried
            throw $ex;
        }
        catch (\Exception $ex){
            Log::error($ex);
            return false;
        }
        return true;
    }
}