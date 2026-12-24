<?php namespace Auth;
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
use Illuminate\Support\Facades\Config;
use OAuth2\OAuth2Protocol;
use Utils\Services\ICacheService;

/**
 * Class UserSessionsInvalidation
 * Locking (deactivating) a user ends its web session on the next request, because the account is inactive.
 * Unlocking it before that request would let the session resume without a fresh sign-in.
 *
 * The lock writes its instant in the user (User::$sessions_invalid_before), in the transaction of the lock and
 * under the lock of the row: no clock of the caller and no window between the commit and a later write.
 * Every sign-in stamps its session with the value the user has at that moment (the epoch of the sessions of
 * the user); a session whose epoch is not the current one was opened before a lock and is over for good.
 * A session that signs in while the lock commits reads either the old epoch (stale, so it is over) or the
 * account already inactive (so it cannot sign in): it never ends up with the new one by mistake.
 *
 * The logout cutoff is the part kept in the cache: no id_token_hint minted before the lock can restore a
 * session (see AuthService::markUserLoggedOut()).
 * @package Auth
 */
final class UserSessionsInvalidation
{
    /**
     * Session key: the epoch of the sessions of the user when this session signed in.
     */
    const SessionEpochKey = 'sessions_epoch';

    /**
     * @param User $user
     * @return int the epoch to stamp a session that signs in now: 0 if the user was never locked
     */
    public static function epochOf(User $user): int
    {
        return $user->getSessionsInvalidBefore() ?? 0;
    }

    /**
     * Key of the logout cutoff of the user (see AuthService::markUserLoggedOut()).
     * @param int $user_id
     * @return string
     */
    public static function loggedOutAtKey(int $user_id): string
    {
        return 'user.logged_out_at.' . $user_id;
    }

    /**
     * The logout cutoff has to outlive the id_tokens it invalidates (and the sessions it ends).
     * @return int seconds
     */
    private static function ttl(): int
    {
        return max(OAuth2Protocol::MaxIdTokenLifetime, intval(Config::get('session.lifetime', 120)) * 60);
    }

    /**
     * Moves the logout cutoff of the user to now: call it once the lock is committed.
     * @param ICacheService $cache_service
     * @param int $user_id
     */
    public static function markLoggedOut(ICacheService $cache_service, int $user_id): void
    {
        $cache_service->setSingleValue(self::loggedOutAtKey($user_id), (string)time(), self::ttl());
    }

    /**
     * @param User $user
     * @param mixed $session_epoch the SessionEpochKey of the session, null if it has none
     * @return bool whether the session was opened before the last lock of the user. A session without epoch
     *              predates the column: it is valid only while the user was never locked.
     */
    public static function isInvalidated(User $user, $session_epoch): bool
    {
        return intval($session_epoch) !== self::epochOf($user);
    }
}
