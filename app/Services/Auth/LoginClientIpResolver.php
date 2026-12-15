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

/**
 * Class LoginClientIpResolver
 *
 * The address of the client that sent a login request, for the captcha counters.
 *
 * In every deployment the app sits behind proxies (the k8s gateway or the Cloudflare tunnel),
 * so REMOTE_ADDR is a private address. The proxy that faced the client appends the client's
 * address as the last X-Forwarded-For entry; the entries to its left come from the request
 * and can be forged, so only the last one is used. Request::ip() cannot be used here: the
 * app trusts no proxy, so it returns the private address, the same for every client.
 *
 * @package App\Services\Auth
 */
final class LoginClientIpResolver
{
    /**
     * @param string|null $remote_addr REMOTE_ADDR
     * @param string|null $forwarded_for the X-Forwarded-For header
     * @return string
     */
    public static function resolve(?string $remote_addr, ?string $forwarded_for): string
    {
        $remote_addr = trim((string)$remote_addr);

        if (!self::isPrivateAddress($remote_addr)) {
            return $remote_addr;
        }

        $entries = explode(',', (string)$forwarded_for);
        $last = trim(end($entries));

        return filter_var($last, FILTER_VALIDATE_IP) !== false ? $last : $remote_addr;
    }

    /**
     * Private (10/8, 172.16/12, 192.168/16, fc00::/7) or reserved (127/8, ::1, ...) addresses:
     * the proxies in front of the app.
     * @param string $ip
     * @return bool
     */
    private static function isPrivateAddress(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
