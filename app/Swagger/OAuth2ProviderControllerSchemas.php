<?php

namespace App\Swagger\schemas;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'OAuth2TokenResponse',
    title: 'OAuth2 Token Response',
    description: 'Successful token response per RFC 6749 §5.1. access_token, token_type and expires_in are always present, except when a hybrid flow exchanges an authorization code obtained with response_type=code id_token: no access token is issued and the response carries id_token only.',
    type: 'object',
    properties: [
        new OA\Property(property: 'access_token', type: 'string', description: 'The access token issued by the authorization server'),
        new OA\Property(property: 'token_type', type: 'string', description: 'The type of the token (typically Bearer)', example: 'Bearer'),
        new OA\Property(property: 'expires_in', type: 'integer', description: 'Lifetime of the access token in seconds', example: 3600),
        new OA\Property(property: 'refresh_token', type: 'string', description: 'Refresh token. Issued when the client has refresh tokens enabled (web application, native or PKCE client) and the request asked for offline access (access_type=offline, or the offline_access scope), on the first consent or when consent was forced (approval_prompt=force or prompt=consent).', nullable: true),
        new OA\Property(property: 'scope', type: 'string', description: 'Space-delimited list of granted scopes'),
        new OA\Property(property: 'id_token', type: 'string', description: 'ID token JWT. Issued by the passwordless grant, and by the authorization_code grant when the code was obtained with the openid scope.', nullable: true),
    ]
)]
class OAuth2TokenResponseSchema
{
}

#[OA\Schema(
    schema: 'OAuth2ErrorResponse',
    title: 'OAuth2 Error Response',
    description: 'Error response per RFC 6749 §5.2',
    type: 'object',
    required: ['error'],
    properties: [
        new OA\Property(property: 'error', type: 'string', description: 'Error code', example: 'invalid_request'),
        new OA\Property(property: 'error_description', type: 'string', description: 'Human-readable error description'),
    ]
)]
class OAuth2ErrorResponseSchema
{
}

#[OA\Schema(
    schema: 'OAuth2IntrospectionResponse',
    title: 'OAuth2 Token Introspection Response',
    description: 'Metadata of a valid access token. Unlike RFC 7662 there is no "active" field: a token that is not valid is answered with 400 instead of 200, with error=invalid_token (expired or revoked) or error=invalid_grant (unknown). The user_* fields are present only when the token was issued to a user.',
    type: 'object',
    required: ['access_token', 'client_id', 'application_type', 'token_type', 'scope', 'audience', 'expires_in'],
    properties: [
        new OA\Property(property: 'access_token', type: 'string', description: 'The access token value'),
        new OA\Property(property: 'client_id', type: 'string', description: 'Client identifier'),
        new OA\Property(property: 'application_type', type: 'string', description: 'Application type of the client the token was issued to', enum: ['WEB_APPLICATION', 'JS_CLIENT', 'SERVICE', 'NATIVE']),
        new OA\Property(property: 'token_type', type: 'string', description: 'Token type', example: 'Bearer'),
        new OA\Property(property: 'scope', type: 'string', description: 'Space-delimited scopes'),
        new OA\Property(property: 'audience', type: 'string', description: 'Token audience'),
        new OA\Property(property: 'expires_in', type: 'integer', description: 'Remaining lifetime in seconds'),
        new OA\Property(property: 'user_id', type: 'integer', description: 'Resource owner user ID', nullable: true),
        new OA\Property(property: 'user_identifier', type: 'string', description: 'Resource owner identifier', nullable: true),
        new OA\Property(property: 'user_email', type: 'string', description: 'Resource owner email', nullable: true),
        new OA\Property(property: 'user_first_name', type: 'string', description: 'Resource owner first name', nullable: true),
        new OA\Property(property: 'user_last_name', type: 'string', description: 'Resource owner last name', nullable: true),
        new OA\Property(property: 'user_pic', type: 'string', format: 'uri', description: 'Resource owner profile picture URL', nullable: true),
        new OA\Property(
            property: 'user_groups',
            type: 'array',
            description: 'Resource owner group memberships',
            items: new OA\Items(
                type: 'object',
                properties: [
                    new OA\Property(property: 'id', type: 'integer'),
                    new OA\Property(property: 'created_at', type: 'integer', description: 'Epoch seconds'),
                    new OA\Property(property: 'updated_at', type: 'integer', description: 'Epoch seconds'),
                    new OA\Property(property: 'name', type: 'string'),
                    new OA\Property(property: 'slug', type: 'string'),
                    new OA\Property(property: 'active', type: 'boolean'),
                    new OA\Property(property: 'default', type: 'boolean'),
                ]
            ),
            nullable: true
        ),
        new OA\Property(property: 'user_email_verified', type: 'boolean', description: 'Whether the user email is verified', nullable: true),
        new OA\Property(property: 'user_language', type: 'string', description: 'User preferred language', nullable: true),
        new OA\Property(property: 'user_country', type: 'string', description: 'User country', nullable: true),
        new OA\Property(property: 'user_second_email', type: 'string', description: 'User second email', nullable: true),
        new OA\Property(property: 'user_third_email', type: 'string', description: 'User third email', nullable: true),
        new OA\Property(property: 'user_public_profile_show_fullname', type: 'boolean', description: 'Public profile setting: show the full name'),
        new OA\Property(property: 'user_public_profile_show_email', type: 'boolean', description: 'Public profile setting: show the email'),
        new OA\Property(property: 'user_public_profile_show_photo', type: 'boolean', description: 'Public profile setting: show the photo'),
        new OA\Property(property: 'user_public_profile_show_bio', type: 'boolean', description: 'Public profile setting: show the bio. When true, the response also carries user_bio, user_statement_of_interest, user_birthday, user_gender, user_gender_specify, user_company and user_job_title.'),
        new OA\Property(property: 'user_public_profile_show_social_media_info', type: 'boolean', description: 'Public profile setting: show social media. When true, the response also carries user_irc, user_linked_in_profile, user_github_user, user_wechat_user and user_twitter_name.'),
        new OA\Property(property: 'user_public_profile_show_telephone_number', type: 'boolean', description: 'Public profile setting: show the phone number. When true, the response also carries user_phone_number.'),
        new OA\Property(property: 'user_public_profile_allow_chat_with_me', type: 'boolean', description: 'Public profile setting: allow chat'),
        new OA\Property(property: 'user_bio', type: 'string', description: 'User bio. Only when user_public_profile_show_bio is true.', nullable: true),
        new OA\Property(property: 'user_statement_of_interest', type: 'string', description: 'User statement of interest. Only when user_public_profile_show_bio is true.', nullable: true),
        new OA\Property(property: 'user_birthday', type: 'string', description: 'User date of birth, formatted Y-m-d H:i:s. Only when user_public_profile_show_bio is true.', nullable: true, example: '1980-01-31 00:00:00'),
        new OA\Property(property: 'user_gender', type: 'string', description: 'User gender. Only when user_public_profile_show_bio is true.', nullable: true),
        new OA\Property(property: 'user_gender_specify', type: 'string', description: 'User gender, free text. Only when user_public_profile_show_bio is true.', nullable: true),
        new OA\Property(property: 'user_company', type: 'string', description: 'User company. Only when user_public_profile_show_bio is true.', nullable: true),
        new OA\Property(property: 'user_job_title', type: 'string', description: 'User job title. Only when user_public_profile_show_bio is true.', nullable: true),
        new OA\Property(property: 'user_phone_number', type: 'string', description: 'User phone number. Only when user_public_profile_show_telephone_number is true.', nullable: true),
        new OA\Property(property: 'user_irc', type: 'string', description: 'User IRC handle. Only when user_public_profile_show_social_media_info is true.', nullable: true),
        new OA\Property(property: 'user_linked_in_profile', type: 'string', description: 'User LinkedIn profile. Only when user_public_profile_show_social_media_info is true.', nullable: true),
        new OA\Property(property: 'user_github_user', type: 'string', description: 'User GitHub user. Only when user_public_profile_show_social_media_info is true.', nullable: true),
        new OA\Property(property: 'user_wechat_user', type: 'string', description: 'User WeChat user. Only when user_public_profile_show_social_media_info is true.', nullable: true),
        new OA\Property(property: 'user_twitter_name', type: 'string', description: 'User Twitter name. Only when user_public_profile_show_social_media_info is true.', nullable: true),
        new OA\Property(property: 'allowed_return_uris', type: 'string', description: 'Space-delimited redirect URIs of the client. Omitted when the client has none.'),
        new OA\Property(property: 'allowed_origins', type: 'string', description: 'Space-delimited allowed origins of the client. Omitted when the client has none.'),
    ]
)]
class OAuth2IntrospectionResponseSchema
{
}

#[OA\Schema(
    schema: 'JWKSResponse',
    title: 'JSON Web Key Set',
    description: 'JWK Set document per RFC 7517',
    type: 'object',
    required: ['keys'],
    properties: [
        new OA\Property(
            property: 'keys',
            type: 'array',
            description: 'Array of JSON Web Keys',
            items: new OA\Items(
                type: 'object',
                properties: [
                    new OA\Property(property: 'kty', type: 'string', description: 'Key type', example: 'RSA'),
                    new OA\Property(property: 'kid', type: 'string', description: 'Key ID'),
                    new OA\Property(property: 'use', type: 'string', description: 'Key usage', example: 'sig'),
                    new OA\Property(property: 'alg', type: 'string', description: 'Algorithm', example: 'RS256'),
                    new OA\Property(property: 'n', type: 'string', description: 'RSA modulus (Base64urlUInt-encoded)'),
                    new OA\Property(property: 'e', type: 'string', description: 'RSA exponent (Base64urlUInt-encoded)', example: 'AQAB'),
                ]
            )
        ),
    ]
)]
class JWKSResponseSchema
{
}

#[OA\Schema(
    schema: 'OpenIDDiscoveryResponse',
    title: 'OpenID Connect Discovery Document',
    description: 'OpenID Provider Configuration per OpenID Connect Discovery 1.0',
    type: 'object',
    required: ['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri', 'response_types_supported', 'subject_types_supported', 'id_token_signing_alg_values_supported'],
    properties: [
        new OA\Property(property: 'issuer', type: 'string', format: 'uri', description: 'Issuer identifier URL'),
        new OA\Property(property: 'authorization_endpoint', type: 'string', format: 'uri', description: 'Authorization endpoint URL'),
        new OA\Property(property: 'token_endpoint', type: 'string', format: 'uri', description: 'Token endpoint URL'),
        new OA\Property(property: 'userinfo_endpoint', type: 'string', format: 'uri', description: 'UserInfo endpoint URL'),
        new OA\Property(property: 'revocation_endpoint', type: 'string', format: 'uri', description: 'Token revocation endpoint URL'),
        new OA\Property(property: 'introspection_endpoint', type: 'string', format: 'uri', description: 'Token introspection endpoint URL'),
        new OA\Property(property: 'jwks_uri', type: 'string', format: 'uri', description: 'JSON Web Key Set URL'),
        new OA\Property(
            property: 'scopes_supported',
            type: 'array',
            description: 'Supported OAuth2 scopes',
            items: new OA\Items(type: 'string')
        ),
        new OA\Property(
            property: 'response_types_supported',
            type: 'array',
            description: 'Supported response types',
            items: new OA\Items(type: 'string')
        ),
        new OA\Property(
            property: 'response_modes_supported',
            type: 'array',
            description: 'Supported response modes',
            items: new OA\Items(type: 'string')
        ),
        new OA\Property(
            property: 'subject_types_supported',
            type: 'array',
            description: 'Supported subject types',
            items: new OA\Items(type: 'string')
        ),
        new OA\Property(
            property: 'id_token_signing_alg_values_supported',
            type: 'array',
            description: 'Supported ID token signing algorithms',
            items: new OA\Items(type: 'string')
        ),
        new OA\Property(property: 'end_session_endpoint', type: 'string', format: 'uri', description: 'End session (RP-initiated logout) endpoint URL'),
        new OA\Property(property: 'check_session_iframe', type: 'string', format: 'uri', description: 'Check session iframe URL (OpenID Connect Session Management)'),
        new OA\Property(
            property: 'claims_supported',
            type: 'array',
            description: 'Claims the server can return',
            items: new OA\Items(type: 'string')
        ),
        new OA\Property(
            property: 'id_token_encryption_alg_values_supported',
            type: 'array',
            description: 'Supported ID token encryption algorithms (alg)',
            items: new OA\Items(type: 'string')
        ),
        new OA\Property(
            property: 'id_token_encryption_enc_values_supported',
            type: 'array',
            description: 'Supported ID token encryption content algorithms (enc)',
            items: new OA\Items(type: 'string')
        ),
        new OA\Property(
            property: 'userinfo_signing_alg_values_supported',
            type: 'array',
            description: 'Supported UserInfo signing algorithms',
            items: new OA\Items(type: 'string')
        ),
        new OA\Property(
            property: 'userinfo_encryption_alg_values_supported',
            type: 'array',
            description: 'Supported UserInfo encryption algorithms. The server lists the alg and the enc values together here, and sends no userinfo_encryption_enc_values_supported.',
            items: new OA\Items(type: 'string')
        ),
        new OA\Property(
            property: 'token_endpoint_auth_methods_supported',
            type: 'array',
            description: 'Client authentication methods accepted by the token, revocation and introspection endpoints',
            items: new OA\Items(type: 'string')
        ),
        new OA\Property(
            property: 'display_values_supported',
            type: 'array',
            description: 'Supported values of the display parameter',
            items: new OA\Items(type: 'string')
        ),
        new OA\Property(
            property: 'third_party_identity_providers',
            type: 'array',
            description: 'Third-party identity providers enabled on this server, usable as the provider parameter of /oauth2/auth. The key is absent when none is enabled.',
            items: new OA\Items(type: 'string')
        ),
        new OA\Property(property: 'allows_native_auth', type: 'boolean', description: 'Server flag set by AUTH_ALLOWS_NATIVE_AUTH_CONFIG (default true)'),
        new OA\Property(property: 'allows_otp_auth', type: 'boolean', description: 'Server flag set by AUTH_ALLOWS_OTP_AUTH (default true): whether passwordless sign-in with a one-time code is offered'),
    ]
)]
class OpenIDDiscoveryResponseSchema
{
}
