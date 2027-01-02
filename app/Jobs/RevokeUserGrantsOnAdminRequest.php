<?php namespace App\Jobs;
/*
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
 * Class RevokeUserGrantsOnAdminRequest
 * Revokes all OAuth2 grants for a user across all clients when a server admin asks for it
 * ("Revoke All Tokens" on the edit user page).
 * @package App\Jobs
 */
class RevokeUserGrantsOnAdminRequest extends RevokeUserGrants
{
    /**
     * @param User $user the user whose grants are revoked
     * @param User|null $admin the server admin who asked for it
     */
    public function __construct(User $user, ?User $admin)
    {
        parent::__construct
        (
            $user,
            null,
            sprintf
            (
                "admin request by user %s (%s)",
                !is_null($admin) ? $admin->getEmail() : 'N/A',
                !is_null($admin) ? $admin->getId() : 'N/A'
            ),
            !is_null($admin) ? $admin->getId() : null
        );
    }
}
