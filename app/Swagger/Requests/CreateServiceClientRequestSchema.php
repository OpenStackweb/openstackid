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
    schema: 'CreateServiceClientRequest',
    title: 'Create Service Client Request',
    description: 'Request body for creating a service client',
    type: 'object',
    required: ['app_name', 'public_key_pem', 'scopes'],
    properties: [
        new OA\Property(property: 'app_name', type: 'string', maxLength: 255, description: 'Unique application name', example: 'sign-42'),
        new OA\Property(property: 'public_key_pem', type: 'string', description: 'RSA public key (PEM), longer than 1024 bits; the matching private key signs the client assertions', example: "-----BEGIN PUBLIC KEY-----\n...\n-----END PUBLIC KEY-----"),
        new OA\Property(property: 'alg', type: 'string', enum: ['RS256', 'RS384', 'RS512', 'PS256', 'PS384', 'PS512'], default: 'RS256', description: 'Algorithm the client signs its assertions with'),
        new OA\Property(property: 'kid', type: 'string', maxLength: 255, description: 'Key id of the public key: letters, digits, blanks and - . , / _, as in the console; defaults to app_name'),
        new OA\Property(property: 'scopes', type: 'array', minItems: 1, items: new OA\Items(type: 'string'), description: 'Scopes for the new client; each must be in the list configured for the calling client', example: ['signage/read']),
    ]
)]
class CreateServiceClientRequestSchema
{
}
