<?php

namespace App\Swagger\schemas;

use App\libs\OAuth2\IClientScopes;
use OpenApi\Attributes as OA;

#[OA\SecurityScheme(
    securityScheme: 'OAuth2ClientsSecurity',
    type: 'oauth2',
    description: 'OAuth2 authentication for the service-client endpoints (service accounts only)',
    flows: [
        new OA\Flow(
            flow: 'clientCredentials',
            tokenUrl: L5_SWAGGER_CONST_TOKEN_URL,
            scopes: [
                IClientScopes::Write => 'Create and revoke the service clients the calling client owns',
            ]
        ),
    ]
)]
class OAuth2ClientApiControllerSecuritySchema
{
}
