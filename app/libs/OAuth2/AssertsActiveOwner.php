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

use Auth\User;
use Illuminate\Support\Facades\Log;
use OAuth2\Exceptions\InvalidGrantTypeException;

/**
 * Trait AssertsActiveOwner
 * For the classes that issue tokens from a credential of a user. The using class provides $this->auth_service.
 * assertActiveOwner holds the check; assertOwnerIsActive also loads the owner.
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

        $this->assertActiveOwner
        (
            $this->auth_service->getUserById(intval($owner_id)),
            intval($owner_id),
            sprintf("Owner of %s is not active.", $credential)
        );
    }

    /**
     * For an owner the caller already loaded, for instance under its row lock.
     * @param User|null $owner null when there is no user with that id
     * @param int $owner_id
     * @param string $error_message reaches the client and the logs: never the value of a code or token
     * @param string $error_class the OAuth2 exception to throw
     * @return void
     * @throws \Exception an instance of $error_class
     */
    private function assertActiveOwner
    (
        ?User  $owner,
        int    $owner_id,
        string $error_message,
        string $error_class = InvalidGrantTypeException::class
    ): void
    {
        if (is_null($owner) || !$owner->isActive()) {
            Log::warning(sprintf("assertActiveOwner owner %s: %s", $owner_id, $error_message));
            throw new $error_class($error_message);
        }
    }

    /**
     * A lock that revokes the tokens also ends the codes and refresh tokens issued before it, even after an
     * unlock. A missing owner or issue date passes.
     * @param User|null $owner
     * @param string|null $issued UTC issue date of the credential
     * @param string $credential names it in the error, which reaches the client and the logs: never its value
     * @return void
     * @throws InvalidGrantTypeException
     */
    private function assertNotRevokedByLock(?User $owner, $issued, string $credential): void
    {
        if (is_null($owner) || empty($issued)) return;

        if ($owner->hasLockRevokedGrantsCreatedAt(new \DateTimeImmutable($issued, new \DateTimeZone('UTC')))) {
            Log::warning(sprintf("assertNotRevokedByLock %s of user %s was issued before a lock that revoked the tokens", $credential, $owner->getId()));
            throw new InvalidGrantTypeException(sprintf("%s was revoked by a lock of its owner.", ucfirst($credential)));
        }
    }
}
