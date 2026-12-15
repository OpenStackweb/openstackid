<?php

namespace App\Swagger\schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'OAuth2TokenRequest',
    title: 'OAuth2 Token Request',
    description: 'Token request parameters per RFC 6749 §4.1.3. Fields required vary by grant_type.',
    type: 'object',
    required: ['grant_type'],
    properties: [
        new OA\Property(property: 'grant_type', type: 'string', description: 'OAuth2 grant type. The implicit and hybrid flows have no token request of their own: they get tokens from /oauth2/auth, and a hybrid flow exchanges its code here with authorization_code.', enum: ['authorization_code', 'client_credentials', 'refresh_token', 'passwordless']),
        new OA\Property(property: 'code', type: 'string', description: 'Authorization code (authorization_code grant)'),
        new OA\Property(property: 'code_verifier', type: 'string', description: 'PKCE code verifier (authorization_code grant with PKCE)'),
        new OA\Property(property: 'redirect_uri', type: 'string', format: 'uri', description: 'Redirect URI (must match the one used in authorization request)'),
        new OA\Property(property: 'client_id', type: 'string', description: 'Client identifier. Sent in the body with client_secret_post, and alone by a public client with PKCE enabled. Omit when using HTTP Basic auth.'),
        new OA\Property(property: 'client_secret', type: 'string', description: 'Client secret, for client_secret_post. Omit when using HTTP Basic auth or a client assertion.'),
        new OA\Property(property: 'client_assertion_type', type: 'string', description: 'Client assertion type, for private_key_jwt and client_secret_jwt. Sent together with client_assertion.', enum: ['urn:ietf:params:oauth:client-assertion-type:jwt-bearer']),
        new OA\Property(property: 'client_assertion', type: 'string', description: 'Signed JWT that authenticates the client (private_key_jwt or client_secret_jwt). Sent together with client_assertion_type.'),
        new OA\Property(property: 'refresh_token', type: 'string', description: 'Refresh token (refresh_token grant)'),
        new OA\Property(property: 'scope', type: 'string', description: 'Space-delimited scopes'),
        new OA\Property(property: 'audience', type: 'string', description: 'Target audience (client_credentials grant)'),
        new OA\Property(property: 'connection', type: 'string', description: 'Connection type (passwordless grant)', enum: ['sms', 'email']),
        new OA\Property(property: 'otp', type: 'string', description: 'One-time password code (passwordless grant)'),
        new OA\Property(property: 'email', type: 'string', description: 'Email address (passwordless grant, connection=email)'),
        new OA\Property(property: 'phone_number', type: 'string', description: 'Phone number (passwordless grant, connection=sms)'),
    ]
)]
class OAuth2TokenRequestSchema
{
}
