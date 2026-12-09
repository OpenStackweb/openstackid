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
 * Interface IRememberedAccountsService
 *
 * Accounts that signed in on this browser, kept as user ids (most recent first)
 * in an encrypted httpOnly cookie. Name and photo are never stored in it: callers
 * resolve the ids against the database when they render the account chooser.
 *
 * @package App\Services\Auth
 */
interface IRememberedAccountsService
{
    /**
     * Session flag set by "use another account" so the login form is not bounced
     * back to the account chooser. Cleared by add().
     */
    const SkipChooserSessionKey = 'account_chooser_skipped';

    /**
     * Records a deliberate sign-in: moves the user to the front, drops the oldest
     * beyond the cap and clears the "skip chooser" session flag.
     * @param User $user
     * @return void
     */
    public function add(User $user): void;

    /**
     * Ids read from the request cookie, most recent first. A missing, malformed
     * or foreign cookie yields an empty list.
     * @return int[]
     */
    public function getIds(): array;

    /**
     * Removes one id from the cookie. The queued cookie is not visible to this request
     * (getIds() still reads the old one), so the ids left are returned.
     * @param int $id
     * @return int[] the ids left, most recent first
     */
    public function remove(int $id): array;

    /**
     * Overwrites the cookie with the given ids (used to prune stale users).
     * An empty list expires the cookie.
     * @param int[] $ids
     * @return void
     */
    public function replaceIds(array $ids): void;
}
