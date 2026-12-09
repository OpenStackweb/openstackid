<?php namespace Tests\Concerns;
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
use Illuminate\Cookie\CookieValuePrefix;

/**
 * Trait RememberedAccountsCookie
 * For BrowserKit tests: builds the idp_acc cookie a browser would send, and reads the one
 * the last response set.
 * @package Tests\Concerns
 */
trait RememberedAccountsCookie
{
    /**
     * idp_acc as the browser would send it back: encrypted by EncryptCookies.
     * @param int[] $ids
     * @return array cookie jar for $this->call()
     */
    protected function rememberedAccountsCookie(array $ids): array
    {
        $value = CookieValuePrefix::create(CookieConstants::RememberedAccounts, app('encrypter')->getKey()) . json_encode($ids);
        return [CookieConstants::RememberedAccounts => app('encrypter')->encrypt($value, false)];
    }

    /**
     * Ids carried by the idp_acc cookie of the last response, null if it did not set one.
     * The cookie is encrypted by EncryptCookies, so decrypt it the way the middleware does.
     * @return int[]|null
     */
    protected function responseAccountIds(): ?array
    {
        foreach ($this->response->headers->getCookies() as $cookie) {
            if ($cookie->getName() !== CookieConstants::RememberedAccounts) continue;
            $this->assertTrue($cookie->isHttpOnly(), 'idp_acc must be httpOnly');
            // an expired cookie is how the service clears the list
            if ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() < time()) return [];
            $plain = CookieValuePrefix::remove(
                app('encrypter')->decrypt($cookie->getValue(), false)
            );
            return json_decode($plain, true);
        }
        return null;
    }
}
