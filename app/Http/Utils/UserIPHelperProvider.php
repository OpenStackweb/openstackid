<?php namespace App\Http\Utils;
/**
 * Copyright 2019 OpenStack Foundation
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

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Request;
/**
 * Class UserIPHelperProvider
 * @package App\Http\Utils
 */
final class UserIPHelperProvider implements IUserIPHelperProvider
{

    public function getCurrentUserIpAddress(): string
    {
        Log::debug(sprintf("UserIPHelperProvider::getCurrentUserIpAddress HTTP_CLIENT_IP %s HTTP_X_FORWARDED_FOR %s REMOTE_ADDR %s",
            $_SERVER['HTTP_CLIENT_IP'] ?? 'N/A',
            $_SERVER['HTTP_X_FORWARDED_FOR'] ?? 'N/A',
            $_SERVER['REMOTE_ADDR'] ?? 'N/A'
        ));
        $ip = $_SERVER['HTTP_CLIENT_IP'] ?? ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
        Log::debug(sprintf("UserIPHelperProvider::getCurrentUserIpAddress ip %s", $ip));
        return $ip;
    }

    public function getEdgeClientIpAddress(): string
    {
        $remote_addr = trim((string)Request::server('REMOTE_ADDR'));

        if (!self::isPrivateAddress($remote_addr)) {
            return $remote_addr;
        }

        $entries = explode(',', (string)Request::header('X-Forwarded-For'));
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