<?php

namespace App\Swagger\schemas;

use OpenApi\Attributes as OA;

#[OA\SecurityScheme(
    securityScheme: 'OAuth2ProviderClientBasic',
    type: 'http',
    scheme: 'basic',
    description: 'client_secret_basic: HTTP Basic authentication with OAuth2 client_id:client_secret (RFC 6749 §2.3.1). The token, revocation and introspection endpoints also accept client credentials in the form body instead: client_id and client_secret (client_secret_post), client_assertion_type and client_assertion (private_key_jwt, client_secret_jwt), or client_id alone for a public client with PKCE enabled.'
)]
class OAuth2ProviderControllerSecuritySchema
{
}