<?php namespace App\ModelSerializers\OAuth2;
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

use App\ModelSerializers\BaseSerializer;
use Models\OAuth2\Client;

/**
 * Class ServiceClientSerializer
 * What the service-client API answers about a client: never a secret.
 * @package App\ModelSerializers\OAuth2
 */
final class ServiceClientSerializer extends BaseSerializer
{
    protected static $array_mappings = [
        'ClientId'        => 'client_id:json_string',
        'ApplicationName' => 'app_name:json_string',
        'ApplicationType' => 'application_type:json_string',
        'Active'          => 'active:json_boolean',
    ];

    public function serialize($expand = null, array $fields = [], array $relations = [], array $params = [])
    {
        $client = $this->object;
        if (!$client instanceof Client) return [];

        $values = parent::serialize($expand, $fields, $relations, $params);
        $values['token_endpoint_auth_method'] = $client->getTokenEndpointAuthInfo()->getAuthenticationMethod();
        $scopes = array_map(fn($scope) => $scope->getName(), $client->getClientScopes());
        sort($scopes);
        $values['scopes'] = $scopes;
        return $values;
    }
}
