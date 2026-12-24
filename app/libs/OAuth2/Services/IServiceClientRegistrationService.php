<?php namespace OAuth2\Services;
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

use models\exceptions\EntityNotFoundException;
use models\exceptions\ValidationException;

/**
 * Interface IServiceClientRegistrationService
 * Lets an approved service create SERVICE clients that authenticate with private_key_jwt,
 * limited to the scopes configured for that service, and revoke the clients it created.
 * @package OAuth2\Services
 */
interface IServiceClientRegistrationService
{
    /**
     * Creates a SERVICE client owned by the owner of the calling client, with the given public key
     * and exactly the requested scopes. A repeated request with a public key that a client created by
     * the same caller already has returns that client instead of creating another one, even when the
     * caller's list of scopes changed since.
     *
     * @param string $caller_client_id client_id of the calling service (from its access token)
     * @param array $payload app_name, public_key_pem, scopes, and optionally kid and alg
     * @return RegisteredServiceClient
     * @throws ValidationException when the request breaks the policy; nothing is written
     */
    public function register(string $caller_client_id, array $payload): RegisteredServiceClient;

    /**
     * Deletes a client created by the calling service, which revokes its tokens.
     *
     * @param string $caller_client_id client_id of the calling service (from its access token)
     * @param string $client_id client_id of the client to revoke
     * @throws EntityNotFoundException when the client does not exist
     * @throws ValidationException when the client was not created by the caller; nothing is deleted
     */
    public function revoke(string $caller_client_id, string $client_id): void;
}
