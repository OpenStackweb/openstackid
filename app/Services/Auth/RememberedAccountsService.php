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

use App\Http\Utils\CookieConstants;
use Auth\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Session;

/**
 * Class RememberedAccountsService
 * @package App\Services\Auth
 */
final class RememberedAccountsService implements IRememberedAccountsService
{
    /**
     * @inheritDoc
     */
    public function add(User $user): void
    {
        $id = $user->getId();
        $ids = array_values(array_diff($this->getIds(), [$id]));
        array_unshift($ids, $id);
        $this->replaceIds($ids);
        Session::forget(self::SkipChooserSessionKey);
    }

    /**
     * @inheritDoc
     */
    public function getIds(): array
    {
        $raw = Request::cookie(CookieConstants::RememberedAccounts);
        if (!is_string($raw) || $raw === '') return [];

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return [];

        $ids = [];
        foreach ($decoded as $value) {
            if (is_int($value) && $value > 0) $ids[$value] = $value;
        }
        return array_slice(array_values($ids), 0, CookieConstants::RememberedAccountsMax);
    }

    /**
     * @inheritDoc
     */
    public function remove(int $id): array
    {
        $remaining = array_values(array_diff($this->getIds(), [$id]));
        $this->replaceIds($remaining);
        return $remaining;
    }

    /**
     * @inheritDoc
     */
    public function replaceIds(array $ids): void
    {
        $ids = array_slice(array_values(array_unique(array_map('intval', $ids))), 0, CookieConstants::RememberedAccountsMax);

        // Same flags and argument order as MFACookieManager::queueDeviceTrustCookie
        // (\Illuminate\Cookie\CookieJar::make): lifetime is in minutes; expiring uses a
        // negative lifetime with identical name/path/domain so the browser drops it.
        Cookie::queue
        (
            CookieConstants::RememberedAccounts,
            empty($ids) ? '' : json_encode($ids),
            empty($ids) ? -2628000 : CookieConstants::RememberedAccountsLifetimeMinutes,
            Config::get('session.path'),
            Config::get('session.domain'),
            true,   // secure
            true,   // httpOnly
            false,  // raw
            // the session cookie's policy ("none" by default): Sign in with Apple returns
            // through a cross-site POST, and a Lax cookie would not reach that callback,
            // so the account it records would replace the whole list
            Config::get('session.same_site')
        );
    }
}
