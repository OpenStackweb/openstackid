<?php namespace Services\SecurityPolicies;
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

use App\Jobs\AddUserAction;
use OpenId\Services\IUserService;
use libs\utils\ITransactionService;
use Utils\IPHelper;
use Utils\Services\ISecurityPolicyCounterMeasure;
use Utils\Services\IServerConfigurationService;
/**
 * Class LockUserCounterMeasure
 * @package Services\SecurityPolicies
 */
class LockUserCounterMeasure implements ISecurityPolicyCounterMeasure
{
    /**
     * @var IServerConfigurationService
     */
    private $server_configuration;
    /**
     * @var IUserService
     */
    private $user_service;
    /**
     * @var ITransactionService
     */
    private $tx_service;

    /**
     * LockUserCounterMeasure constructor.
     * @param IUserService $user_service
     * @param IServerConfigurationService $server_configuration
     * @param ITransactionService $tx_service
     */
    public function __construct(
        IUserService $user_service,
        IServerConfigurationService $server_configuration,
        ITransactionService $tx_service
    ) {
        $this->user_service = $user_service;
        $this->server_configuration = $server_configuration;
        $this->tx_service = $tx_service;
    }

    /**
     * @param array $params
     * @return $this
     */
    public function trigger(array $params = [])
    {
        return $this->tx_service->transaction(function() use($params){
            if (!isset($params["user_id"])) return $this;

            $max_login_failed_attempts = intval($this->server_configuration->getConfigValue("MaxFailed.Login.Attempts"));
            // locks the row and adds 1 to the stored counter: the decision below uses the value after the increment.
            // A failure here is not caught, it must reach the transaction that wraps this call so it can retry it.
            $user = $this->user_service->updateFailedLoginAttempts($params["user_id"]);

            // already locked by a parallel attempt: one lock, one mail
            if (!$user->isActive()) return $this;

            if (intval($user->getLoginFailedAttempt()) < $max_login_failed_attempts) return $this;

            $action = sprintf
            (
                "Locked due to too many failed login attempts (%s)",
                $max_login_failed_attempts
            );
            $user_id = $user->getId();
            // after the commit, so a retried transaction does not repeat it
            $this->tx_service->afterCommit(function () use ($user_id, $action) {
                AddUserAction::dispatch($user_id, IPHelper::getUserIp(), $action);
            });

            // the automatic lock (failed login attempts) does not revoke the tokens the user already
            // holds: the access tokens issued before the lock stay valid until they expire
            // (OAuth2.AccessToken.Lifetime). It does not keep the user signed in anywhere else:
            // the refresh token grant and the code exchange reject an inactive owner, so every
            // application loses its session within one access token lifetime, and the IdP web session
            // ends on its next request. Only an administrator unlocks the account. Anyone who knows
            // an email can trigger this lock with wrong passwords: revoking here would only make
            // it immediate.
            $this->user_service->lockUser($user_id, false);
            return $this;
        });
    }
}
