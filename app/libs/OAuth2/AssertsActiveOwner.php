<?php namespace OAuth2;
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

use Illuminate\Support\Facades\Log;
use OAuth2\Exceptions\InvalidGrantTypeException;

/**
 * Trait AssertsActiveOwner
 * For the classes that issue tokens from a credential of a user. The using class provides $this->auth_service.
 * @package OAuth2
 */
trait AssertsActiveOwner
{
    /**
     * The owner of a code or token must exist and be active: a credential issued before its owner was locked
     * (deactivated) gives nothing. A credential without an owner passes.
     * @param int|null $owner_id
     * @param string $credential names it in the error, which reaches the client and the logs: never its value
     * @return void
     * @throws InvalidGrantTypeException
     */
    private function assertOwnerIsActive($owner_id, string $credential): void
    {
        if (intval($owner_id) <= 0) return;

        $owner = $this->auth_service->getUserById(intval($owner_id));
        if (is_null($owner) || !$owner->isActive()) {
            Log::warning(sprintf("assertOwnerIsActive owner %s of the %s is not active", $owner_id, $credential));
            throw new InvalidGrantTypeException(sprintf("Owner of %s is not active.", $credential));
        }
    }
}
