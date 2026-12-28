<?php namespace Tests\unit;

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

use App\libs\OAuth2\Exceptions\ReloadSessionException;
use Auth\User;
use Exception;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use jwa\cryptographic_algorithms\DigitalSignatures_MACs_Registry;
use jwa\JSONWebSignatureAndEncryptionAlgorithms;
use jwk\IJWK;
use jwk\impl\OctetSequenceJWKFactory;
use jwk\impl\OctetSequenceJWKSpecification;
use jwk\impl\RSAJWKFactory;
use jwk\impl\RSAJWKPEMPrivateKeySpecification;
use jwk\JSONWebKeyPublicKeyUseValues;
use jwk\JSONWebKeyTypes;
use jws\impl\specs\JWS_ParamsSpecification;
use jws\JWSFactory;
use jwt\impl\JWTClaimSet;
use jwt\JWTClaim;
use Mockery;
use Models\OAuth2\Client;
use Models\OAuth2\ServerPrivateKey;
use OAuth2\Models\IClient;
use OAuth2\Models\JWTResponseInfo;
use OAuth2\Models\Principal;
use OAuth2\Models\SecurityContext;
use OAuth2\Models\SessionReloadHint;
use OAuth2\OAuth2Message;
use OAuth2\OAuth2Protocol;
use OAuth2\Repositories\IClientRepository;
use OAuth2\Repositories\IServerPrivateKeyRepository;
use OAuth2\Requests\OAuth2AuthenticationRequest;
use OAuth2\Requests\OAuth2AuthorizationRequest;
use OAuth2\Requests\OAuth2Request;
use OAuth2\Responses\OAuth2Response;
use OAuth2\Services\IApiScopeService;
use OAuth2\Services\IClientJWKSetReader;
use OAuth2\Services\IClientService;
use OAuth2\Services\IMementoOAuth2SerializerService;
use OAuth2\Services\IPrincipalService;
use OAuth2\Services\ISecurityContextService;
use OAuth2\Services\ITokenService;
use OAuth2\Services\IUserConsentService;
use OAuth2\Strategies\IOAuth2AuthenticationStrategy;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use libs\utils\ITransactionService;
use utils\json_types\JsonValue;
use utils\json_types\NumericDate;
use utils\json_types\StringOrURI;
use Utils\Services\IAuthService;
use Utils\Services\ILogService;

/**
 * Concrete subclass of InteractiveGrantType for testing.
 * Implements the abstract methods with minimal stubs.
 */
class TestableInteractiveGrantType extends \OAuth2\GrantTypes\InteractiveGrantType
{
    public function __construct(
        IClientService                  $client_service,
        IClientRepository               $client_repository,
        ITokenService                   $token_service,
        ILogService                     $log_service,
        ISecurityContextService         $security_context_service,
        IPrincipalService               $principal_service,
        IAuthService                    $auth_service,
        IUserConsentService             $user_consent_service,
        IApiScopeService                $scope_service,
        IOAuth2AuthenticationStrategy   $auth_strategy,
        IMementoOAuth2SerializerService $memento_service,
        IServerPrivateKeyRepository     $server_private_key_repository,
        IClientJWKSetReader             $jwk_set_reader_service
    ) {
        parent::__construct(
            $client_service,
            $client_repository,
            $token_service,
            $log_service,
            $security_context_service,
            $principal_service,
            $auth_service,
            $user_consent_service,
            $scope_service,
            $auth_strategy,
            $memento_service,
            $server_private_key_repository,
            $jwk_set_reader_service
        );
    }

    public function canHandle(OAuth2Request $request): bool
    {
        return true;
    }

    public function getType()
    {
        return [];
    }

    public function getResponseType()
    {
        return OAuth2Protocol::OAuth2Protocol_ResponseType_Code;
    }

    public function buildTokenRequest(OAuth2Request $request)
    {
        return null;
    }

    public function completeFlow(OAuth2Request $request)
    {
        return null;
    }

    protected function buildResponse(OAuth2AuthorizationRequest $request, $has_former_consent): OAuth2Response
    {
        return Mockery::mock(OAuth2Response::class);
    }

    protected function checkClientTypeAccess(IClient $client): void
    {
        // no-op for tests
    }

    /**
     * Expose the protected handle() method for testing.
     */
    public function publicHandle(OAuth2Request $request): mixed
    {
        return $this->handle($request);
    }
}

/**
 * Class InteractiveGrantTypeTest
 *
 * Tests for InteractiveGrantType focusing on:
 * - Fix A: mustAuthenticateUser logs out user when processUserHint throws
 * - Fix C: id_token_hint is only processed once (isProcessedParam guard)
 * - Regression: the old buggy behavior that redirected to profile
 *
 * @package Tests\unit
 */
class InteractiveGrantTypeTest extends TestCase
{
    private $auth_service;
    private $memento_service;
    private $client_repository;
    private $token_service;
    private $client_service;
    private $log_service;
    private $security_context_service;
    private $principal_service;
    private $user_consent_service;
    private $scope_service;
    private $auth_strategy;
    private $server_private_key_repository;
    private $jwk_set_reader_service;
    private $grant_type;

    protected function setUp(): void
    {
        parent::setUp();

        // Clear any resolved facade instances left by prior tests (e.g.,
        // integration tests that bootstrap the full Laravel Application).
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        // Set up a minimal facade root so Log:: calls don't crash.
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $app = new Container();
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('debug', 'info', 'warning', 'error', 'critical', 'log')
            ->zeroOrMoreTimes()
            ->andReturnNull();
        $app->instance('log', $logger);
        Facade::setFacadeApplication($app);

        $this->auth_service = Mockery::mock(IAuthService::class);
        $this->memento_service = Mockery::mock(IMementoOAuth2SerializerService::class);
        $this->client_repository = Mockery::mock(IClientRepository::class);
        $this->token_service = Mockery::mock(ITokenService::class);
        $this->client_service = Mockery::mock(IClientService::class);
        $this->log_service = Mockery::mock(ILogService::class);
        $this->security_context_service = Mockery::mock(ISecurityContextService::class);
        $this->principal_service = Mockery::mock(IPrincipalService::class);
        $this->user_consent_service = Mockery::mock(IUserConsentService::class);
        $this->scope_service = Mockery::mock(IApiScopeService::class);
        $this->auth_strategy = Mockery::mock(IOAuth2AuthenticationStrategy::class);
        $this->server_private_key_repository = Mockery::mock(IServerPrivateKeyRepository::class);
        $this->jwk_set_reader_service = Mockery::mock(IClientJWKSetReader::class);

        // Suppress log calls
        $this->log_service->shouldReceive('debug_msg')->andReturnNull();
        $this->log_service->shouldReceive('warning')->andReturnNull();
        $this->log_service->shouldReceive('warning_msg')->andReturnNull();
        $this->log_service->shouldReceive('error')->andReturnNull();
        $this->log_service->shouldReceive('error_msg')->andReturnNull();
        $this->log_service->shouldReceive('info')->andReturnNull();

        // Default principal service mock (used by shouldForceReLogin)
        $principal = new Principal();
        $principal->setState([0, time(), '']);
        $this->principal_service->shouldReceive('get')->andReturn($principal)->byDefault();

        $this->grant_type = new TestableInteractiveGrantType(
            $this->client_service,
            $this->client_repository,
            $this->token_service,
            $this->log_service,
            $this->security_context_service,
            $this->principal_service,
            $this->auth_service,
            $this->user_consent_service,
            $this->scope_service,
            $this->auth_strategy,
            $this->memento_service,
            $this->server_private_key_repository,
            $this->jwk_set_reader_service
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        parent::tearDown();
    }

    /**
     * OIDC Session Management: session_state is sha256(client_id + origin + session_id + salt) . '.' . salt
     */
    public function testGetSessionStateHashesClientOriginSessionAndSalt(): void
    {
        $session_state = $this->grant_type->getSessionState('https://client.example.com', 'test-client-id', 'session-id');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}\.[0-9a-f]{32}$/', $session_state);

        [$hash, $salt] = explode('.', $session_state);

        $this->assertSame(hash('sha256', 'test-client-idhttps://client.example.comsession-id' . $salt), $hash);
        $this->assertNotSame($session_state, $this->grant_type->getSessionState('https://client.example.com', 'test-client-id', 'session-id'));
    }

    /**
     * Build a valid OAuth2AuthenticationRequest (OIDC) with the given extra params merged in.
     */
    private function buildOIDCRequest(array $extra = []): OAuth2AuthenticationRequest
    {
        $params = array_merge([
            OAuth2Protocol::OAuth2Protocol_ResponseType => OAuth2Protocol::OAuth2Protocol_ResponseType_Code,
            OAuth2Protocol::OAuth2Protocol_ClientId => 'test-client-id',
            OAuth2Protocol::OAuth2Protocol_RedirectUri => 'https://client.example.com/callback',
            OAuth2Protocol::OAuth2Protocol_Scope => 'openid profile',
            OAuth2Protocol::OAuth2Protocol_State => 'random-state',
            OAuth2Protocol::OAuth2Protocol_Nonce => 'random-nonce',
        ], $extra);

        $msg = new OAuth2Message($params);
        $auth_request = new OAuth2AuthorizationRequest($msg);
        return new OAuth2AuthenticationRequest($auth_request);
    }

    /**
     * Set up common mocks for a client that passes all validation checks.
     */
    private function setupValidClient(): Client
    {
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('isActive')->andReturn(true);
        $client->shouldReceive('isLocked')->andReturn(false);
        $client->shouldReceive('getApplicationName')->andReturn('Test App');
        $client->shouldReceive('getId')->andReturn(1);
        $client->shouldReceive('getClientId')->andReturn('test-client-id');
        $client->shouldReceive('isUriAllowed')->andReturn(true);
        $client->shouldReceive('isScopeAllowed')->andReturn(true);
        $client->shouldReceive('getDefaultMaxAge')->andReturn(0);
        $client->shouldReceive('getMaxAllowedUserSessions')->andReturn(0);

        $this->client_repository
            ->shouldReceive('getClientById')
            ->with('test-client-id')
            ->andReturn($client);

        return $client;
    }

    /**
     * Set up mocks for a logged-in user who has already authenticated.
     */
    private function setupLoggedInUser(): User
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn(42);

        $this->auth_service->shouldReceive('isUserLogged')->andReturn(true);
        $this->auth_service->shouldReceive('getCurrentUser')->andReturn($user);
        $this->auth_service->shouldReceive('getUserAuthenticationResponse')
            ->andReturn(IAuthService::AuthenticationResponse_None);

        // principal_service->get() is called by shouldForceReLogin()
        $principal = new Principal();
        $principal->setState([42, time(), 'test-opbs']);
        $this->principal_service->shouldReceive('get')->andReturn($principal);

        return $user;
    }

    /**
     * Set up security context mock.
     */
    private function setupSecurityContext(): void
    {
        $security_context = new SecurityContext();

        $this->security_context_service
            ->shouldReceive('get')
            ->andReturn($security_context);

        $this->security_context_service
            ->shouldReceive('save')
            ->andReturnNull();
    }

    /**
     * Allow the auth_service and memento_service cleanup calls that happen
     * in the outer catch block of handle() or in normal flow cleanup.
     */
    private function allowCleanupCalls(): void
    {
        $this->auth_service->shouldReceive('clearUserAuthorizationResponse')->andReturnNull();
        $this->auth_service->shouldReceive('clearUserAuthenticationResponse')->andReturnNull();
        $this->memento_service->shouldReceive('forget')->andReturnNull();
    }

    // -----------------------------------------------------------------------
    // Fix A: mustAuthenticateUser logs user out when processUserHint throws
    // -----------------------------------------------------------------------

    /**
     * When processUserHint throws a generic exception during handle(),
     * the user MUST be logged out before being redirected to login.
     *
     * This is the fix for the bug where the user stayed authenticated,
     * causing OAuth2LoginStrategy::getLogin() to redirect to profile
     * instead of showing the login page.
     */
    public function testHandleLogsOutUserWhenProcessUserHintThrowsException(): void
    {
        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_LoginHint => 'nonexistent@example.com',
        ]);

        $client = $this->setupValidClient();
        $this->setupSecurityContext();
        $this->allowCleanupCalls();

        // The user is currently logged in
        $this->auth_service->shouldReceive('isUserLogged')->andReturn(true);
        $this->auth_service->shouldReceive('getUserAuthenticationResponse')
            ->andReturn(IAuthService::AuthenticationResponse_None);

        // getUserByUsername will throw, simulating a DB error or similar failure
        $this->auth_service->shouldReceive('getUserByUsername')
            ->with('nonexistent@example.com')
            ->andThrow(new Exception('User lookup failed'));

        // FIX A: logout(false) MUST be called before redirecting to login
        $this->auth_service->shouldReceive('logout')
            ->with(false)
            ->once();

        // After the exception, the flow should save the memento and redirect to login
        $this->memento_service->shouldReceive('serialize')->once();

        $login_redirect = 'login-redirect-response';
        $this->auth_strategy->shouldReceive('doLogin')
            ->once()
            ->andReturn($login_redirect);

        $result = $this->grant_type->publicHandle($request);

        $this->assertEquals($login_redirect, $result);
    }

    /**
     * Regression test: Without fix A, the old code did NOT call logout()
     * when processUserHint threw, leaving the user authenticated.
     * This verifies the fix is in place by asserting logout IS called.
     */
    public function testRegressionProcessUserHintExceptionWithoutLogoutCausedProfileRedirect(): void
    {
        // Simulate the exact scenario that caused the bug:
        // 1. User is logged in (just submitted consent)
        // 2. processUserHint throws on re-entry (e.g., login_hint lookup fails)
        // 3. Without logout, doLogin -> getLogin() -> user is logged in -> profile redirect

        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_LoginHint => 'bad-hint',
        ]);

        $client = $this->setupValidClient();
        $this->setupSecurityContext();
        $this->allowCleanupCalls();

        $this->auth_service->shouldReceive('isUserLogged')->andReturn(true);
        $this->auth_service->shouldReceive('getUserAuthenticationResponse')
            ->andReturn(IAuthService::AuthenticationResponse_None);

        // login_hint is not a valid email, so unwrapUserId is called
        $this->auth_service->shouldReceive('unwrapUserId')
            ->with('bad-hint')
            ->andThrow(new Exception('Invalid user identifier'));

        // The critical assertion: logout MUST be called
        $this->auth_service->shouldReceive('logout')
            ->with(false)
            ->once();

        $this->memento_service->shouldReceive('serialize')->once();
        $this->auth_strategy->shouldReceive('doLogin')->once()->andReturn('login-response');

        $result = $this->grant_type->publicHandle($request);

        $this->assertEquals('login-response', $result);
    }

    // -----------------------------------------------------------------------
    // Fix C: id_token_hint processed only once
    // -----------------------------------------------------------------------

    /**
     * After id_token_hint is processed, subsequent passes through handle()
     * must NOT re-process it (the isProcessedParam guard must work).
     */
    public function testIdTokenHintIsNotReprocessedOnSubsequentPasses(): void
    {
        // Build a request where login_hint and id_token_hint are both already processed
        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_LoginHint => 'user@example.com',
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => 'some.jwt.token',
        ]);

        // Mark both as already processed (simulating previous passes)
        $request->markParamAsProcessed(OAuth2Protocol::OAuth2Protocol_LoginHint);
        $request->markParamAsProcessed(OAuth2Protocol::OAuth2Protocol_IDTokenHint);

        $client = $this->setupValidClient();
        $user = $this->setupLoggedInUser();
        $this->setupSecurityContext();

        $this->token_service->shouldReceive('canCreateAccessToken')
            ->with($user, $client)
            ->andReturn(true);

        // User has already consented
        $this->auth_service->shouldReceive('getUserAuthorizationResponse')
            ->andReturn(IAuthService::AuthorizationResponse_AllowOnce);
        $this->auth_service->shouldReceive('registerRPLogin')->once();
        $this->auth_service->shouldReceive('clearUserAuthorizationResponse')->once();

        $user->shouldReceive('findFirstConsentByClientAndScopes')
            ->andReturn(null);
        $this->user_consent_service->shouldReceive('addUserConsent')->once();

        $this->memento_service->shouldReceive('forget')->once();

        // The key assertion: user-lookup and JWT methods should NOT be called
        // because both hints are already processed.
        $this->auth_service->shouldNotReceive('getUserByUsername');
        $this->auth_service->shouldNotReceive('unwrapUserId');
        $this->auth_service->shouldNotReceive('reloadSession');

        $result = $this->grant_type->publicHandle($request);

        // Should get an OAuth2Response (successful authorization), not a redirect to login
        $this->assertInstanceOf(OAuth2Response::class, $result);
    }

    /**
     * Verify that the isProcessedParam / markParamAsProcessed mechanism
     * works correctly for id_token_hint through the memento round-trip.
     */
    public function testIdTokenHintProcessedParamPersistsThroughMemento(): void
    {
        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_LoginHint => 'user@example.com',
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => 'some.jwt.token',
        ]);

        // Mark login_hint as already processed
        $request->markParamAsProcessed(OAuth2Protocol::OAuth2Protocol_LoginHint);

        // id_token_hint is NOT yet processed
        $this->assertFalse(
            $request->isProcessedParam(OAuth2Protocol::OAuth2Protocol_IDTokenHint)
        );

        // Mark it as processed (simulating what the code does after first pass)
        $request->markParamAsProcessed(OAuth2Protocol::OAuth2Protocol_IDTokenHint);

        // Verify it IS now processed
        $this->assertTrue(
            $request->isProcessedParam(OAuth2Protocol::OAuth2Protocol_IDTokenHint)
        );

        // Verify it survives a memento round-trip
        $memento = $request->getMessage()->createMemento();
        $rebuilt_msg = OAuth2Message::buildFromMemento($memento);
        $rebuilt_auth = new OAuth2AuthorizationRequest($rebuilt_msg);
        $rebuilt_request = new OAuth2AuthenticationRequest($rebuilt_auth);

        $this->assertTrue(
            $rebuilt_request->isProcessedParam(OAuth2Protocol::OAuth2Protocol_IDTokenHint),
            'id_token_hint processed flag must survive memento serialization round-trip'
        );
        $this->assertTrue(
            $rebuilt_request->isProcessedParam(OAuth2Protocol::OAuth2Protocol_LoginHint),
            'login_hint processed flag must survive memento serialization round-trip'
        );
    }

    // -----------------------------------------------------------------------
    // Fix: reject an unsigned (alg=none) id_token_hint before trusting it,
    // and mark a failed hint as processed so it can't loop the user out of
    // a login they just completed.
    // -----------------------------------------------------------------------

    /**
     * Builds a compact-serialization "unsecured JWT" (RFC 7519 §6): a real,
     * parseable JWS-shaped token with alg=none and no signature segment.
     * BasicJWTFactory::build() turns this into an UnsecuredJWT, which is
     * neither IJWE nor IJWS - exactly the forgeable shape the fix rejects.
     */
    private function buildUnsignedIdTokenHint(array $payload): string
    {
        $encode = function (array $data): string {
            return rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
        };
        $header = ['alg' => 'none', 'typ' => 'JWT'];
        return $encode($header) . '.' . $encode($payload) . '.';
    }

    /**
     * An id_token_hint with alg=none carries no signature at all, so it must
     * never be trusted: not for reloadSession's fallback authentication, not
     * even to read who it claims to be. Anyone could forge one naming any
     * user_id. The fix rejects it (not IJWS) before sub/jti are ever read.
     */
    public function testProcessUserHintRejectsUnsignedAlgNoneIdTokenHint(): void
    {
        $forged_hint = $this->buildUnsignedIdTokenHint([
            'sub' => '999',
            'jti' => 'forged-jti-attacker-controlled',
            'iss' => 'https://idp.test',
            'aud' => 'test-client-id',
        ]);

        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => $forged_hint,
        ]);

        $this->setupValidClient();
        $this->setupSecurityContext();
        $this->allowCleanupCalls();

        $this->auth_service->shouldReceive('isUserLogged')->andReturn(false);
        $this->auth_service->shouldReceive('getUserAuthenticationResponse')
            ->andReturn(IAuthService::AuthenticationResponse_None);

        // The forged sub/jti must never reach account resolution or session
        // reload - the hint has to be rejected before either is read.
        $this->auth_service->shouldNotReceive('unwrapUserId');
        $this->auth_service->shouldNotReceive('getUserById');
        $this->auth_service->shouldNotReceive('reloadSession');

        $this->auth_service->shouldReceive('logout')->with(false)->once();
        $this->memento_service->shouldReceive('serialize')->once();

        $login_redirect = 'login-redirect-response';
        $this->auth_strategy->shouldReceive('doLogin')
            ->once()
            ->andReturn($login_redirect);

        $result = $this->grant_type->publicHandle($request);

        $this->assertEquals($login_redirect, $result);
    }

    /**
     * A hint that fails must be marked processed on this same pass. Before
     * this fix, the "processed" flag was only set after a *successful*
     * reloadSession(), so a stale/invalid hint kept getting re-attempted
     * every time the pending OAuth2 memento was resumed - including right
     * after a fresh, valid password login redirects back to /oauth2/auth -
     * logging the user back out in an infinite loop.
     */
    public function testFailedIdTokenHintIsMarkedProcessedToPreventLoginLoop(): void
    {
        $forged_hint = $this->buildUnsignedIdTokenHint([
            'sub' => '999',
            'jti' => 'forged-jti-attacker-controlled',
        ]);

        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => $forged_hint,
        ]);

        $this->assertFalse(
            $request->isProcessedParam(OAuth2Protocol::OAuth2Protocol_IDTokenHint)
        );

        $this->setupValidClient();
        $this->setupSecurityContext();
        $this->allowCleanupCalls();

        $this->auth_service->shouldReceive('isUserLogged')->andReturn(false);
        $this->auth_service->shouldReceive('getUserAuthenticationResponse')
            ->andReturn(IAuthService::AuthenticationResponse_None);

        $this->auth_service->shouldReceive('logout')->with(false)->once();
        $this->memento_service->shouldReceive('serialize')->once();
        $this->auth_strategy->shouldReceive('doLogin')->once()->andReturn('login-response');

        $this->grant_type->publicHandle($request);

        // The same $request instance handle() mutated: even though the hint
        // failed, it must be marked processed so a memento resume of this
        // exact request won't retry (and fail, and log out) again.
        $this->assertTrue(
            $request->isProcessedParam(OAuth2Protocol::OAuth2Protocol_IDTokenHint),
            'a failed id_token_hint must still be marked processed to avoid a login loop'
        );
    }

    // -----------------------------------------------------------------------
    // Fix: the sub-based fallback in reloadSession() is only unlocked by a hint
    // whose signature was verified with the IDP's own server key. A signature
    // that verifies with a client-controlled key (HS* client secret, a public
    // key the client registered, its jwks_uri) proves the *client* made it,
    // not the IDP, so it must keep the old jti-only semantics.
    // -----------------------------------------------------------------------

    /**
     * @param int|null $iat issued-at epoch (defaults to now)
     * @param int|null $auth_time optional auth_time claim, as the IDP adds it when max_age was requested
     */
    private function buildHintClaimSet(string $sub, string $jti, ?int $iat = null, ?int $auth_time = null): JWTClaimSet
    {
        $iat = $iat ?? time();
        $claim_set = new JWTClaimSet(
            new StringOrURI('https://idp.test'),
            new StringOrURI($sub),
            new StringOrURI('test-client-id'),
            new NumericDate($iat),
            new NumericDate($iat + 600),
            new JsonValue($jti)
        );
        if (!is_null($auth_time)) {
            $claim_set->addClaim(new JWTClaim(OAuth2Protocol::OAuth2Protocol_AuthTime, new JsonValue($auth_time)));
        }
        return $claim_set;
    }

    /**
     * Signs a real JWS with the library so the header round-trips exactly the
     * way JWS::verify() re-serializes it.
     */
    private function signHint(IJWK $jwk, string $alg, JWTClaimSet $claim_set): string
    {
        return JWSFactory::build(
            new JWS_ParamsSpecification($jwk, new StringOrURI($alg), $claim_set)
        )->toCompactSerialization();
    }

    /**
     * Common expectations for a hint that verifies but whose reloadSession()
     * fails: the request must end at the login page, never authenticated.
     */
    private function expectHintReloadFailureEndsAtLogin(): string
    {
        $this->auth_service->shouldReceive('isUserLogged')->andReturn(false);
        $this->auth_service->shouldReceive('getUserAuthenticationResponse')
            ->andReturn(IAuthService::AuthenticationResponse_None);
        $this->auth_service->shouldReceive('unwrapUserId')->with('999')->andReturn('999');
        $this->auth_service->shouldReceive('getUserById')->with('999')->andReturn(null);

        $this->auth_service->shouldReceive('logout')->with(false)->once();
        $this->memento_service->shouldReceive('serialize')->once();

        $login_redirect = 'login-redirect-response';
        $this->auth_strategy->shouldReceive('doLogin')->once()->andReturn($login_redirect);
        return $login_redirect;
    }

    /**
     * The client signs its id_tokens with HS512, i.e. with its own client
     * secret - the IDP and the client share that key, so a token minted by
     * the client verifies exactly like an IDP-issued one. Such a hint must
     * reach reloadSession() WITHOUT the sub-based fallback (a jti-only hint).
     */
    public function testClientKeyVerifiedIdTokenHintDoesNotUnlockSubFallback(): void
    {
        $secret = 'ITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhg';
        $alg    = JSONWebSignatureAndEncryptionAlgorithms::HS512;

        $client_jwk = OctetSequenceJWKFactory::build(new OctetSequenceJWKSpecification($secret, $alg));
        $client_jwk->setKeyUse(JSONWebKeyPublicKeyUseValues::Signature);

        $hint = $this->signHint($client_jwk, $alg, $this->buildHintClaimSet('999', 'jti-client-signed'));

        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => $hint,
        ]);

        $client = $this->setupValidClient();
        $client->shouldReceive('getIdTokenResponseInfo')
            ->andReturn(new JWTResponseInfo(DigitalSignatures_MACs_Registry::getInstance()->get($alg)));
        $client->shouldReceive('getClientType')->andReturn(IClient::ClientType_Confidential);
        $client->shouldReceive('getClientSecret')->andReturn($secret);

        $this->setupSecurityContext();
        $this->allowCleanupCalls();
        $login_redirect = $this->expectHintReloadFailureEndsAtLogin();

        // Key assertion: the signature was verified with the CLIENT's key, so
        // the sub-based fallback must not be offered to reloadSession().
        $this->auth_service->shouldReceive('reloadSession')
            ->once()
            ->withArgs(function (SessionReloadHint $hint) {
                return $hint->getJti() === 'jti-client-signed' && !$hint->allowsSubFallback();
            })
            ->andThrow(new ReloadSessionException('session not found!'));

        $result = $this->grant_type->publicHandle($request);

        $this->assertEquals($login_redirect, $result);
    }

    /**
     * Positive control: a hint verified with the IDP's own RS256 server key
     * (the client has no registered signing key and no jwks_uri, so the
     * client-key lookup throws RecipientKeyNotFoundException) keeps the
     * sub-based fallback - reloadSession() receives a hint carrying the resolved user_id.
     */
    public function testServerKeyVerifiedIdTokenHintKeepsSubFallback(): void
    {
        [$server_jwk, $alg] = $this->setupServerKeySignedClient();

        $iat  = time() - 30;
        $hint = $this->signHint($server_jwk, $alg, $this->buildHintClaimSet('999', 'jti-server-signed', $iat));

        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => $hint,
        ]);

        $this->setupSecurityContext();
        $this->allowCleanupCalls();
        $login_redirect = $this->expectHintReloadFailureEndsAtLogin();

        // Key assertion: the signature was verified with the SERVER key, so
        // the sub-based fallback is offered to reloadSession(), and with no
        // auth_time claim the hint's iat is the attested authentication time.
        $this->auth_service->shouldReceive('reloadSession')
            ->once()
            ->withArgs(function (SessionReloadHint $hint) use ($iat) {
                return $hint->getJti() === 'jti-server-signed'
                    && $hint->allowsSubFallback()
                    && $hint->getUserId() === 999
                    && $hint->getAuthTime() === $iat;
            })
            ->andThrow(new ReloadSessionException('user not found!'));

        $result = $this->grant_type->publicHandle($request);

        $this->assertEquals($login_redirect, $result);
    }

    /**
     * When the hint carries an explicit auth_time claim (the IDP adds it
     * whenever the original request asked for max_age), that value - not
     * iat, and never "now" - is what the fallback must register, so that
     * shouldForceReLogin() and the next id_token's auth_time stay truthful.
     */
    public function testServerKeyVerifiedIdTokenHintForwardsAuthTimeClaimOverIat(): void
    {
        [$server_jwk, $alg] = $this->setupServerKeySignedClient();

        $now       = time();
        $iat       = $now - 10;
        $auth_time = $now - 500;
        $hint = $this->signHint(
            $server_jwk,
            $alg,
            $this->buildHintClaimSet('999', 'jti-server-signed-auth-time', $iat, $auth_time)
        );

        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => $hint,
        ]);

        $this->setupSecurityContext();
        $this->allowCleanupCalls();
        $login_redirect = $this->expectHintReloadFailureEndsAtLogin();

        $this->auth_service->shouldReceive('reloadSession')
            ->once()
            ->withArgs(function (SessionReloadHint $hint) use ($auth_time) {
                return $hint->getJti() === 'jti-server-signed-auth-time'
                    && $hint->allowsSubFallback()
                    && $hint->getUserId() === 999
                    && $hint->getAuthTime() === $auth_time;
            })
            ->andThrow(new ReloadSessionException('user not found!'));

        $result = $this->grant_type->publicHandle($request);

        $this->assertEquals($login_redirect, $result);
    }

    /**
     * An RS256 client with no registered signing key and no jwks_uri, so the
     * client-key lookup throws RecipientKeyNotFoundException and
     * InteractiveGrantType falls back to the IDP's server signing key.
     *
     * @return array{0: IJWK, 1: string} the server JWK to sign hints with, and the alg
     */
    private function setupServerKeySignedClient(): array
    {
        $alg = JSONWebSignatureAndEncryptionAlgorithms::RS256;

        $client = $this->setupValidClient();
        $client->shouldReceive('getIdTokenResponseInfo')
            ->andReturn(new JWTResponseInfo(DigitalSignatures_MACs_Registry::getInstance()->get($alg)));
        // No client-controlled signing key anywhere -> RecipientKeyNotFoundException
        // -> InteractiveGrantType falls back to the server signing key.
        $client->shouldReceive('getCurrentPublicKeyByUse')
            ->with(JSONWebKeyPublicKeyUseValues::Signature, $alg)
            ->andReturn(null);
        $this->jwk_set_reader_service->shouldReceive('read')->with($client)->andReturn(null);

        return [$this->setupServerSigningKey(), $alg];
    }

    /**
     * An active RS256 signing key of this IDP. With a kid, ServerSigningKeyFinder finds it by that kid;
     * without one (a hint whose header has no kid), as the active signing key for RS256.
     */
    private function setupServerSigningKey(?string $kid = 'server-sig-key'): IJWK
    {
        $alg = JSONWebSignatureAndEncryptionAlgorithms::RS256;

        $key_pair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key_pair, $pem);

        $server_jwk = RSAJWKFactory::build(
            new RSAJWKPEMPrivateKeySpecification($pem, RSAJWKPEMPrivateKeySpecification::WithoutPassword, $alg)
        );
        $server_jwk->setKeyUse(JSONWebKeyPublicKeyUseValues::Signature);
        if (!is_null($kid))
            $server_jwk->setId($kid);

        $this->setupTransactionService();

        $server_key_alg = Mockery::mock();
        $server_key_alg->shouldReceive('getName')->andReturn($alg);
        $server_key = Mockery::mock(ServerPrivateKey::class);
        $server_key->shouldReceive('isActive')->andReturn(true);
        $server_key->shouldReceive('getAlg')->andReturn($server_key_alg);
        $server_key->shouldReceive('toJWK')->andReturn($server_jwk);
        $server_key->shouldReceive('markAsUsed')->andReturnNull();
        if (!is_null($kid)) {
            $this->server_private_key_repository->shouldReceive('getByKeyIdentifier')
                ->with($kid)
                ->andReturn($server_key);
        } else {
            $this->server_private_key_repository->shouldReceive('getActiveByCriteria')
                ->with(JSONWebKeyTypes::RSA, JSONWebKeyPublicKeyUseValues::Signature, $alg)
                ->andReturn($server_key);
        }

        return $server_jwk;
    }

    /**
     * ServerSigningKeyFinder resolves ITransactionService through the App facade.
     */
    private function setupTransactionService(): void
    {
        $app = Facade::getFacadeApplication();
        $app->instance('app', $app);
        $tx_service = Mockery::mock(ITransactionService::class);
        $tx_service->shouldReceive('transaction')->andReturnUsing(function (callable $callback) {
            return $callback();
        });
        $app->instance(ITransactionService::class, $tx_service);
    }

    // -----------------------------------------------------------------------
    // Which key verifies the hint (PR #159). The client's key is tried only for
    // the algorithm the client is registered with. Any other algorithm, or a
    // client registered with none, goes to this IDP's signing keys, and an HS*
    // hint is refused there, because only the client secret can have signed it.
    // -----------------------------------------------------------------------

    /**
     * A client that never set id_token_signed_response_alg (DB default 'none', so
     * getSigningAlgorithm() is null) gets a hint this IDP signed for another client.
     * That null used to reach ClientSigningKeyFinder::find(), which does not take
     * one: a TypeError, so /oauth2/auth answered 500.
     */
    public function testServerSignedHintForAClientWithoutSigningAlgorithmIsVerifiedWithTheServerKey(): void
    {
        $client = $this->setupValidClient();
        $client->shouldReceive('getIdTokenResponseInfo')->andReturn(new JWTResponseInfo(null));
        $client->shouldNotReceive('getCurrentPublicKeyByUse');
        $this->jwk_set_reader_service->shouldNotReceive('read');

        $server_jwk = $this->setupServerSigningKey();
        $hint = $this->signHint(
            $server_jwk,
            JSONWebSignatureAndEncryptionAlgorithms::RS256,
            $this->buildHintClaimSet('999', 'jti-client-without-alg')
        );

        $this->setupSecurityContext();
        $this->allowCleanupCalls();
        $login_redirect = $this->expectHintReloadFailureEndsAtLogin();

        $this->auth_service->shouldReceive('reloadSession')
            ->once()
            ->withArgs(function (SessionReloadHint $hint) {
                return $hint->getJti() === 'jti-client-without-alg' && $hint->allowsSubFallback();
            })
            ->andThrow(new ReloadSessionException('user not found!'));

        $result = $this->grant_type->publicHandle($this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => $hint,
        ]));

        $this->assertEquals($login_redirect, $result);
    }

    /**
     * The client signs its own id_tokens with HS512 (its secret) and gets an RS256 hint
     * this IDP signed for another client. The client secret must not be tried for an
     * RS256 signature: the server key verifies it, and the sub-based fallback applies.
     */
    public function testServerSignedHintWithAnotherAlgorithmThanTheClientIsVerifiedWithTheServerKey(): void
    {
        $this->setupClientSecretSignedClient();

        $server_jwk = $this->setupServerSigningKey();
        $hint = $this->signHint(
            $server_jwk,
            JSONWebSignatureAndEncryptionAlgorithms::RS256,
            $this->buildHintClaimSet('999', 'jti-cross-alg')
        );

        $this->setupSecurityContext();
        $this->allowCleanupCalls();
        $login_redirect = $this->expectHintReloadFailureEndsAtLogin();

        $this->auth_service->shouldReceive('reloadSession')
            ->once()
            ->withArgs(function (SessionReloadHint $hint) {
                return $hint->getJti() === 'jti-cross-alg' && $hint->allowsSubFallback();
            })
            ->andThrow(new ReloadSessionException('user not found!'));

        $result = $this->grant_type->publicHandle($this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => $hint,
        ]));

        $this->assertEquals($login_redirect, $result);
    }

    /**
     * A hint signed by this IDP without a kid in its header is verified with the
     * active RS256 signing key, instead of failing on the missing kid.
     */
    public function testServerSignedHintWithoutKidIsVerifiedWithTheActiveServerKey(): void
    {
        $client = $this->setupValidClient();
        $client->shouldReceive('getIdTokenResponseInfo')->andReturn(new JWTResponseInfo(null));

        $server_jwk = $this->setupServerSigningKey(null);
        $hint = $this->signHint(
            $server_jwk,
            JSONWebSignatureAndEncryptionAlgorithms::RS256,
            $this->buildHintClaimSet('999', 'jti-without-kid')
        );

        $this->setupSecurityContext();
        $this->allowCleanupCalls();
        $login_redirect = $this->expectHintReloadFailureEndsAtLogin();

        $this->auth_service->shouldReceive('reloadSession')
            ->once()
            ->withArgs(function (SessionReloadHint $hint) {
                return $hint->getJti() === 'jti-without-kid' && $hint->allowsSubFallback();
            })
            ->andThrow(new ReloadSessionException('user not found!'));

        $result = $this->grant_type->publicHandle($this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => $hint,
        ]));

        $this->assertEquals($login_redirect, $result);
    }

    public static function clientsNotRegisteredForHS256(): array
    {
        return [
            'no signing algorithm' => [null],
            'RS256' => [JSONWebSignatureAndEncryptionAlgorithms::RS256],
        ];
    }

    /**
     * A confidential client registered with no signing algorithm, or with RS256, signs a hint
     * with its own secret (HS256) and puts any sub in it. Only the client secret can have
     * signed it, so it is not an IDP-issued hint: it is refused before reloadSession(), and
     * never reaches the sub-based fallback (the bypass closed in PR #158).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('clientsNotRegisteredForHS256')]
    public function testHintSignedWithTheClientSecretIsRefusedWhenTheClientIsNotRegisteredForThatAlgorithm(?string $client_alg): void
    {
        $secret = 'ITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhg';
        $alg    = JSONWebSignatureAndEncryptionAlgorithms::HS256;

        $client = $this->setupValidClient();
        $client->shouldReceive('getIdTokenResponseInfo')->andReturn(new JWTResponseInfo(
            is_null($client_alg) ? null : DigitalSignatures_MACs_Registry::getInstance()->get($client_alg)
        ));
        $client->shouldReceive('getClientType')->andReturn(IClient::ClientType_Confidential);
        $client->shouldReceive('getClientSecret')->andReturn($secret);
        $client->shouldReceive('getCurrentPublicKeyByUse')->andReturn(null);
        $this->jwk_set_reader_service->shouldReceive('read')->andReturn(null);
        // ServerSigningKeyFinder can run, so the refusal comes from the HS* check and not
        // from a lookup that could not start: given an HS* algorithm the finder would build
        // the key from this client secret, and the hint would verify.
        $this->setupTransactionService();

        $jwk = OctetSequenceJWKFactory::build(new OctetSequenceJWKSpecification($secret, $alg));
        $jwk->setKeyUse(JSONWebKeyPublicKeyUseValues::Signature)->setId('shared_secret');
        $hint = $this->signHint($jwk, $alg, $this->buildHintClaimSet('999', 'jti-client-secret-forged'));

        $this->setupSecurityContext();
        $this->allowCleanupCalls();
        $login_redirect = $this->expectHintRejectedBeforeReload();

        $result = $this->grant_type->publicHandle($this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => $hint,
        ]));

        $this->assertEquals($login_redirect, $result);
    }

    // -----------------------------------------------------------------------
    // Claim validation on a verified hint (CodeRabbit threads on PR #158):
    // exp must be strictly in the future, and a missing sub must be rejected
    // as an InvalidLoginHint instead of dereferencing null.
    // -----------------------------------------------------------------------

    /**
     * A confidential client whose id_tokens are HS512-signed with its own
     * secret, plus the matching JWK to sign test hints with.
     *
     * @return array{0: IJWK, 1: string}
     */
    private function setupClientSecretSignedClient(): array
    {
        $secret = 'ITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhgITc/6Y5N7kOtGKhg';
        $alg    = JSONWebSignatureAndEncryptionAlgorithms::HS512;

        $client = $this->setupValidClient();
        $client->shouldReceive('getIdTokenResponseInfo')
            ->andReturn(new JWTResponseInfo(DigitalSignatures_MACs_Registry::getInstance()->get($alg)));
        $client->shouldReceive('getClientType')->andReturn(IClient::ClientType_Confidential);
        $client->shouldReceive('getClientSecret')->andReturn($secret);

        $jwk = OctetSequenceJWKFactory::build(new OctetSequenceJWKSpecification($secret, $alg));
        $jwk->setKeyUse(JSONWebKeyPublicKeyUseValues::Signature);

        return [$jwk, $alg];
    }

    /**
     * Common expectations for a verified hint that must be rejected during
     * claim validation: reloadSession() is never reached and the request
     * ends at the login page.
     */
    private function expectHintRejectedBeforeReload(): string
    {
        $this->auth_service->shouldReceive('isUserLogged')->andReturn(false);
        $this->auth_service->shouldReceive('getUserAuthenticationResponse')
            ->andReturn(IAuthService::AuthenticationResponse_None);

        $this->auth_service->shouldNotReceive('unwrapUserId');
        $this->auth_service->shouldNotReceive('getUserById');
        $this->auth_service->shouldNotReceive('reloadSession');

        $this->auth_service->shouldReceive('logout')->with(false)->once();
        $this->memento_service->shouldReceive('serialize')->once();

        $login_redirect = 'login-redirect-response';
        $this->auth_strategy->shouldReceive('doLogin')->once()->andReturn($login_redirect);
        return $login_redirect;
    }

    /**
     * RFC 7519 §4.1.4: the current time MUST be strictly before exp. A hint
     * whose exp equals the current second is already expired.
     *
     * NumericDate::now() is wall-clock time, so this test builds the hint
     * with exp = time() right before handling it; the whole handle() call
     * runs well within one second.
     */
    public function testProcessUserHintRejectsIdTokenHintWhoseExpEqualsNow(): void
    {
        [$jwk, $alg] = $this->setupClientSecretSignedClient();

        $now = time();
        $claim_set = new JWTClaimSet(
            new StringOrURI('https://idp.test'),
            new StringOrURI('999'),
            new StringOrURI('test-client-id'),
            new NumericDate($now - 60),
            new NumericDate($now),
            new JsonValue('jti-exp-boundary')
        );
        $hint = $this->signHint($jwk, $alg, $claim_set);

        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => $hint,
        ]);

        $this->setupSecurityContext();
        $this->allowCleanupCalls();
        $login_redirect = $this->expectHintRejectedBeforeReload();

        $result = $this->grant_type->publicHandle($request);

        $this->assertEquals($login_redirect, $result);
    }

    /**
     * A verified hint without a sub claim must be rejected as an
     * InvalidLoginHint (ending at the login page like any other bad hint),
     * not blow up dereferencing null - that raises an Error, which the
     * Exception-only catch in mustAuthenticateUser() does not handle.
     */
    public function testProcessUserHintRejectsIdTokenHintWithoutSub(): void
    {
        [$jwk, $alg] = $this->setupClientSecretSignedClient();

        $now = time();
        $claim_set = new JWTClaimSet(
            new StringOrURI('https://idp.test'),
            null,
            new StringOrURI('test-client-id'),
            new NumericDate($now),
            new NumericDate($now + 600),
            new JsonValue('jti-no-sub')
        );
        $hint = $this->signHint($jwk, $alg, $claim_set);

        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => $hint,
        ]);

        $this->setupSecurityContext();
        $this->allowCleanupCalls();
        $login_redirect = $this->expectHintRejectedBeforeReload();

        $result = $this->grant_type->publicHandle($request);

        $this->assertEquals($login_redirect, $result);
    }

    // -----------------------------------------------------------------------
    // Normal flow: consent accepted -> successful authorization
    // -----------------------------------------------------------------------

    /**
     * When the user has already consented (AllowOnce), handle() should
     * build a successful response and clear the memento.
     */
    public function testHandleReturnsResponseWhenUserConsented(): void
    {
        $request = $this->buildOIDCRequest();

        $client = $this->setupValidClient();
        $user = $this->setupLoggedInUser();
        $this->setupSecurityContext();

        $this->token_service->shouldReceive('canCreateAccessToken')
            ->with($user, $client)
            ->andReturn(true);

        $this->auth_service->shouldReceive('getUserAuthorizationResponse')
            ->andReturn(IAuthService::AuthorizationResponse_AllowOnce);
        $this->auth_service->shouldReceive('registerRPLogin')->once();
        $this->auth_service->shouldReceive('clearUserAuthorizationResponse')->once();

        $user->shouldReceive('findFirstConsentByClientAndScopes')
            ->andReturn(null);
        $this->user_consent_service->shouldReceive('addUserConsent')->once();

        $this->memento_service->shouldReceive('forget')->once();

        $result = $this->grant_type->publicHandle($request);

        $this->assertInstanceOf(OAuth2Response::class, $result);
    }

    /**
     * When the user is not logged in and no hints are provided,
     * handle() should redirect to the login page.
     */
    public function testHandleRedirectsToLoginWhenUserNotAuthenticated(): void
    {
        $request = $this->buildOIDCRequest();

        $client = $this->setupValidClient();
        $this->setupSecurityContext();
        $this->allowCleanupCalls();

        // User is NOT logged in
        $this->auth_service->shouldReceive('isUserLogged')->andReturn(false);
        $this->auth_service->shouldReceive('getUserAuthenticationResponse')
            ->andReturn(IAuthService::AuthenticationResponse_None);

        $this->memento_service->shouldReceive('serialize')->once();

        $login_redirect = 'login-redirect';
        $this->auth_strategy->shouldReceive('doLogin')
            ->once()
            ->andReturn($login_redirect);

        $result = $this->grant_type->publicHandle($request);

        $this->assertEquals($login_redirect, $result);
    }

    /**
     * When prompt=consent and user has no prior consent, handle()
     * should redirect to the consent page.
     */
    public function testHandleRedirectsToConsentWhenPromptConsentSet(): void
    {
        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_Prompt => OAuth2Protocol::OAuth2Protocol_Prompt_Consent,
        ]);

        $client = $this->setupValidClient();
        $user = $this->setupLoggedInUser();
        $this->setupSecurityContext();
        $this->allowCleanupCalls();

        $this->token_service->shouldReceive('canCreateAccessToken')
            ->with($user, $client)
            ->andReturn(true);

        $this->auth_service->shouldReceive('getUserAuthorizationResponse')
            ->andReturn(IAuthService::AuthorizationResponse_None);

        $user->shouldReceive('findFirstConsentByClientAndScopes')
            ->andReturn(null);

        $this->memento_service->shouldReceive('serialize')->once();

        $consent_redirect = 'consent-redirect';
        $this->auth_strategy->shouldReceive('doConsent')
            ->once()
            ->andReturn($consent_redirect);

        $result = $this->grant_type->publicHandle($request);

        $this->assertEquals($consent_redirect, $result);
    }

    // -----------------------------------------------------------------------
    // prompt=select_account: end the current session once so the login page
    // can offer the account chooser, then resume the same request.
    // -----------------------------------------------------------------------

    public function testPromptSelectAccountLogsOutTheCurrentUserAndRedirectsToLogin(): void
    {
        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_Prompt => OAuth2Protocol::OAuth2Protocol_Prompt_SelectAccount,
        ]);

        $this->setupValidClient();
        $this->setupLoggedInUser();
        $this->setupSecurityContext();
        $this->allowCleanupCalls();

        // logout(false): keep the security context (requested user, auth_time) of this request
        $this->auth_service->shouldReceive('logout')->with(false)->once();

        $serialized = null;
        $this->memento_service->shouldReceive('serialize')->once()
            ->andReturnUsing(function ($memento) use (&$serialized) { $serialized = $memento; });

        $this->auth_strategy->shouldReceive('doLogin')->once()->andReturn('login-redirect');

        $result = $this->grant_type->publicHandle($request);

        $this->assertSame('login-redirect', $result);

        // the resumed request (rebuilt from the memento) must not prompt again
        $rebuilt = new OAuth2AuthenticationRequest(
            new OAuth2AuthorizationRequest(OAuth2Message::buildFromMemento($serialized))
        );
        $this->assertTrue(
            $rebuilt->isProcessedParam(OAuth2Protocol::OAuth2Protocol_Prompt_SelectAccount),
            'select_account must be marked processed in the memento the login resumes from'
        );
    }

    public function testPromptSelectAccountDoesNotLogOutAgainOnceProcessed(): void
    {
        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_Prompt => OAuth2Protocol::OAuth2Protocol_Prompt_SelectAccount,
        ]);
        // second pass: the user already picked an account and signed in
        $request->markParamAsProcessed(OAuth2Protocol::OAuth2Protocol_Prompt_SelectAccount);

        $client = $this->setupValidClient();
        $user = $this->setupLoggedInUser();
        $this->setupSecurityContext();

        $this->auth_service->shouldNotReceive('logout');

        $this->token_service->shouldReceive('canCreateAccessToken')->with($user, $client)->andReturn(true);
        $this->auth_service->shouldReceive('getUserAuthorizationResponse')
            ->andReturn(IAuthService::AuthorizationResponse_AllowOnce);
        $this->auth_service->shouldReceive('registerRPLogin')->once();
        $this->auth_service->shouldReceive('clearUserAuthorizationResponse')->once();
        $user->shouldReceive('findFirstConsentByClientAndScopes')->andReturn(null);
        $this->user_consent_service->shouldReceive('addUserConsent')->once();
        $this->memento_service->shouldReceive('forget')->once();

        $result = $this->grant_type->publicHandle($request);

        $this->assertInstanceOf(OAuth2Response::class, $result);
    }

    public function testPromptLoginAndSelectAccountLogOutOnceAndAreBothProcessed(): void
    {
        // prompt=login select_account: marking only login would make the resumed
        // request log the user out a second time for select_account
        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_Prompt => OAuth2Protocol::OAuth2Protocol_Prompt_Login . ' ' . OAuth2Protocol::OAuth2Protocol_Prompt_SelectAccount,
        ]);

        $this->setupValidClient();
        $this->setupLoggedInUser();
        $this->setupSecurityContext();
        $this->allowCleanupCalls();

        $this->auth_service->shouldReceive('logout')->with(false)->once();

        $serialized = null;
        $this->memento_service->shouldReceive('serialize')->once()
            ->andReturnUsing(function ($memento) use (&$serialized) { $serialized = $memento; });

        $this->auth_strategy->shouldReceive('doLogin')->once()->andReturn('login-redirect');

        $this->assertSame('login-redirect', $this->grant_type->publicHandle($request));

        $rebuilt = new OAuth2AuthenticationRequest(
            new OAuth2AuthorizationRequest(OAuth2Message::buildFromMemento($serialized))
        );
        $this->assertTrue($rebuilt->isProcessedParam(OAuth2Protocol::OAuth2Protocol_Prompt_Login));
        $this->assertTrue(
            $rebuilt->isProcessedParam(OAuth2Protocol::OAuth2Protocol_Prompt_SelectAccount),
            'both prompts must be processed in the memento the login resumes from'
        );
    }

    /**
     * Expect one prompt=select_account pass up to the login redirect, and return the
     * security context as it is saved for the login to read.
     */
    private function runSelectAccountPass(OAuth2AuthenticationRequest $request, SecurityContext $security_context): ?SecurityContext
    {
        $saved = null;
        $this->security_context_service->shouldReceive('get')->andReturn($security_context);
        $this->security_context_service->shouldReceive('save')
            ->andReturnUsing(function (SecurityContext $ctx) use (&$saved) { $saved = $ctx; });
        $this->allowCleanupCalls();
        $this->auth_service->shouldReceive('logout')->with(false)->once();
        $this->memento_service->shouldReceive('serialize')->once();
        $this->auth_strategy->shouldReceive('doLogin')->once()->andReturn('login-redirect');

        $this->assertSame('login-redirect', $this->grant_type->publicHandle($request));
        return $saved;
    }

    public function testPromptSelectAccountDropsTheRequestedUserLeftByAnEarlierHintedRequest(): void
    {
        // an earlier login_hint / id_token_hint request left its user in the session; this
        // request names no one, so that user must not pin the login after the logout
        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_Prompt => OAuth2Protocol::OAuth2Protocol_Prompt_SelectAccount,
        ]);
        $this->setupValidClient();
        $this->setupLoggedInUser();

        $saved = $this->runSelectAccountPass(
            $request,
            (new SecurityContext())->setRequestedUserId(7)->setAuthTimeRequired(true)
        );

        $this->assertNotNull($saved, 'the cleared security context must be saved for the login to read');
        $this->assertNull($saved->getRequestedUserId(), 'a stale requested user would skip the chooser and refuse any other account');
        $this->assertTrue($saved->isAuthTimeRequired(), 'only the requested user is dropped');
    }

    public function testPromptSelectAccountKeepsTheUserThisRequestNames(): void
    {
        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_Prompt    => OAuth2Protocol::OAuth2Protocol_Prompt_SelectAccount,
            OAuth2Protocol::OAuth2Protocol_LoginHint => 'pinned@test.com',
        ]);
        $this->setupValidClient();
        $user = $this->setupLoggedInUser();
        $this->auth_service->shouldReceive('getUserByUsername')->with('pinned@test.com')->andReturn($user);

        $saved = $this->runSelectAccountPass($request, new SecurityContext());

        $this->assertNotNull($saved);
        $this->assertSame(42, $saved->getRequestedUserId(), 'a pinned request keeps its user: the chooser is skipped for it');
    }

    public static function promptsSatisfiedByASignInProvider(): array
    {
        return [
            'login'                => [[OAuth2Protocol::OAuth2Protocol_Prompt_Login]],
            'select_account'       => [[OAuth2Protocol::OAuth2Protocol_Prompt_SelectAccount]],
            'login select_account' => [[OAuth2Protocol::OAuth2Protocol_Prompt_Login, OAuth2Protocol::OAuth2Protocol_Prompt_SelectAccount]],
        ];
    }

    /**
     * @dataProvider promptsSatisfiedByASignInProvider
     */
    public function testAFailedUserHintStillMarksThePromptsItsLogoutSatisfies(array $prompts): void
    {
        // the hint-error recovery logs the user out too: a prompt left unmarked there
        // would log them out again once the resumed request reaches the prompt checks
        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_Prompt      => implode(' ', $prompts),
            OAuth2Protocol::OAuth2Protocol_IDTokenHint => $this->buildUnsignedIdTokenHint(['sub' => '42', 'jti' => 'expired-or-forged']),
        ]);

        $this->setupValidClient();
        $this->setupLoggedInUser();
        $this->setupSecurityContext();
        $this->allowCleanupCalls();

        $this->auth_service->shouldReceive('logout')->with(false)->once();
        $serialized = null;
        $this->memento_service->shouldReceive('serialize')->once()
            ->andReturnUsing(function ($memento) use (&$serialized) { $serialized = $memento; });
        $this->auth_strategy->shouldReceive('doLogin')->once()->andReturn('login-redirect');

        $this->assertSame('login-redirect', $this->grant_type->publicHandle($request));

        $rebuilt = new OAuth2AuthenticationRequest(
            new OAuth2AuthorizationRequest(OAuth2Message::buildFromMemento($serialized))
        );
        $this->assertTrue($rebuilt->isProcessedParam(OAuth2Protocol::OAuth2Protocol_IDTokenHint));
        foreach ($prompts as $prompt) {
            $this->assertTrue(
                $rebuilt->isProcessedParam($prompt),
                "prompt=$prompt must be processed in the memento the login resumes from"
            );
        }
    }

    public function testPromptSelectAccountCombinedWithNoneIsRejectedAsInvalid(): void
    {
        $request = $this->buildOIDCRequest([
            OAuth2Protocol::OAuth2Protocol_Prompt => OAuth2Protocol::OAuth2Protocol_Prompt_None . ' ' . OAuth2Protocol::OAuth2Protocol_Prompt_SelectAccount,
        ]);

        $this->assertFalse($request->isValid());
        $this->assertSame('not valid prompt', $request->getLastValidationError());
    }
}
