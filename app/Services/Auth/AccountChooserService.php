<?php namespace App\Services\Auth;
/**
 * Copyright 2026 OpenStack Foundation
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

use Auth\User;
use Illuminate\Support\Facades\Session;
use OAuth2\Services\ISecurityContextService;
use Utils\Services\IAuthService;

/**
 * Class AccountChooserService
 * @package App\Services\Auth
 */
final class AccountChooserService implements IAccountChooserService
{
    /**
     * @var IRememberedAccountsService
     */
    private $remembered_accounts_service;

    /**
     * @var IAuthService
     */
    private $auth_service;

    /**
     * @var ISecurityContextService
     */
    private $security_context_service;

    /**
     * @param IRememberedAccountsService $remembered_accounts_service
     * @param IAuthService $auth_service
     * @param ISecurityContextService $security_context_service
     */
    public function __construct
    (
        IRememberedAccountsService $remembered_accounts_service,
        IAuthService $auth_service,
        ISecurityContextService $security_context_service
    )
    {
        $this->remembered_accounts_service = $remembered_accounts_service;
        $this->auth_service = $auth_service;
        $this->security_context_service = $security_context_service;
    }

    /**
     * @inheritDoc
     */
    public function shouldOfferChooser(bool $has_login_hint): bool
    {
        if ($this->auth_service->isUserLogged()) return false;

        if (Session::get(IRememberedAccountsService::SkipChooserSessionKey)) return false;

        if ($has_login_hint) return false;

        $ctx = $this->security_context_service->get();
        if (!is_null($ctx) && !empty($ctx->getRequestedUserId())) return false;

        // a pending login (OTP sent, 2FA challenge) or a failed one the form must show
        if (Session::has('username') || Session::has('flow')) return false;

        // a cookie read, no database: the accounts are resolved when the chooser renders
        return !empty($this->remembered_accounts_service->getIds());
    }

    /**
     * @inheritDoc
     */
    public function skipForThisSession(): void
    {
        Session::put(IRememberedAccountsService::SkipChooserSessionKey, true);
    }

    /**
     * @inheritDoc
     */
    public function getAccounts(): array
    {
        return $this->resolve($this->remembered_accounts_service->getIds());
    }

    /**
     * @inheritDoc
     */
    public function removeAccount(int $id): array
    {
        return $this->resolve($this->remembered_accounts_service->remove($id));
    }

    /**
     * @param int[] $ids
     * @return User[]
     */
    private function resolve(array $ids): array
    {
        $users = [];
        foreach ($ids as $id) {
            $user = $this->auth_service->getUserById($id);
            if (!is_null($user) && $user->canLogin()) $users[] = $user;
        }

        $alive = array_map(fn(User $u) => $u->getId(), $users);
        if ($alive !== $ids) $this->remembered_accounts_service->replaceIds($alive);

        return $users;
    }
}
