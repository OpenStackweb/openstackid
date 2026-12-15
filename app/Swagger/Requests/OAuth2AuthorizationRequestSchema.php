<?php

namespace App\Swagger\schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'OAuth2AuthorizationRequest',
    title: 'OAuth2 Authorization Request',
    description: 'Authorization request parameters per RFC 6749 §4.1.1 and OpenID Connect Core §3.1.2.1, plus the passwordless (response_type=otp) parameters',
    type: 'object',
    required: ['response_type', 'client_id'],
    properties: [
        new OA\Property(property: 'response_type', type: 'string', description: 'The OAuth 2.0 specification allows for registration of space-separated response_type parameter values. If a Response Type contains one of more space characters (%20), it is compared as a space-delimited list of values in which the order of values does not matter. Possible values are: code, token, id_token, otp, none. The "none" value cannot be used with any other response type value.'),
        new OA\Property(property: 'client_id', type: 'string', description: 'OAuth2 client identifier'),
        new OA\Property(property: 'redirect_uri', type: 'string', format: 'uri', description: 'Redirect URI. Required, except with response_type=otp and send=code.'),
        new OA\Property(property: 'scope', type: 'string', description: 'Space-delimited scopes'),
        new OA\Property(property: 'state', type: 'string', description: 'Opaque state parameter'),
        new OA\Property(property: 'approval_prompt', type: 'string', description: 'Indicates whether the user should be re-prompted for consent. The default is auto, so a given user should only see the consent page for a given set of scopes the first time through the sequence. If the value is force, then the user sees a consent page even if they previously gave consent to your application for a given set of scopes.', enum: ['auto', 'force']),
        new OA\Property(property: 'access_type', type: 'string', description: 'Indicates whether your application needs to access an API when the user is not present at the browser. This parameter defaults to online. If your application needs to refresh access tokens when the user is not present at the browser, then use offline. This will result in your application obtaining a refresh token the first time your application exchanges an authorization code for a user. The OpenID Connect alternative is the offline_access scope with prompt=consent; access_type=offline together with the offline_access scope is rejected.', enum: ['online', 'offline']),
        new OA\Property(property: 'response_mode', type: 'string', description: 'OPTIONAL. Informs the Authorization Server of the mechanism to be used for returning Authorization Response parameters from the Authorization Endpoint. This use of this parameter is NOT RECOMMENDED with a value that specifies the same Response Mode as the default Response Mode for the Response Type used.\nThe default Response Mode for the OAuth 2.0 code Response Type is the query encoding. For purposes of this specification, the default Response Mode for the OAuth 2.0 token Response Type is the fragment encoding.', enum: ['query', 'fragment', 'form_post', 'direct']),
        new OA\Property(property: 'code_challenge', type: 'string', description: 'PKCE code challenge'),
        new OA\Property(property: 'code_challenge_method', type: 'string', description: 'Optional. PKCE challenge method', enum: ['plain', 'S256']),
        new OA\Property(property: 'display', type: 'string', description: 'UI display preference (OIDC)', enum: ['page', 'popup', 'touch', 'wap', 'native']),
        new OA\Property(property: 'tenant', type: 'string', description: 'Tenant identifier'),
        new OA\Property(property: 'nonce', type: 'string', description: 'Value bound to the ID token to mitigate replay attacks. Required with response_type=otp, and with scope openid unless response_type is code.'),
        new OA\Property(property: 'prompt', type: 'string', description: 'OpenID Connect (scope openid). Space-delimited list of: none (no user interaction; fails if login or consent is needed; cannot be combined with other values), login (the user must sign in again), consent (show the consent screen; required with the offline_access scope), select_account (show the account chooser).', example: 'login consent'),
        new OA\Property(property: 'max_age', type: 'integer', minimum: 0, description: 'OpenID Connect (scope openid). Maximum seconds since the user last signed in; an older session, or one restored from a remember-me cookie, must sign in again. Defaults to the client default_max_age.'),
        new OA\Property(property: 'login_hint', type: 'string', description: 'OpenID Connect (scope openid). Email, or user id, of the user the request is for. Pre-fills the login, skips the account chooser, and pins the request to that user: it cannot be switched to another account.'),
        new OA\Property(property: 'id_token_hint', type: 'string', description: 'OpenID Connect (scope openid). ID token (JWS or JWE) previously issued to this client, identifying the user the request is for. Pins the request to that user: it cannot be switched to another account.'),
        new OA\Property(property: 'otp_login_hint', type: 'string', description: 'OpenID Connect (scope openid). One-time code that signs the user given in login_hint in without the login page. Sent together with login_hint.'),
        new OA\Property(property: 'provider', type: 'string', description: 'OpenID Connect (scope openid). Third-party identity provider to send the user to instead of the login page. It must be enabled for the tenant (see third_party_identity_providers in the discovery document). Ignored with prompt=select_account, unless login_hint or id_token_hint names the user.', enum: ['facebook', 'linkedin', 'apple', 'okta', 'lfid']),
        new OA\Property(property: 'ui_locales', type: 'string', description: 'OpenID Connect (scope openid). Accepted for compatibility; the server does not use it.'),
        new OA\Property(property: 'acr_values', type: 'string', description: 'OpenID Connect (scope openid). Accepted for compatibility; the server does not use it.'),
        new OA\Property(property: 'connection', type: 'string', description: 'Passwordless (response_type=otp), required. Where the one-time code goes: email, sms, or inline (returned in the response body; only for a resource server client allowed to act for this client, authenticated with its own credentials).', enum: ['email', 'sms', 'inline']),
        new OA\Property(property: 'send', type: 'string', description: 'Passwordless (response_type=otp), required. code sends the one-time code; link sends a sign-in link and needs redirect_uri.', enum: ['code', 'link']),
        new OA\Property(property: 'email', type: 'string', format: 'email', description: 'Passwordless (response_type=otp). Required with connection=email.'),
        new OA\Property(property: 'phone_number', type: 'string', description: 'Passwordless (response_type=otp). Required with connection=sms.'),
    ]
)]
class OAuth2AuthorizationRequestSchema
{
}