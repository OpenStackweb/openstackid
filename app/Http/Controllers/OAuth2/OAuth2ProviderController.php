<?php
namespace App\Http\Controllers\OAuth2;
/**
 * Copyright 2015 OpenStack Foundation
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

use App\Http\Controllers\Controller;
use App\Http\Middleware\Authenticate;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\View;
use OAuth2\Exceptions\OAuth2BaseException;
use OAuth2\Factories\OAuth2AuthorizationRequestFactory;
use OAuth2\IOAuth2Protocol;
use OAuth2\OAuth2Message;
use OAuth2\Repositories\IClientRepository;
use OAuth2\Requests\OAuth2AccessTokenValidationRequest;
use OAuth2\Requests\OAuth2LogoutRequest;
use OAuth2\Requests\OAuth2TokenRequest;
use OAuth2\Requests\OAuth2TokenRevocationRequest;
use OAuth2\Responses\OAuth2Response;
use OAuth2\Strategies\OAuth2ResponseStrategyFactoryMethod;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Utils\Http\HttpContentType;
use Utils\Services\IAuthService;
use Illuminate\Support\Facades\Log;
use Exception;

/**
 * Class OAuth2ProviderController
 */
final class OAuth2ProviderController extends Controller
{
    /**
     * @var IOAuth2Protocol
     */
    private $oauth2_protocol;

    /**
     * @var IAuthService
     */
    private $auth_service;

    /**
     * @var IClientRepository
     */
    private $client_repository;

    /**
     * @param IOAuth2Protocol $oauth2_protocol
     * @param IClientRepository $client_repository
     * @param IAuthService $auth_service
     */
    public function __construct
    (
        IOAuth2Protocol $oauth2_protocol,
        IClientRepository $client_repository,
        IAuthService $auth_service
    ) {
        $this->oauth2_protocol = $oauth2_protocol;
        $this->auth_service = $auth_service;
        $this->client_repository = $client_repository;
    }

    /**
     * Authorize HTTP Endpoint
     * The authorization server MUST support the use of the HTTP "GET"
     * method [RFC2616] for the authorization endpoint and MAY support the
     * use of the "POST" method as well.
     * @return mixed
     */
    #[OA\Get(
        path: '/oauth2/auth',
        operationId: 'oauth2AuthorizeGet',
        summary: 'OAuth2 Authorization Endpoint (GET)',
        description: 'Initiates an OAuth2 authorization flow. Supports Authorization Code, Implicit, Hybrid, and OpenID Connect flows. Per RFC 6749 §3.1, GET is required.',
        tags: ['OAuth2 / OpenID Connect'],
        parameters: [
            new OA\Parameter(name: 'response_type', in: 'query', required: true, description: 'The OAuth 2.0 specification allows for registration of space-separated response_type parameter values. If a Response Type contains one of more space characters (%20), it is compared as a space-delimited list of values in which the order of values does not matter. Possible values are: code, token, id_token and otp.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'client_id', in: 'query', required: true, description: 'OAuth2 client identifier', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'redirect_uri', in: 'query', required: false, description: 'Redirect URI. Required, except with response_type=otp.', schema: new OA\Schema(type: 'string', format: 'uri')),
            new OA\Parameter(name: 'scope', in: 'query', required: true, description: 'Space-delimited scopes. Required: an empty scope, or one the client is not allowed, is rejected.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'state', in: 'query', required: false, description: 'Opaque state parameter', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'approval_prompt', in: 'query', required: false, description: 'Indicates whether the user should be re-prompted for consent. The default is auto, so a given user should only see the consent page for a given set of scopes the first time through the sequence. If the value is force, then the user sees a consent page even if they previously gave consent to your application for a given set of scopes.', schema: new OA\Schema(type: 'string', enum: ['auto', 'force'])),
            new OA\Parameter(name: 'access_type', in: 'query', required: false, description: 'Indicates whether your application needs to access an API when the user is not present at the browser. This parameter defaults to online. If your application needs to refresh access tokens when the user is not present at the browser, then use offline. This will result in your application obtaining a refresh token the first time your application exchanges an authorization code for a user. The OpenID Connect alternative is the offline_access scope with prompt=consent; access_type=offline together with the offline_access scope is rejected.', schema: new OA\Schema(type: 'string', enum: ['online', 'offline'])),
            new OA\Parameter(name: 'response_mode', in: 'query', required: false, description: 'OPTIONAL. Informs the Authorization Server of the mechanism to be used for returning Authorization Response parameters from the Authorization Endpoint. This use of this parameter is NOT RECOMMENDED with a value that specifies the same Response Mode as the default Response Mode for the Response Type used.\nThe default Response Mode for the OAuth 2.0 code Response Type is the query encoding. For purposes of this specification, the default Response Mode for the OAuth 2.0 token Response Type is the fragment encoding.', schema: new OA\Schema(type: 'string', enum: ['query', 'fragment', 'form_post', 'direct'])),
            new OA\Parameter(name: 'code_challenge', in: 'query', required: false, description: 'PKCE code challenge', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'code_challenge_method', in: 'query', required: false, description: 'PKCE challenge method. Required when code_challenge is sent.', schema: new OA\Schema(type: 'string', enum: ['plain', 'S256'])),
            new OA\Parameter(name: 'display', in: 'query', required: false, description: 'UI display preference (OIDC)', schema: new OA\Schema(type: 'string', enum: ['page', 'popup', 'touch', 'wap', 'native'])),
            new OA\Parameter(name: 'tenant', in: 'query', required: false, description: 'Tenant identifier', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'nonce', in: 'query', required: false, description: 'Value bound to the ID token to mitigate replay attacks. Required with response_type=otp, and with scope openid unless response_type is code.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'prompt', in: 'query', required: false, description: 'OpenID Connect (scope openid). Space-delimited list of: none (no user interaction; fails if login or consent is needed; cannot be combined with other values), login (the user must sign in again), consent (show the consent screen; required with the offline_access scope), select_account (show the account chooser).', schema: new OA\Schema(type: 'string'), example: 'login consent'),
            new OA\Parameter(name: 'max_age', in: 'query', required: false, description: 'OpenID Connect (scope openid). Maximum seconds since the user last signed in; an older session, or one restored from a remember-me cookie, must sign in again. Defaults to the client default_max_age.', schema: new OA\Schema(type: 'integer', minimum: 0)),
            new OA\Parameter(name: 'login_hint', in: 'query', required: false, description: 'OpenID Connect (scope openid). Email, or user id, of the user the request is for. Pre-fills the login, skips the account chooser, and pins the request to that user: it cannot be switched to another account.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'id_token_hint', in: 'query', required: false, description: 'OpenID Connect (scope openid). ID token (JWS or JWE) previously issued to this client, identifying the user the request is for. Pins the request to that user: it cannot be switched to another account.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'otp_login_hint', in: 'query', required: false, description: 'OpenID Connect (scope openid). One-time code that signs the user given in login_hint in without the login page. Sent together with login_hint.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'provider', in: 'query', required: false, description: 'OpenID Connect (scope openid). Third-party identity provider to send the user to instead of the login page. It must be enabled for the tenant (see third_party_identity_providers in the discovery document). Ignored with prompt=select_account, unless login_hint or id_token_hint names the user.', schema: new OA\Schema(type: 'string', enum: ['facebook', 'linkedin', 'apple', 'okta', 'lfid'])),
            new OA\Parameter(name: 'ui_locales', in: 'query', required: false, description: 'OpenID Connect (scope openid). Accepted for compatibility; the server does not use it.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'acr_values', in: 'query', required: false, description: 'OpenID Connect (scope openid). Accepted for compatibility; the server does not use it.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'connection', in: 'query', required: false, description: 'Passwordless (response_type=otp), required. Where the one-time code goes: email, or inline (returned in the response body; only for a resource server client allowed to act for this client, authenticated with its own credentials). The request validator also accepts sms, but no SMS delivery exists and the request fails.', schema: new OA\Schema(type: 'string', enum: ['email', 'inline'])),
            new OA\Parameter(name: 'send', in: 'query', required: false, description: 'Passwordless (response_type=otp), required. Only code (send the one-time code) is delivered: the request validator also accepts link, but the request fails.', schema: new OA\Schema(type: 'string', enum: ['code'])),
            new OA\Parameter(name: 'email', in: 'query', required: false, description: 'Passwordless (response_type=otp). Required with connection=email.', schema: new OA\Schema(type: 'string', format: 'email')),
        ],
        responses: [
            new OA\Response(response: HttpResponse::HTTP_OK, description: 'Authorization request processed (response in body), depends on "response_mode" param'),
            new OA\Response(response: HttpResponse::HTTP_FOUND, description: 'Redirect to client redirect_uri with authorization code, tokens, or error'),
            new OA\Response(response: HttpResponse::HTTP_BAD_REQUEST, description: 'Bad Request. A browser request (GET or form POST) gets the HTML error page; a request sent with a JSON Content-Type gets the JSON error.', content: [new OA\MediaType(mediaType: 'text/html', schema: new OA\Schema(type: 'string')), new OA\JsonContent(ref: '#/components/schemas/OAuth2ErrorResponse')]),
        ]
    )]
    #[OA\Post(
        path: '/oauth2/auth',
        operationId: 'oauth2AuthorizePost',
        summary: 'OAuth2 Authorization Endpoint (POST)',
        description: 'Initiates an OAuth2 authorization flow via POST. Same parameters as GET but sent as form data.',
        tags: ['OAuth2 / OpenID Connect'],
        requestBody: new OA\RequestBody(
            description: 'Authorization request parameters',
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/x-www-form-urlencoded',
                schema: new OA\Schema(ref: '#/components/schemas/OAuth2AuthorizationRequest')
            )
        ),
        responses: [
            new OA\Response(response: HttpResponse::HTTP_OK, description: 'Authorization request processed (response in body), depends on "response_mode" param'),
            new OA\Response(response: HttpResponse::HTTP_FOUND, description: 'Redirect to client redirect_uri with authorization code, tokens, or error'),
            new OA\Response(response: HttpResponse::HTTP_BAD_REQUEST, description: 'Bad Request. A browser request (GET or form POST) gets the HTML error page; a request sent with a JSON Content-Type gets the JSON error.', content: [new OA\MediaType(mediaType: 'text/html', schema: new OA\Schema(type: 'string')), new OA\JsonContent(ref: '#/components/schemas/OAuth2ErrorResponse')]),
        ]
    )]
    public function auth()
    {
        try {
            $response = $this->oauth2_protocol->authorize
            (
                OAuth2AuthorizationRequestFactory::getInstance()->build
                (
                    new OAuth2Message
                    (
                        Request::all()
                    )
                )
            );

            // this sign-in belongs to the application: forget the page the user asked for as a guest
            if (Auth::check())
                Session::forget(Authenticate::BackurlSessionKey);

            if ($response instanceof OAuth2Response) {
                $strategy = OAuth2ResponseStrategyFactoryMethod::buildStrategy
                (
                    $this->oauth2_protocol->getLastRequest(),
                    $response
                );
                return $strategy->handle($response);
            }

            return $response;
        } catch (OAuth2BaseException $ex1) {
            $payload = [
                'error' => $ex1->getError(),
                'error_description' => $ex1->getMessage()
            ];
            if (request()->isJson()) {
                return Response::json($payload, 400);
            }
            return Response::view
            (
                'errors.400',
                $payload,
                400
            );
        } catch (Exception $ex) {
            Log::error($ex);
            $payload = [
                'error' => "Bad Request",
                'error_description' => "Generic Error"
            ];
            if (request()->isJson()) {
                return Response::json($payload, 400);
            }
            return Response::view
            (
                'errors.400',
                $payload,
                400
            );
        }
    }

    /**
     * Token HTTP Endpoint
     * @return mixed
     */
    #[OA\Post(
        path: '/oauth2/token',
        operationId: 'oauth2Token',
        summary: 'OAuth2 Token Endpoint',
        description: 'Issues access tokens. Supports the authorization_code, client_credentials, refresh_token and passwordless grant types; any other grant_type, including password, is answered with 400 and error=invalid_grant.',
        tags: ['OAuth2 / OpenID Connect'],
        security: [['OAuth2ProviderClientBasic' => []], []],
        requestBody: new OA\RequestBody(
            description: 'Token request parameters',
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/x-www-form-urlencoded',
                schema: new OA\Schema(ref: '#/components/schemas/OAuth2TokenRequest')
            )
        ),
        responses: [
            new OA\Response(response: HttpResponse::HTTP_OK, description: 'Successful token response', content: new OA\JsonContent(ref: '#/components/schemas/OAuth2TokenResponse')),
            new OA\Response(response: HttpResponse::HTTP_BAD_REQUEST, description: 'Token error', content: new OA\JsonContent(ref: '#/components/schemas/OAuth2ErrorResponse')),
        ]
    )]
    public function token()
    {

        $response = $this->oauth2_protocol->token
        (
            new OAuth2TokenRequest
            (
                new OAuth2Message
                (
                    Request::all()
                )
            )
        );

        if ($response instanceof OAuth2Response) {
            $strategy = OAuth2ResponseStrategyFactoryMethod::buildStrategy
            (
                $this->oauth2_protocol->getLastRequest(),
                $response
            );
            return $strategy->handle($response);
        }

        return $response;
    }

    /**
     * Revoke Token HTTP Endpoint
     * @return mixed
     */
    #[OA\Post(
        path: '/oauth2/token/revoke',
        operationId: 'oauth2RevokeToken',
        summary: 'OAuth2 Token Revocation Endpoint',
        description: 'Revokes an access token or refresh token per RFC 7009. It always answers 200: a token that does not exist, an invalid request and invalid client credentials are logged and answered with 200 as well, so the response does not tell whether anything was revoked.',
        tags: ['OAuth2 / OpenID Connect'],
        security: [['OAuth2ProviderClientBasic' => []], []],
        requestBody: new OA\RequestBody(
            description: 'Token revocation parameters',
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/x-www-form-urlencoded',
                schema: new OA\Schema(ref: '#/components/schemas/OAuth2TokenRevocationRequest')
            )
        ),
        responses: [
            new OA\Response(response: HttpResponse::HTTP_OK, description: 'Request processed. Returned on success and on every error.'),
        ]
    )]
    public function revoke()
    {
        $response = $this->oauth2_protocol->revoke
        (
            new OAuth2TokenRevocationRequest
            (
                new OAuth2Message
                (
                    Request::all()
                )
            )
        );

        if ($response instanceof OAuth2Response) {
            $strategy = OAuth2ResponseStrategyFactoryMethod::buildStrategy
            (
                $this->oauth2_protocol->getLastRequest(),
                $response
            );
            return $strategy->handle($response);
        }

        return $response;
    }

    /**
     * @see http://tools.ietf.org/html/draft-richer-oauth-introspection-04
     * Introspection Token HTTP Endpoint
     * @return mixed
     */
    #[OA\Post(
        path: '/oauth2/token/introspection',
        operationId: 'oauth2IntrospectToken',
        summary: 'OAuth2 Token Introspection Endpoint',
        description: 'Returns metadata about a valid access token: the client, scopes, audience, remaining lifetime and, for a token issued to a user, the user. Unlike RFC 7662, a token that is not valid is answered with 400, not with 200 and active=false: error=invalid_token for an expired or revoked token, and error=invalid_grant for an unknown token or, when the caller is not a resource server client, for a token issued to another client. The server remembers an expired or revoked token for a limited time (one hour by default) and then answers error=invalid_grant, as for an unknown one, so a caller must take both errors as a token that is not valid.',
        tags: ['OAuth2 / OpenID Connect'],
        security: [['OAuth2ProviderClientBasic' => []], []],
        requestBody: new OA\RequestBody(
            description: 'Token introspection parameters',
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/x-www-form-urlencoded',
                schema: new OA\Schema(ref: '#/components/schemas/OAuth2TokenIntrospectionRequest')
            )
        ),
        responses: [
            new OA\Response(response: HttpResponse::HTTP_OK, description: 'Token introspection response', content: new OA\JsonContent(ref: '#/components/schemas/OAuth2IntrospectionResponse')),
            new OA\Response(response: HttpResponse::HTTP_BAD_REQUEST, description: 'The token is expired or revoked (error=invalid_token), the token is unknown to the server or was issued to another client (error=invalid_grant), or the request or the client authentication is invalid', content: new OA\JsonContent(ref: '#/components/schemas/OAuth2ErrorResponse')),
        ]
    )]
    public function introspection()
    {

        $response = $this->oauth2_protocol->introspection
        (
            new OAuth2AccessTokenValidationRequest
            (
                new OAuth2Message
                (
                    Request::all()
                )
            )
        );

        if ($response instanceof OAuth2Response) {
            $strategy = OAuth2ResponseStrategyFactoryMethod::buildStrategy
            (
                $this->oauth2_protocol->getLastRequest(),
                $response
            );
            return $strategy->handle($response);
        }

        return $response;
    }

    /**
     *  OP's JSON Web Key Set [JWK] document.
     * @return string
     */
    #[OA\Get(
        path: '/oauth2/certs',
        operationId: 'oauth2GetCerts',
        summary: 'JSON Web Key Set (JWKS) Endpoint',
        description: 'Returns the OpenID Provider JSON Web Key Set document containing public keys used for signing tokens (RFC 7517).',
        tags: ['OAuth2 / OpenID Connect'],
        responses: [
            new OA\Response(response: HttpResponse::HTTP_OK, description: 'JWKS document', content: new OA\JsonContent(ref: '#/components/schemas/JWKSResponse')),
        ]
    )]
    public function certs()
    {

        $doc = $this->oauth2_protocol->getJWKSDocument();
        $response = Response::make($doc, 200);
        $response->header('Content-Type', HttpContentType::Json);

        return $response;
    }

    #[OA\Get(
        path: '/.well-known/openid-configuration',
        operationId: 'oauth2Discovery',
        summary: 'OpenID Connect Discovery Endpoint',
        description: 'Returns the OpenID Provider Configuration document per OpenID Connect Discovery 1.0.',
        tags: ['OAuth2 / OpenID Connect'],
        responses: [
            new OA\Response(response: HttpResponse::HTTP_OK, description: 'OpenID Connect Discovery document', content: new OA\JsonContent(ref: '#/components/schemas/OpenIDDiscoveryResponse')),
        ]
    )]
    #[OA\Get(
        path: '/oauth2/.well-known/openid-configuration',
        operationId: 'oauth2DiscoveryAlias',
        summary: 'OpenID Connect Discovery Endpoint (oauth2-prefixed alias)',
        description: 'Alias for /.well-known/openid-configuration. Returns the OpenID Provider Configuration document per OpenID Connect Discovery 1.0.',
        tags: ['OAuth2 / OpenID Connect'],
        responses: [
            new OA\Response(response: HttpResponse::HTTP_OK, description: 'OpenID Connect Discovery document', content: new OA\JsonContent(ref: '#/components/schemas/OpenIDDiscoveryResponse')),
        ]
    )]
    public function discovery()
    {

        $doc = $this->oauth2_protocol->getDiscoveryDocument();
        $response = Response::make($doc, 200);
        $response->header('Content-Type', HttpContentType::Json);

        return $response;
    }

    /**
     * @see http://openid.net/specs/openid-connect-session-1_0.html#OPiframe
     */
    #[OA\Get(
        path: '/oauth2/check-session',
        operationId: 'oauth2CheckSession',
        summary: 'OpenID Connect Check Session iFrame',
        description: 'Returns the HTML iFrame page used by clients for OIDC Session Management (OpenID Connect Session Management 1.0 §3). The URL is advertised as check_session_iframe in the discovery document.',
        tags: ['OAuth2 / OpenID Connect'],
        responses: [
            new OA\Response(response: HttpResponse::HTTP_OK, description: 'Session check iFrame HTML page', content: new OA\MediaType(mediaType: 'text/html')),
        ]
    )]
    public function checkSessionIFrame()
    {
        $data = [];
        return View::make("oauth2.session.check-session", $data);
    }

    /**
     * @see http://openid.net/specs/openid-connect-session-1_0.html#RPLogout
     */
    #[OA\Get(
        path: '/oauth2/end-session',
        operationId: 'oauth2EndSessionGet',
        summary: 'OpenID Connect End Session Endpoint (GET)',
        description: 'Initiates RP-Initiated Logout per OpenID Connect Session Management 1.0. Terminates the user session and optionally redirects to the post-logout URI.',
        tags: ['OAuth2 / OpenID Connect'],
        parameters: [
            new OA\Parameter(name: 'client_id', in: 'query', required: true, description: 'OAuth2 client identifier', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'id_token_hint', in: 'query', required: false, description: 'Previously issued ID token', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'post_logout_redirect_uri', in: 'query', required: false, description: 'URI to redirect after logout (must be registered)', schema: new OA\Schema(type: 'string', format: 'uri')),
            new OA\Parameter(name: 'state', in: 'query', required: false, description: 'Opaque state parameter returned in the redirect', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: HttpResponse::HTTP_FOUND, description: 'Redirect to post_logout_redirect_uri'),
            new OA\Response(response: HttpResponse::HTTP_OK, description: 'Session ended page (HTML)'),
            new OA\Response(response: HttpResponse::HTTP_BAD_REQUEST, description: 'Invalid logout request. A request that fails validation (for example without client_id) gets the HTML error page; an error found while processing a valid request (unknown client, post_logout_redirect_uri not allowed, invalid id_token_hint) gets the JSON error.', content: [new OA\MediaType(mediaType: 'text/html', schema: new OA\Schema(type: 'string')), new OA\JsonContent(ref: '#/components/schemas/OAuth2ErrorResponse')]),
        ]
    )]
    #[OA\Post(
        path: '/oauth2/end-session',
        operationId: 'oauth2EndSessionPost',
        summary: 'OpenID Connect End Session Endpoint (POST)',
        description: 'Initiates RP-Initiated Logout via POST. Same parameters as GET but sent as form data.',
        tags: ['OAuth2 / OpenID Connect'],
        requestBody: new OA\RequestBody(
            description: 'End session parameters',
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/x-www-form-urlencoded',
                schema: new OA\Schema(ref: '#/components/schemas/OAuth2EndSessionRequest')
            )
        ),
        responses: [
            new OA\Response(response: HttpResponse::HTTP_FOUND, description: 'Redirect to post_logout_redirect_uri'),
            new OA\Response(response: HttpResponse::HTTP_OK, description: 'Session ended page (HTML)'),
            new OA\Response(response: HttpResponse::HTTP_BAD_REQUEST, description: 'Invalid logout request. A request that fails validation (for example without client_id) gets the HTML error page; an error found while processing a valid request (unknown client, post_logout_redirect_uri not allowed, invalid id_token_hint) gets the JSON error.', content: [new OA\MediaType(mediaType: 'text/html', schema: new OA\Schema(type: 'string')), new OA\JsonContent(ref: '#/components/schemas/OAuth2ErrorResponse')]),
        ]
    )]
    public function endSession()
    {
        $request = new OAuth2LogoutRequest
        (
            new OAuth2Message
            (
                Request::all()
            )
        );

        if (!$request->isValid()) {
            Log::error(sprintf('invalid OAuth2LogoutRequest %s', $request->getLastValidationError()));
            return Response::view('errors.400', [
                'error' => 'Invalid logout request.',
                'error_description' => $request->getLastValidationError()
            ], 400);
        }

        $response = $this->oauth2_protocol->endSession($request);

        if ($response instanceof OAuth2Response) {
            $strategy = OAuth2ResponseStrategyFactoryMethod::buildStrategy($request, $response);
            return $strategy->handle($response);
        }

        return View::make('oauth2.session.session-ended');
    }
}