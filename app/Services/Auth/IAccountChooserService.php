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

/**
 * Interface IAccountChooserService
 *
 * The account chooser: when a guest's login opens on it, and which of this browser's
 * remembered accounts (IRememberedAccountsService) it offers.
 *
 * @package App\Services\Auth
 */
interface IAccountChooserService
{
    /**
     * Whether a guest's login should open on the account chooser: this browser has
     * remembered accounts and the login has no context the chooser would discard (a named
     * user, a requested user, a pending login or 2FA challenge), and the user did not pick
     * "use another account". How the login answers (a relying party's provider, a native
     * client's JSON) stays with the login strategy, which may still not show the chooser.
     * @param bool $has_login_hint the login request names a user; presence counts, so login_hint=0 too
     * @return bool
     */
    public function shouldOfferChooser(bool $has_login_hint): bool;

    /**
     * "Use another account": the login stops opening on the chooser for this session,
     * until the next sign-in (IRememberedAccountsService::add() clears it).
     * @return void
     */
    public function skipForThisSession(): void;

    /**
     * Remembered users that can still sign in, most recent first. Ids that no longer
     * resolve are pruned from the cookie, so the chooser can never loop.
     * @return User[]
     */
    public function getAccounts(): array;

    /**
     * Forgets one account on this browser.
     * @param int $id
     * @return User[] the accounts left, most recent first
     */
    public function removeAccount(int $id): array;
}
