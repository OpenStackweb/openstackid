<?php namespace App\Http\Utils;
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
 * Class CookieConstants
 * @package App\Http\Utils
 */
final class CookieConstants
{
    /**
     * Encrypted httpOnly cookie holding the ids of the accounts that signed in on this browser.
     */
    const RememberedAccounts = 'idp_acc';

    /**
     * Max accounts kept in the cookie (most recent first).
     */
    const RememberedAccountsMax = 5;

    /**
     * Cookie lifetime in MINUTES (Cookie::queue unit): 365 days.
     */
    const RememberedAccountsLifetimeMinutes = 365 * 24 * 60;
}
