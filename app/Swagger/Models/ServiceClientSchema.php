<?php namespace App\Swagger\schemas;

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

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ServiceClient',
    title: 'Service Client',
    description: 'A service client created through the API; never carries a secret',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer', example: 1234),
        new OA\Property(property: 'created_at', type: 'integer', description: 'Epoch seconds', example: 1766500000),
        new OA\Property(property: 'updated_at', type: 'integer', description: 'Epoch seconds', example: 1766500000),
        new OA\Property(property: 'client_id', type: 'string', example: 'Xb2kq9.openstack.client'),
        new OA\Property(property: 'app_name', type: 'string', example: 'sign-42'),
        new OA\Property(property: 'application_type', type: 'string', example: 'SERVICE'),
        new OA\Property(property: 'active', type: 'boolean', example: true),
        new OA\Property(property: 'token_endpoint_auth_method', type: 'string', example: 'private_key_jwt'),
        new OA\Property(property: 'scopes', type: 'array', items: new OA\Items(type: 'string'), example: ['signage/read']),
    ]
)]
class ServiceClientSchema
{
}
