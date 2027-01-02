<?php namespace App\libs\OAuth2;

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
 * Interface IClientScopes
 * Scopes of the service-client API (OAuth2 clients created and revoked by services).
 * Resource servers match scopes by name, so the name must not be one another API already uses
 * (mailing-api accepts clients/write for its own clients).
 * @package App\libs\OAuth2
 */
interface IClientScopes
{
    const string Write = 'oauth2-clients/write';
}
