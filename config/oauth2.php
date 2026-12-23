<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Validate Resource Server IP Address
    |--------------------------------------------------------------------------
    |
    | When enabled, validates that the resource server IP address matches
    | the request IP and the access token audience.
    |
    */
    'validate_resource_server_ip' => env('OAUTH2_VALIDATE_RESOURCE_SERVER_IP', false),

    /*
    |--------------------------------------------------------------------------
    | OAuth2 Console Allowed Groups
    |--------------------------------------------------------------------------
    |
    | Comma separated list of group slugs whose members can see the
    | "OAUTH2 Console" menu and use /admin/clients, /admin/grants and the
    | related admin API. If empty or unset, NOBODY has access (secure default).
    |
    */
    'console_allowed_groups' => array_values(array_filter(array_map('trim', explode(',', (string)env('OAUTH2_CONSOLE_ALLOWED_GROUPS', ''))))),

    /*
    |--------------------------------------------------------------------------
    | Service clients (POST/DELETE /api/v1/clients)
    |--------------------------------------------------------------------------
    |
    | allowed_scopes: JSON object mapping the client_id of each calling service
    | to the scope names it may give the clients it creates, e.g.
    | {"<stream-api client_id>":["signage/read","ably-token/create"]}.
    | A caller that is not listed cannot create clients (secure default).
    |
    | public_key_lifetime_years: validity of the public key of each created
    | client, counted from its creation.
    |
    */
    'service_clients' => [
        'allowed_scopes' => (function () {
            $value = json_decode((string)env('OAUTH2_SERVICE_CLIENTS_ALLOWED_SCOPES', '{}'), true);
            return is_array($value) ? $value : [];
        })(),
        'public_key_lifetime_years' => intval(env('OAUTH2_SERVICE_CLIENTS_PUBLIC_KEY_LIFETIME_YEARS', 10)),
    ],
];
