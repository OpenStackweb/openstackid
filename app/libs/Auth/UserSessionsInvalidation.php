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
 * Unlocking it before that request would let the session resume without a fresh sign-in: a marker, written
 * when the lock commits, tells the sessions opened before it apart, so they stay ended after the unlock.
 * Every sign-in stamps its session (OnUserLogin); the sessions stamped at or before the marker are invalid.
 * The marker also moves the logout cutoff, so no id_token_hint minted before the lock can restore a session.
 * @package Auth
 */
final class UserSessionsInvalidation
{
    /**
     * Session key: when this session signed in (microtime).
     */
    const SessionStartedAtKey = 'session_started_at';

    /**
     * @param int $user_id
     * @return string
     */
    public static function lockedAtKey(int $user_id): string
    {
        return 'user.sessions_locked_at.' . $user_id;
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
     * Writes the marker of the sessions the lock ends: call it once the lock is committed.
     * The marker of the lock does not expire. session.lifetime is an idle timeout: a session that requests a
     * public route (/oauth2/check-session) keeps being renewed without going through the check, so no
     * lifetime of the marker is long enough to be sure that every session of before the lock is gone. A
     * session stamped at or before it is dead for good; a later lock moves it forward.
     * @param ICacheService $cache_service
     * @param int $user_id
     */
    public static function mark(ICacheService $cache_service, int $user_id): void
    {
        $cache_service->setSingleValue(self::lockedAtKey($user_id), (string)microtime(true));
        $cache_service->setSingleValue(self::loggedOutAtKey($user_id), (string)time(), self::ttl());
    }

    /**
     * @param ICacheService $cache_service
     * @param int $user_id
     * @param mixed $session_started_at the SessionStartedAtKey of the session, null if it has none
     * @return bool whether the session was opened before the user was locked
     */
    public static function isInvalidated(ICacheService $cache_service, int $user_id, $session_started_at): bool
    {
        $locked_at = $cache_service->getSingleValue(self::lockedAtKey($user_id));
        if (empty($locked_at)) return false;
        // a session without stamp predates the marker
        return empty($session_started_at) || floatval($session_started_at) <= floatval($locked_at);
    }
}
