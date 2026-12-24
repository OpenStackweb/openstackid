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
 * Class RevokeUserGrantsOnUserLocked
 * Revokes all OAuth2 grants for a user across all clients after an administrative lock.
 * @package App\Jobs
 */
class RevokeUserGrantsOnUserLocked extends RevokeUserGrants
{
    const REASON = 'user locked';

    /**
     * @param User $user the locked user
     * @param int|null $actor_id the administrator who locked it
     */
    public function __construct(User $user, ?int $actor_id = null)
    {
        // the instant of the lock, taken under the lock of the row (User::markTokensRevoked): the queue, a retry
        // and the synchronous fallback all use it, so none of them reaches what the user got after the unlock
        parent::__construct($user, null, self::REASON, $actor_id, $user->getTokensRevokedBeforeDate() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }
}
