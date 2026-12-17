<?php

namespace App\Swagger\schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'OAuth2TokenRevocationRequest',
    title: 'OAuth2 Token Revocation Request',
    description: 'Token revocation request parameters per RFC 7009 §2.1',
    type: 'object',
    required: ['token'],
    properties: [
        new OA\Property(property: 'token', type: 'string', description: 'The token to revoke'),
        new OA\Property(property: 'token_type_hint', type: 'string', description: 'Hint about the token type', enum: ['access_token', 'refresh_token']),
        new OA\Property(property: 'client_id', type: 'string', description: 'Client identifier. Sent in the body with client_secret_post, and alone by a public client with PKCE enabled. Omit when using HTTP Basic auth.'),
        new OA\Property(property: 'client_secret', type: 'string', description: 'Client secret, for client_secret_post. Omit when using HTTP Basic auth or a client assertion.'),
        new OA\Property(property: 'client_assertion_type', type: 'string', description: 'Client assertion type, for private_key_jwt and client_secret_jwt. Sent together with client_assertion.', enum: ['urn:ietf:params:oauth:client-assertion-type:jwt-bearer']),
        new OA\Property(property: 'client_assertion', type: 'string', description: 'Signed JWT that authenticates the client (private_key_jwt or client_secret_jwt). Sent together with client_assertion_type.'),
    ]
)]
class OAuth2TokenRevocationRequestSchema
{
}
