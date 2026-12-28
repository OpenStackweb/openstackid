<?php namespace Services\OAuth2;
/**
 * Copyright 2016 OpenStack Foundation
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

use App\Http\Utils\IUserIPHelperProvider;
use App\Jobs\AddUserAction;
use App\libs\Auth\Models\IGroupSlugs;
use App\libs\OAuth2\Repositories\IOAuth2OTPRepository;
use App\Models\OAuth2\Factories\OTPFactory;
use App\Services\AbstractService;
use App\Services\Auth\IUserService;
use App\Strategies\OTP\OTPChannelStrategyFactory;
use App\Strategies\OTP\OTPTypeBuilderStrategyFactory;
use Auth\Exceptions\AuthenticationException;
use Auth\Repositories\IUserRepository;
use Auth\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use jwa\cryptographic_algorithms\HashFunctionAlgorithm;
use jwt\IBasicJWT;
use jwt\impl\JWTClaimSet;
use jwt\JWTClaim;
use models\exceptions\EntityNotFoundException;
use models\exceptions\ValidationException;
use Models\OAuth2\Client;
use Models\OAuth2\OAuth2OTP;
use OAuth2\Exceptions\InvalidOTPException;
use OAuth2\Models\AccessToken;
use Models\OAuth2\AccessToken as AccessTokenDB;
use Models\OAuth2\RefreshToken as RefreshTokenDB;
use OAuth2\AssertsActiveOwner;
use OAuth2\Builders\IdTokenBuilder;
use OAuth2\Exceptions\AbsentClientException;
use OAuth2\Exceptions\AccessDeniedException;
use OAuth2\Exceptions\AbsentCurrentUserException;
use OAuth2\Exceptions\ExpiredAccessTokenException;
use OAuth2\Exceptions\InvalidAccessTokenException;
use OAuth2\Exceptions\InvalidAuthorizationCodeException;
use OAuth2\Exceptions\InvalidClientCredentials;
use OAuth2\Exceptions\InvalidGrantTypeException;
use OAuth2\Exceptions\ReplayAttackAuthCodeException;
use OAuth2\Exceptions\ReplayAttackException;
use OAuth2\Exceptions\ReplayAttackRefreshTokenException;
use OAuth2\Exceptions\RevokedAccessTokenException;
use OAuth2\Exceptions\RevokedRefreshTokenException;
use OAuth2\Models\AuthorizationCode;
use OAuth2\Models\IClient;
use OAuth2\Models\RefreshToken;
use OAuth2\Repositories\IAccessTokenRepository;
use OAuth2\Repositories\IClientRepository;
use OAuth2\Repositories\IRefreshTokenRepository;
use OAuth2\Repositories\IResourceServerRepository;
use OAuth2\Requests\OAuth2AuthenticationRequest;
use OAuth2\Requests\OAuth2AuthorizationRequest;
use OAuth2\Requests\OAuth2PasswordlessAuthenticationRequest;
use OAuth2\Services\IApiScopeService;
use OAuth2\Services\ITokenService;
use OAuth2\OAuth2Protocol;
use OAuth2\Repositories\IServerPrivateKeyRepository;
use OAuth2\Services\IClientJWKSetReader;
use OAuth2\Services\IClientService;
use OAuth2\Services\IPrincipalService;
use OAuth2\Services\ISecurityContextService;
use OAuth2\Services\IUserConsentService;
use Services\OAuth2\ResourceServer\UserService;
use utils\Base64UrlRepresentation;
use utils\ByteUtil;
use libs\utils\ITransactionService;
use Utils\Exceptions\ConfigurationException;
use Utils\Exceptions\UnacquiredLockException;
use Utils\IPHelper;
use utils\json_types\JsonValue;
use utils\json_types\NumericDate;
use utils\json_types\StringOrURI;
use Utils\Model\AbstractIdentifier;
use Utils\Services\IAuthService;
use Utils\Services\ICacheService;
use Utils\Services\IdentifierGenerator;
use Utils\Services\ILockManagerService;
use Utils\Services\IServerConfigurationService;
use Laminas\Crypt\Hash;
use Closure;
use Exception;

/**
 * Class TokenService
 * Provides all Tokens related operations (create, get and revoke)
 * @package Services\OAuth2
 */
final class TokenService extends AbstractService implements ITokenService
{
    use AssertsActiveOwner;

    const ClientAccessTokenPrefixList = '.atokens';
    const ClientAuthCodePrefixList = '.acodes';

    const ClientAuthCodeQty = '.acodes.qty';
    const ClientAuthCodeQtyLifetime = 86400;

    const ClientAccessTokensQty = '.atokens.qty';
    const ClientAccessTokensQtyLifetime = 86400;

    /**
     * floor (seconds) for the jittered lifetime of access tokens issued on refresh.
     * Kept well above the 60s skew the js clients (openstack-uicore-foundation) subtract from
     * expires_in before refreshing: a lifetime at or near that skew would make them refresh on
     * every request.
     */
    const MinRefreshedAccessTokenLifetime = 300;

    /**
     * floor (seconds) for the lifetime of the mark of a revoked access token, whatever is configured (the server
     * config form asks for 600 at least, but the server accepts any integer). Besides telling "revoked" from
     * "unknown" once the row is gone, the mark is what refuses the cache entry of a reader that read the row before
     * the revocation committed (see storeAccessTokenDBOnCache): it must outlive that read, which lasts a fraction
     * of a request. A token with a longer remaining lifetime gets a longer mark (see markAccessTokenDBAsRevoked).
     */
    const MinAccessTokenRevokedMarkLifetime = 600;

    const ClientRefreshTokensQty = '.rtokens.qty';
    const ClientRefreshTokensQtyLifetime = 86400;

    //services

    /**
     * @var IClientService
     */
    private $client_service;
    /**
     * @var IUserService
     */
    private $user_service;
    /**
     * @var ILockManagerService
     */
    private $lock_manager_service;
    /**
     * @var IServerConfigurationService
     */
    private $configuration_service;
    /**
     * @var ICacheService
     */
    private $cache_service;
    /**
     * @var IAuthService
     */
    private $auth_service;
    /**
     * @var IUserConsentService
     */
    private $user_consent_service;
    /**
     * @var IdentifierGenerator
     */
    private $identifier_generator;

    /**
     * @var IServerPrivateKeyRepository
     */
    private $server_private_key_repository;

    /**
     * @var IClientJWKSetReader
     */
    private $jwk_set_reader_service;

    /**
     * @var ISecurityContextService
     */
    private $security_context_service;

    /**
     * @var IPrincipalService
     */
    private $principal_service;

    /**
     * @var IdTokenBuilder
     */
    private $id_token_builder;

    /**
     * @var IClientRepository
     */
    private $client_repository;

    /**
     * @var IAccessTokenRepository
     */
    private $access_token_repository;

    /**
     * @var IRefreshTokenRepository
     */
    private $refresh_token_repository;

    /**
     * @var IResourceServerRepository
     */
    private $resource_server_repository;
    /**
     * @var IApiScopeService
     */
    private $scope_service;

    /**
     * @var IUserIPHelperProvider
     */
    private $ip_helper;

    /**
     * @var IOAuth2OTPRepository
     */
    private $otp_repository;

    /**
     * access tokens the issuance running now stored on the cache, as [hashed value, client id]; null when no
     * issuance is running. See issueInTransaction.
     * @var array|null
     */
    private $cached_by_issuance = null;

    /**
     * @var IUserRepository
     */
    private $user_repository;

    /**
     * TokenService constructor.
     * @param IClientService $client_service
     * @param ILockManagerService $lock_manager_service
     * @param IServerConfigurationService $configuration_service
     * @param ICacheService $cache_service
     * @param IAuthService $auth_service
     * @param IUserConsentService $user_consent_service
     * @param IdentifierGenerator $identifier_generator
     * @param IServerPrivateKeyRepository $server_private_key_repository
     * @param IClientJWKSetReader $jwk_set_reader_service
     * @param ISecurityContextService $security_context_service
     * @param IPrincipalService $principal_service
     * @param IdTokenBuilder $id_token_builder
     * @param IClientRepository $client_repository
     * @param IAccessTokenRepository $access_token_repository
     * @param IRefreshTokenRepository $refresh_token_repository
     * @param IResourceServerRepository $resource_server_repository
     * @param IUserIPHelperProvider $ip_helper
     * @param IApiScopeService $scope_service
     * @param IUserService $user_service
     * @param ITransactionService $tx_service
     * @param IUserRepository $user_repository
     */
    public function __construct
    (
        IClientService              $client_service,
        ILockManagerService         $lock_manager_service,
        IServerConfigurationService $configuration_service,
        ICacheService               $cache_service,
        IAuthService                $auth_service,
        IUserConsentService         $user_consent_service,
        IdentifierGenerator         $identifier_generator,
        IServerPrivateKeyRepository $server_private_key_repository,
        IClientJWKSetReader         $jwk_set_reader_service,
        ISecurityContextService     $security_context_service,
        IPrincipalService           $principal_service,
        IdTokenBuilder              $id_token_builder,
        IClientRepository           $client_repository,
        IAccessTokenRepository      $access_token_repository,
        IRefreshTokenRepository     $refresh_token_repository,
        IResourceServerRepository   $resource_server_repository,
        IOAuth2OTPRepository        $otp_repository,
        IUserIPHelperProvider       $ip_helper,
        IApiScopeService            $scope_service,
        IUserService                $user_service,
        ITransactionService         $tx_service,
        IUserRepository             $user_repository
    )
    {
        parent::__construct($tx_service);

        $this->client_service = $client_service;
        $this->lock_manager_service = $lock_manager_service;
        $this->configuration_service = $configuration_service;
        $this->cache_service = $cache_service;
        $this->auth_service = $auth_service;
        $this->user_consent_service = $user_consent_service;
        $this->identifier_generator = $identifier_generator;
        $this->server_private_key_repository = $server_private_key_repository;
        $this->jwk_set_reader_service = $jwk_set_reader_service;
        $this->security_context_service = $security_context_service;
        $this->principal_service = $principal_service;
        $this->id_token_builder = $id_token_builder;
        $this->client_repository = $client_repository;
        $this->access_token_repository = $access_token_repository;
        $this->refresh_token_repository = $refresh_token_repository;
        $this->resource_server_repository = $resource_server_repository;
        $this->ip_helper = $ip_helper;
        $this->scope_service = $scope_service;
        $this->user_service = $user_service;
        $this->otp_repository = $otp_repository;
        $this->user_repository = $user_repository;

        Event::listen('oauth2.client.delete', function ($client_id) {
            $this->revokeClientRelatedTokens($client_id);
        });

        Event::listen('oauth2.client.regenerate.secret', function ($client_id) {
            $this->revokeClientRelatedTokens($client_id);
        });
    }

    /**
     * Runs an issuance of tokens in a transaction.
     * The access tokens are stored on the cache (where getAccessToken looks first) before the transaction
     * commits, and the cache is not rolled back with it: a rolled back attempt would leave there a valid access
     * token that is not on the DB, so no revocation (they all start from the DB) could find it. The tokens an
     * attempt stored are dropped when the transaction retries it and when it finally fails.
     * A nested issuance (createRefreshToken inside createAccessToken) joins the one running.
     * @param Closure $issue
     * @return mixed
     * @throws Exception
     */
    private function issueInTransaction(Closure $issue)
    {
        if (!is_null($this->cached_by_issuance))
            return $this->tx_service->transaction($issue);

        $this->cached_by_issuance = [];
        try {
            return $this->tx_service->transaction(function () use ($issue) {
                // a retried attempt starts here: drop what the rolled back one left on the cache
                $this->dropCachedByIssuance();
                return $issue();
            });
        } catch (\Throwable $ex) {
            // \Error too: the transaction service rolls back on it
            $this->dropCachedByIssuance();
            throw $ex;
        } finally {
            $this->cached_by_issuance = null;
        }
    }

    /**
     * Locks the owner of the tokens being issued (see IUserRepository::getByIdExclusiveLock) and checks that it is
     * still active, inside the transaction of the issuance: a deactivation (lock or "Active" unchecked) or a
     * revocation of the tokens of the owner waits for the issuance to commit, and an issuance that starts after
     * a deactivation sees the owner inactive.
     * @param int|null $user_id null for the tokens issued to a client only
     * @param string $error_message static description of the error when the owner is not active: it reaches the
     *                              client and the logs, and must not echo a code or a token
     * @param string $error_class the OAuth2 exception to throw when the owner is not active
     * @return User|null
     */
    private function lockActiveOwner
    (
        ?int   $user_id,
        string $error_message,
        string $error_class = InvalidGrantTypeException::class
    ): ?User
    {
        // no owner (see AssertsActiveOwner)
        if (is_null($user_id) || $user_id <= 0) return null;

        $owner = $this->user_repository->getByIdExclusiveLock($user_id);
        $this->assertActiveOwner($owner, $user_id, $error_message, $error_class);
        return $owner;
    }

    /**
     * The grant checks the code before the owner is locked, and a lock followed by an unlock can commit in
     * between: what would be issued then is newer than the cutoff of the revocation job, so the job would leave
     * it alone. Call it with the owner returned by lockActiveOwner(), in the transaction of the issuance.
     * @param User|null $owner
     * @param AuthorizationCode $auth_code
     * @return void
     * @throws InvalidGrantTypeException
     */
    private function checkAuthorizationCodeNotRevokedByLock(?User $owner, AuthorizationCode $auth_code): void
    {
        $issued = $auth_code->getIssued();
        if (is_null($owner) || empty($issued)) return;

        if ($owner->hasLockRevokedGrantsCreatedAt(new \DateTimeImmutable($issued, new \DateTimeZone('UTC')))) {
            Log::warning(sprintf("TokenService::checkAuthorizationCodeNotRevokedByLock authorization code of user %s was issued before a lock that revoked the tokens.", $owner->getId()));
            throw new InvalidGrantTypeException("Authorization code was revoked by a lock of its owner.");
        }
    }

    private function trackCachedByIssuance(string $hashed_value, ?string $client_id): void
    {
        if (!is_null($this->cached_by_issuance))
            $this->cached_by_issuance[] = [$hashed_value, $client_id];
    }

    private function dropCachedByIssuance(): void
    {
        foreach ($this->cached_by_issuance as [$hashed_value, $client_id]) {
            Log::warning(sprintf("TokenService::dropCachedByIssuance dropping access token %s of a rolled back issuance", $hashed_value));
            $this->cache_service->delete($hashed_value);
            if (!empty($client_id))
                $this->cache_service->deleteMemberSet($client_id . TokenService::ClientAccessTokenPrefixList, $hashed_value);
        }
        $this->cached_by_issuance = [];
    }

    /**
     * Creates a brand new authorization code
     * @param OAuth2AuthorizationRequest $request
     * @param bool $has_previous_user_consent
     * @return AbstractIdentifier
     */
    public function createAuthorizationCode
    (
        OAuth2AuthorizationRequest $request,
        bool                       $has_previous_user_consent = false
    ): AbstractIdentifier
    {

        $user = $this->auth_service->getCurrentUser();
        // build current audience ...
        $audience = $this->scope_service->getStrAudienceByScopeNames
        (
            explode
            (
                OAuth2Protocol::OAuth2Protocol_Scope_Delimiter,
                $request->getScope()
            )
        );

        $nonce = null;
        $prompt = null;

        if ($request instanceof OAuth2AuthenticationRequest) {
            $nonce = $request->getNonce();
            $prompt = $request->getPrompt(true);
        }

        $code = $this->identifier_generator->generate
        (
            AuthorizationCode::create
            (
                $user->getId(),
                $request->getClientId(),
                $request->getScope(),
                $audience,
                $request->getRedirectUri(),
                $request->getAccessType(),
                $request->getApprovalPrompt(),
                $has_previous_user_consent,
                $this->configuration_service->getConfigValue('OAuth2.AuthorizationCode.Lifetime'),
                $request->getState(),
                $nonce,
                $request->getResponseType(),
                $this->security_context_service->get()->isAuthTimeRequired(),
                $this->principal_service->get()->getAuthTime(),
                $prompt,
                $request->getCodeChallenge(),
                $request->getCodeChallengeMethod(),
                $this->principal_service->get()->isRecalled()
            )
        );

        $hashed_value = Hash::compute('sha256', $code->getValue());
        //stores on cache
        $this->cache_service->storeHash($hashed_value, $code->toArray(), intval($code->getLifetime()));

        //stores brand new auth code hash value on a set by client id...
        $this->cache_service->addMemberSet($request->getClientId() . self::ClientAuthCodePrefixList, $hashed_value);

        $this->cache_service->incCounter($request->getClientId() . self::ClientAuthCodeQty, self::ClientAuthCodeQtyLifetime);

        return $code;
    }

    /**
     * @param $value
     * @return AuthorizationCode
     * @throws ReplayAttackException
     * @throws InvalidAuthorizationCodeException
     */
    public function getAuthorizationCode($value)
    {

        $hashed_value = Hash::compute('sha256', $value);

        if (!$this->cache_service->exists($hashed_value)) {
            throw new InvalidAuthorizationCodeException(sprintf("auth_code %s ", $value));
        }
        try {

            $this->lock_manager_service->acquireLock('lock.get.authcode.' . $hashed_value);
            $payload = $this->cache_service->getHash($hashed_value, AuthorizationCode::getKeys());
            $payload['value'] = $value;
            return AuthorizationCode::load($payload);
        } catch (UnacquiredLockException $ex1) {
            throw new ReplayAttackAuthCodeException
            (
                $value,
                sprintf
                (
                    "Code was already redeemed %s.",
                    $value
                )
            );
        }
    }

    /**
     * Creates a brand new access token from a give auth code
     * @param AuthorizationCode $auth_code
     * @param null $redirect_uri
     * @return AccessToken
     */
    public function createAccessToken(AuthorizationCode $auth_code, $redirect_uri = null)
    {

        $access_token = $this->identifier_generator->generate
        (
            AccessToken::create
            (
                $auth_code,
                $this->configuration_service->getConfigValue('OAuth2.AccessToken.Lifetime')
            )
        );

        return $this->issueInTransaction(function () use (
            $auth_code,
            $redirect_uri,
            $access_token
        ) {

            $value = $access_token->getValue();
            $hashed_value = Hash::compute('sha256', $value);
            //oauth2 client id
            $client_id = $access_token->getClientId();
            $user_id = $access_token->getUserId();
            // an authorization code issued before the owner was locked (deactivated) must not be
            // exchanged for tokens once the lock is in place
            $user = $this->lockActiveOwner
            (
                is_null($user_id) ? null : intval($user_id),
                "Owner of authorization code is not active."
            );
            $this->checkAuthorizationCodeNotRevokedByLock($user, $auth_code);
            $client = $this->client_repository->getClientById($client_id);

            // TODO; move to a factory

            $access_token_db = new AccessTokenDB();
            $access_token_db->setValue($hashed_value);
            $access_token_db->setFromIp($this->ip_helper->getCurrentUserIpAddress());
            $access_token_db->setAssociatedAuthorizationCode(Hash::compute('sha256', $auth_code->getValue()));
            $access_token_db->setLifetime($access_token->getLifetime());
            $access_token_db->setScope($access_token->getScope());
            $access_token_db->setAudience($access_token->getAudience());
            $access_token_db->setClient($client);
            $access_token_db->setOwner($user);

            $this->access_token_repository->add($access_token_db, true);

            //check if use refresh tokens...
            Log::debug
            (
                sprintf
                (
                    'TokenService::createAccessToken use_refresh_token: %s - app_type: %s - scopes: %s - auth_code_access_type: %s - prompt: %s - approval_prompt: %s pkce %s.',
                    $client->useRefreshToken(),
                    $client->getApplicationType(),
                    $auth_code->getScope(),
                    $auth_code->getAccessType(),
                    $auth_code->getPrompt(),
                    $auth_code->getApprovalPrompt(),
                    $client->isPKCEEnabled()
                )
            );

            if
            (
                $client->useRefreshToken() &&
                (
                    $client->getApplicationType() == IClient::ApplicationType_Web_App ||
                    $client->getApplicationType() == IClient::ApplicationType_Native ||
                    $client->isPKCEEnabled()
                ) &&
                (
                    $auth_code->getAccessType() == OAuth2Protocol::OAuth2Protocol_AccessType_Offline ||
                    //OIDC: http://openid.net/specs/openid-connect-core-1_0.html#OfflineAccess
                    str_contains($auth_code->getScope(), OAuth2Protocol::OfflineAccess_Scope)
                )
            ) {
                //but only the first time (approval_prompt == force || not exists previous consent)
                if
                (
                    !$auth_code->getHasPreviousUserConsent() ||
                    // google oauth2 protocol
                    strpos($auth_code->getApprovalPrompt(), OAuth2Protocol::OAuth2Protocol_Approval_Prompt_Force) !== false ||
                    // http://openid.net/specs/openid-connect-core-1_0.html#OfflineAccess
                    strpos($auth_code->getPrompt(), OAuth2Protocol::OAuth2Protocol_Prompt_Consent) !== false
                ) {
                    Log::debug('TokenService::createAccessToken  creating refresh token ....');
                    $this->createRefreshToken($access_token);
                }
            }

            $this->storesAccessTokenOnCache($access_token);
            //stores brand new access token hash value on a set by client id...
            $this->cache_service->addMemberSet($client_id . TokenService::ClientAccessTokenPrefixList, $hashed_value);

            $this->cache_service->incCounter
            (
                $client_id . TokenService::ClientAccessTokensQty,
                TokenService::ClientAccessTokensQtyLifetime
            );

            return $access_token;
        });


    }

    /**
     * Create a brand new Access Token by params
     * @param $client_id
     * @param $scope
     * @param $audience
     * @param null $user_id
     * @return AccessToken
     */
    public function createAccessTokenFromParams($client_id, $scope, $audience, $user_id = null)
    {

        $access_token = $this->identifier_generator->generate(AccessToken::createFromParams
        (
            $scope,
            $client_id,
            $audience,
            $user_id,
            $this->configuration_service->getConfigValue('OAuth2.AccessToken.Lifetime')
        )
        );


        return $this->issueInTransaction(function () use (
            $client_id,
            $scope,
            $audience,
            $user_id,
            $access_token
        ) {


            $value = $access_token->getValue();
            $hashed_value = Hash::compute('sha256', $value);

            // implicit flow: the session of the owner was checked before, but the owner can be locked since
            $user = $this->lockActiveOwner
            (
                is_null($user_id) ? null : intval($user_id),
                sprintf("Owner of access token request for client %s is not active.", $client_id),
                AccessDeniedException::class
            );

            $this->storesAccessTokenOnCache($access_token);

            $client_id = $access_token->getClientId();
            $client = $this->client_repository->getClientById($client_id);

            // todo: move to a factory

            $access_token_db = new AccessTokenDB();
            $access_token_db->setValue($hashed_value);
            $access_token_db->setFromIp($this->ip_helper->getCurrentUserIpAddress());
            $access_token_db->setLifetime($access_token->getLifetime());
            $access_token_db->setScope($access_token->getScope());
            $access_token_db->setAudience($access_token->getAudience());

            $access_token_db->setClient($client);

            if (!is_null($user))
                $access_token_db->setOwner($user);

            $this->access_token_repository->add($access_token_db);

            //stores brand new access token hash value on a set by client id...
            $this->cache_service->addMemberSet($client_id . TokenService::ClientAccessTokenPrefixList, $hashed_value);
            $this->cache_service->incCounter($client_id . TokenService::ClientAccessTokensQty, TokenService::ClientAccessTokensQtyLifetime);
            return $access_token;
        });

    }

    /**
     * @param RefreshToken $refresh_token
     * @param null $scope
     * @return AccessToken|void
     */
    public function createAccessTokenFromRefreshToken(RefreshToken $refresh_token, $scope = null)
    {
        //preserve entire operation on db transaction...
        return $this->issueInTransaction(function () use ($refresh_token, $scope) {
            [$access_token] = $this->issueFromRefreshToken($refresh_token, $scope);
            return $access_token;
        });
    }

    /**
     * @param RefreshToken $refresh_token
     * @param null $scope
     * @return AccessToken
     */
    public function rotateRefreshToken(RefreshToken $refresh_token, $scope = null)
    {
        // the new refresh token and the invalidation of the former one are part of the issuance, so a
        // revocation of the tokens of the owner (which waits for it) finds them all, and a failure
        // leaves neither a new access token without its refresh token nor two valid refresh tokens
        return $this->issueInTransaction(function () use ($refresh_token, $scope) {
            [$access_token, $refresh_token_db] = $this->issueFromRefreshToken($refresh_token, $scope);
            $this->createRefreshToken($access_token, true);
            $refresh_token_db->setVoid();
            return $access_token;
        });
    }

    /**
     * Issues an access token from a refresh token. Must run inside issueInTransaction.
     * @param RefreshToken $refresh_token
     * @param string|null $scope
     * @return array the new access token and the row of the refresh token, locked by this transaction
     */
    private function issueFromRefreshToken(RefreshToken $refresh_token, $scope): array
    {
        Log::debug(sprintf("TokenService::issueFromRefreshToken refresh_token hash %s scope %s", Hash::compute('sha256', $refresh_token->getValue()), $scope));

        // a refresh token must not outlive the account that owns it: if the owner was locked
        // (deactivated) after the token was issued, the grant is no longer valid
        // (the description is static: the error reaches the client and the logs, and must not echo
        // the token)
        $owner_id = $refresh_token->getUserId();
        $owner = $this->lockActiveOwner
        (
            is_null($owner_id) ? null : intval($owner_id),
            "Owner of refresh token is not active."
        );

        // a lock that revokes the tokens also ends the refresh tokens created before it, whether the
        // revocation job ran or not: the account can be unlocked before it does, and what this refresh
        // issues (and a rotated refresh token) is newer than its cutoff, so the job would leave it alone.
        // The owner row is locked, so the instant read here is the committed one
        $issued = $refresh_token->getIssued();
        if (!is_null($owner) && !empty($issued) && $owner->hasLockRevokedGrantsCreatedAt(new \DateTimeImmutable($issued, new \DateTimeZone('UTC')))) {
            Log::warning(sprintf("TokenService::issueFromRefreshToken refresh token of user %s was created before a lock that revoked the tokens.", $owner->getId()));
            throw new InvalidGrantTypeException("Refresh token was revoked by a lock of its owner.");
        }

        $refresh_token_value = $refresh_token->getValue();
        $refresh_token_hashed_value = Hash::compute('sha256', $refresh_token_value);

        // the grant loaded the refresh token before this transaction (and maybe from the second level
        // cache): read it again under its row lock, so a revocation that committed in between is seen and
        // one that starts now waits for this issuance to commit (and then finds its access token)
        $refresh_token_db = $this->refresh_token_repository->getByValueForUpdate($refresh_token_hashed_value);
        if (is_null($refresh_token_db)) {
            throw new InvalidGrantTypeException("Refresh token does not exist.");
        }
        if ($refresh_token_db->isVoid()) {
            throw new InvalidGrantTypeException("Refresh token is revoked or expired.");
        }

        //validate scope if present...
        if (!is_null($scope) && empty($scope)) {
            $original_scope = $refresh_token->getScope();
            $aux_original_scope = explode(OAuth2Protocol::OAuth2Protocol_Scope_Delimiter, $original_scope);
            $aux_scope = explode(OAuth2Protocol::OAuth2Protocol_Scope_Delimiter, $scope);
            //compare original scope with given one, and validate if its included on original one
            //or not
            if (count(array_diff($aux_scope, $aux_original_scope)) !== 0) {
                throw new InvalidGrantTypeException
                (
                    sprintf
                    (
                        "requested scope %s is not contained on original one %s",
                        $scope,
                        $original_scope
                    )
                );
            }
        } else {
            //get original scope
            $scope = $refresh_token->getScope();
        }

        //create new access token
        $access_token = $this->identifier_generator->generate
        (
            AccessToken::createFromRefreshToken
            (
                $refresh_token,
                $scope,
                $this->getRefreshedAccessTokenLifetime()
            )
        );

        $value = $access_token->getValue();
        $hashed_value = Hash::compute('sha256', $value);

        $this->storesAccessTokenOnCache($access_token);

        //get user id
        $user_id = $access_token->getUserId();
        //get current client
        $client_id = $access_token->getClientId();
        $client = $this->client_repository->getClientById($client_id);

        //todo : move to a factory

        $access_token_db = new AccessTokenDB();
        $access_token_db->setValue($hashed_value);
        $access_token_db->setFromIp($this->ip_helper->getCurrentUserIpAddress());
        $access_token_db->setLifetime($access_token->getLifetime());
        $access_token_db->setScope($access_token->getScope());
        $access_token_db->setAudience($access_token->getAudience());

        //save relationships
        $access_token_db->setRefreshToken($refresh_token_db);
        $access_token_db->setClient($client);

        if (!is_null($owner)) {
            $access_token_db->setOwner($owner);
            $owner_id = $owner->getId();
            $action = sprintf("Access token renewed from Refresh Token %s Client %s", $refresh_token_db->getId(), $client_id);
            // runs once the issuance is committed (dropped with a rolled back attempt); best effort: a queue
            // that rejects it is logged and does not fail the response that carries the new tokens
            $this->tx_service->afterCommit(function () use ($owner_id, $action) {
                AddUserAction::dispatch($owner_id, IPHelper::getUserIp(), $action);
            });
        }

        // flushed now: a rotation looks it up (createRefreshToken) in this same transaction
        $this->access_token_repository->add($access_token_db, true);

        //stores brand-new access token hash value on a set by client id...
        $this->cache_service->addMemberSet($client_id . TokenService::ClientAccessTokenPrefixList, $hashed_value);
        $this->cache_service->incCounter
        (
            $client_id . TokenService::ClientAccessTokensQty,
            TokenService::ClientAccessTokensQtyLifetime
        );

        return [$access_token, $refresh_token_db];
    }

    /**
     * Lifetime for access tokens issued by the refresh_token grant:
     * configured lifetime minus a random reduction in [0, jitter], so clients that refresh
     * together drift apart. Never above the configured lifetime, never below
     * MinRefreshedAccessTokenLifetime (unless the configured lifetime itself is lower).
     * @return int
     */
    private function getRefreshedAccessTokenLifetime(): int
    {
        $lifetime = intval($this->configuration_service->getConfigValue('OAuth2.AccessToken.Lifetime'));
        $jitter = intval($this->configuration_service->getConfigValue('OAuth2.AccessToken.RefreshJitter'));
        $jitter = min(max(0, $jitter), max(0, $lifetime - self::MinRefreshedAccessTokenLifetime));

        $issued_lifetime = $jitter > 0 ? $lifetime - random_int(0, $jitter) : $lifetime;

        Log::debug(sprintf("TokenService::getRefreshedAccessTokenLifetime lifetime %s jitter %s issued %s", $lifetime, $jitter, $issued_lifetime));
        return $issued_lifetime;
    }

    /**
     * @param AccessToken $access_token
     * @return bool
     */
    private function clearAccessTokenOnCache(AccessToken $access_token)
    {
        $value = $access_token->getValue();
        $hashed_value = Hash::compute('sha256', $value);

        if ($this->cache_service->exists($hashed_value)) {
            $this->cache_service->delete($hashed_value);
            return true;
        }
        return false;
    }

    /**
     * @param AccessToken $access_token
     * @throws InvalidAccessTokenException
     */
    private function storesAccessTokenOnCache(AccessToken $access_token)
    {
        //stores in REDIS

        $value = $access_token->getValue();
        $hashed_value = Hash::compute('sha256', $value);

        if ($this->cache_service->exists($hashed_value)) {
            throw new InvalidAccessTokenException;
        }

        $auth_code = !is_null($access_token->getAuthCode()) ? Hash::compute('sha256',
            $access_token->getAuthCode()) : '';

        $refresh_token_value = !is_null($access_token->getRefreshToken()) ? Hash::compute('sha256',
            $access_token->getRefreshToken()->getValue()) : '';

        $user_id = !is_null($access_token->getUserId()) ? $access_token->getUserId() : 0;

        $this->trackCachedByIssuance($hashed_value, $access_token->getClientId());

        // refused when a revocation marked the token already (see storeAccessTokenDBOnCache): this store must stay
        // safe when it runs after the issuance committed, without the lock of the owner
        $stored = $this->cache_service->storeHashUnlessKeyExists($hashed_value, [
            'user_id' => $user_id,
            'client_id' => $access_token->getClientId(),
            'scope' => $access_token->getScope(),
            'auth_code' => $auth_code,
            'issued' => $access_token->getIssued(),
            'lifetime' => $access_token->getLifetime(),
            'audience' => $access_token->getAudience(),
            'from_ip' => $this->ip_helper->getCurrentUserIpAddress(),
            'refresh_token' => $refresh_token_value
        ], intval($access_token->getLifetime()), $this->getAccessTokenRevokedKey($hashed_value));

        if (!$stored) {
            throw new InvalidAccessTokenException;
        }
    }

    /**
     * @param AccessTokenDB $access_token
     * @return bool
     */
    private function clearAccessTokenDBOnCache(AccessTokenDB $access_token)
    {

        if ($this->cache_service->exists($access_token->getValue())) {
            $this->cache_service->delete($access_token->getValue());
            return true;
        }
        return false;
    }

    /**
     * @param AccessTokenDB $access_token
     * @throws InvalidAccessTokenException
     */
    private function storeAccessTokenDBOnCache(AccessTokenDB $access_token)
    {
        //stores in Cache

        if ($this->cache_service->exists($access_token->getValue())) {
            throw new InvalidAccessTokenException;
        }

        $refresh_token_value = '';
        $refresh_token_db = $access_token->getRefreshToken();

        if (!is_null($refresh_token_db)) {
            $refresh_token_value = $refresh_token_db->getValue();
        }

        $user_id = $access_token->getOwnerId();
        $client = $access_token->getClient();

        $this->trackCachedByIssuance($access_token->getValue(), $client->getClientId());

        // The row was read from the DB, and a revocation can delete it (and the cache entry) before this entry is
        // stored: getAccessToken trusts the cache, so the entry would keep the token valid after the revocation
        // returned. A revocation marks the token before it deletes the cache entry, and the entry is stored only if
        // the mark is not there, in one atomic step: a store that came before the mark is deleted by the revocation
        // afterwards, and one that comes after is refused, so no entry is visible once the revocation returned.
        $stored = $this->cache_service->storeHashUnlessKeyExists($access_token->getValue(), [
            'user_id' => $user_id,
            'client_id' => $client->getClientId(),
            'scope' => $access_token->getScope(),
            'auth_code' => $access_token->getAssociatedAuthorizationCode(),
            'issued' => $access_token->getCreatedAt()->format("Y-m-d H:i:s"),
            'lifetime' => $access_token->getLifetime(),
            'from_ip' => $access_token->getFromIp(),
            'audience' => $access_token->getAudience(),
            'refresh_token' => $refresh_token_value
        ], intval($access_token->getLifetime()), $this->getAccessTokenRevokedKey($access_token->getValue()));

        if (!$stored) {
            if ($this->isAccessTokenRevoked($access_token->getValue()))
                throw new RevokedAccessTokenException(sprintf('Access token %s is revoked!', $access_token->getValue()));
            throw new InvalidAccessTokenException;
        }
    }

    /**
     * @param $value
     * @param bool $is_hashed
     * @return AccessToken
     * @throws InvalidAccessTokenException
     * @throws Exception
     */
    public function getAccessToken($value, $is_hashed = false)
    {

        // only the hash goes to the logs and the errors: the revocation endpoint looks here for any token it is
        // given without the right hint, and that can be a refresh token still valid for its client
        // tokens values are stored hashed on DB
        $hashed_value = !$is_hashed ? Hash::compute('sha256', $value) : $value;
        Log::debug(sprintf("TokenService::getAccessToken hash %s is_hashed %b", $hashed_value, $is_hashed));

        return $this->tx_service->transaction(function () use (
            $value,
            $hashed_value
        ) {
            $access_token = null;

            try {
                // check cache ...
                if (!$this->cache_service->exists($hashed_value)) {
                    $this->lock_manager_service->lock('lock.get.accesstoken.' . $hashed_value, function () use ($value, $hashed_value) {
                        // check on DB...
                        $access_token_db = $this->access_token_repository->getByValueCacheable($hashed_value);
                        if (is_null($access_token_db)) {
                            Log::warning(sprintf("TokenService::getAccessToken access token hash %s not found on DB", $hashed_value));
                            if ($this->isAccessTokenRevoked($hashed_value)) {
                                throw new RevokedAccessTokenException('Access token is revoked!');
                            } else if ($this->isAccessTokenVoid($hashed_value)) // check if its marked on cache as expired ...
                            {
                                throw new ExpiredAccessTokenException('Access token is expired!');
                            } else {
                                throw new InvalidGrantTypeException('Access token is invalid!');
                            }
                        }

                        if ($access_token_db->isVoid()) {
                            // invalid one ...
                            throw new ExpiredAccessTokenException('Access token is expired!');
                        }
                        //reload on cache
                        $this->storeAccessTokenDBOnCache($access_token_db);
                    });
                }

                $payload = $this->cache_service->getHash($hashed_value, [
                    'user_id',
                    'client_id',
                    'scope',
                    'auth_code',
                    'issued',
                    'lifetime',
                    'from_ip',
                    'audience',
                    'refresh_token'
                ]);

                // the lifetime this token was issued with (jittered on refresh); it must win over the
                // configured one so the remaining lifetime reported matches the DB value and the redis ttl
                $access_token_lifetime = intval($payload['lifetime']);

                // reload auth code ...
                $payload['value'] = $payload['auth_code'];

                $payload['user_id'] = intval($payload['user_id']) == 0 ? null : intval($payload['user_id']);
                $payload['lifetime'] = $this->configuration_service->getConfigValue('OAuth2.AuthorizationCode.Lifetime');
                $payload['access_type'] = OAuth2Protocol::OAuth2Protocol_AccessType_Online;
                $payload['approval_prompt'] = OAuth2Protocol::OAuth2Protocol_Approval_Prompt_Auto;
                $payload['has_previous_user_consent'] = false;
                $payload['is_hashed'] = true;
                $auth_code = AuthorizationCode::load($payload);

                // reload access token ...
                $access_token = AccessToken::load
                (
                    $value,
                    $auth_code,
                    $payload['issued'],
                    $access_token_lifetime,
                );

                $refresh_token_value = $payload['refresh_token'];

                if (!empty($refresh_token_value)) {
                    // an access token stays valid after its refresh token expired by lifetime, but it must still
                    // fail if the refresh token was explicitly invalidated (rotation / replay detection)
                    $refresh_token = $this->loadRefreshToken($refresh_token_value, true, true);
                    if (is_null($refresh_token)) {
                        Log::debug(sprintf("TokenService::getAccessToken access token hash %s: associated refresh token is expired, ignoring it", $hashed_value));
                    } else {
                        $access_token->setRefreshToken($refresh_token);
                    }
                }
            } catch (UnacquiredLockException $ex1) {
                throw new InvalidAccessTokenException('Access token is invalid!');
            }

            return $access_token;
        });
    }

    /**
     * Checks if current_ip has access rights on the given $access_token
     * @param AccessToken $access_token
     * @param $current_ip
     * @return bool
     */
    public function checkAccessTokenAudience(AccessToken $access_token, $current_ip)
    {

        $current_audience = $access_token->getAudience();

        Log::debug
        (
            sprintf
            (
                "TokenService::checkAccessTokenAudience access_token %s current_ip %s current_audience %s",
                $access_token->getValue(),
                $current_ip,
                $current_audience
            )
        );

        $current_audience = explode(' ', $current_audience);
        if (!is_array($current_audience)) {
            $current_audience = [$current_audience];
        }

        $key = sprintf("%s.%s", md5(json_encode($current_audience)), md5($current_ip));

        if (Cache::has($key)) {
            Log::debug
            (
                sprintf
                (
                    "TokenService::checkAccessTokenAudience found resource server for ip %s and audience %s in cache",
                    json_encode($current_audience),
                    $current_ip
                )
            );

            $resource_server_from_cache = Cache::get($key);
            if (!empty($resource_server_from_cache)) {
                $resource_server_from_cache = json_decode(gzinflate($resource_server_from_cache), true);
            }
        } else {
            Log::debug(sprintf("TokenService::checkAccessTokenAudience not found resource server for ip %s in cache, trying to get from DB", $current_ip));
            $resource_server = $this->resource_server_repository->getByAudienceAndIpAndActive($current_audience, $current_ip);

            // check audience
            if (is_null($resource_server)) {
                Log::warning(sprintf("TokenService::checkAccessTokenAudience not found resource server for ip %s", $current_ip));
                return false;
            }
            $resource_server_from_cache = [
                'id' => $resource_server->getId(),
                'host' => $resource_server->getHost()
            ];

            Cache::add($key, gzdeflate(json_encode($resource_server_from_cache), 9));
        }

        Log::debug(sprintf("TokenService::checkAccessTokenAudience resource server %s", json_encode($resource_server_from_cache)));

        $hosts = explode(',', $resource_server_from_cache['host']);
        $res = count(array_intersect($hosts, $current_audience));

        Log::debug
        (
            sprintf
            (
                "TokenService::checkAccessTokenAudience audience %s hosts %s res %s",
                json_encode($current_audience),
                json_encode($hosts),
                $res,
            )
        );

        return $res > 0;
    }


    /**
     * Creates a new refresh token and associate it with given access token
     * @param AccessToken $access_token
     * @param boolean $refresh_cache
     * @return RefreshToken
     */
    public function createRefreshToken(AccessToken &$access_token, $refresh_cache = false)
    {
        return $this->issueInTransaction(function () use (
            $access_token,
            $refresh_cache
        ) {
            // the client is fetched once and used both to resolve the lifetime and to persist the token;
            // the token is built here (not before the transaction) so a retry, which resets the entity
            // manager, rebuilds it from the fresh entity
            $client = $this->client_repository->getClientById($access_token->getClientId());
            $refresh_token = $this->identifier_generator->generate(
                RefreshToken::create(
                    $access_token,
                    $client->getEffectiveRefreshTokenLifetime()
                )
            );
            $value = $refresh_token->getValue();
            //hash the given value, bc tokens values are stored hashed on DB
            $hashed_value = Hash::compute('sha256', $value);
            $client_id = $refresh_token->getClientId();
            $user_id = $refresh_token->getUserId();
            // the refresh token joins the transaction of its access token when nested; the owner is checked
            // here too for a standalone call (see createAccessToken)
            $user = $this->lockActiveOwner
            (
                is_null($user_id) ? null : intval($user_id),
                "Owner of refresh token is not active."
            );

            // todo: move to a factory
            $refresh_token_db = new RefreshTokenDB;
            $refresh_token_db->setValue($hashed_value);
            $refresh_token_db->setLifetime($refresh_token->getLifetime());
            $refresh_token_db->setScope($refresh_token->getScope());
            $refresh_token_db->setAudience($access_token->getAudience());
            $refresh_token_db->setFromIp($this->ip_helper->getCurrentUserIpAddress());

            $access_token_db = $this->access_token_repository->getByValue(Hash::compute('sha256', $access_token->getValue()));
            $refresh_token_db->setClient($client);
            $refresh_token_db->setOwner($user);
            $refresh_token_db->addAccessToken($access_token_db);

            $this->refresh_token_repository->add($refresh_token_db);

            $access_token->setRefreshToken($refresh_token);
            // bc refresh token could change
            if ($refresh_cache) {
                if ($this->clearAccessTokenOnCache($access_token))
                    $this->storesAccessTokenOnCache($access_token);
                if ($this->clearAccessTokenDBOnCache($access_token_db))
                    $this->storeAccessTokenDBOnCache($access_token_db);
            }

            $this->cache_service->incCounter
            (
                $client_id . TokenService::ClientRefreshTokensQty,
                TokenService::ClientRefreshTokensQtyLifetime
            );

            return $refresh_token;
        });

    }

    /**
     * @param string $value
     * @param false $is_hashed
     * @return RefreshToken
     * @throws InvalidGrantTypeException
     * @throws ReplayAttackRefreshTokenException
     * @throws RevokedRefreshTokenException
     */
    public function getRefreshToken($value, $is_hashed = false)
    {
        return $this->loadRefreshToken($value, $is_hashed, false);
    }

    /**
     * @param string $value
     * @param bool $is_hashed
     * @param bool $ignore_expired if true, a refresh token expired by lifetime (and not explicitly invalidated) returns null
     * @return RefreshToken|null
     * @throws InvalidGrantTypeException
     * @throws ReplayAttackRefreshTokenException
     * @throws RevokedRefreshTokenException
     */
    private function loadRefreshToken($value, $is_hashed, bool $ignore_expired): ?RefreshToken
    {
        //hash the given value, bc tokens values are stored hashed on DB
        $hashed_value = !$is_hashed ? Hash::compute('sha256', $value) : $value;

        $refresh_token_db = $this->refresh_token_repository->getByValueCacheable($hashed_value);

        if (is_null($refresh_token_db)) {
            if ($this->isRefreshTokenRevoked($hashed_value))
                throw new RevokedRefreshTokenException("Refresh token is revoked.");

            throw new InvalidGrantTypeException("Refresh token does not exist.");
        }

        // explicitly invalidated (rotation / replay detection) : never ignored
        // expired by lifetime (ZERO is infinite lifetime) : ignored only when asked for
        if ($refresh_token_db->isInvalidated() || $refresh_token_db->isExpired()) {
            if ($ignore_expired && !$refresh_token_db->isInvalidated()) return null;
            throw new ReplayAttackRefreshTokenException
            (
                $value,
                "Refresh token is void."
            );
        }

        $client = $refresh_token_db->getClient();

        $refresh_token = RefreshToken::load
        (
            [
                'value' => $value,
                'scope' => $refresh_token_db->getScope(),
                'client_id' => $client->getClientId(),
                'user_id' => $refresh_token_db->getOwnerId(),
                'audience' => $refresh_token_db->getAudience(),
                'from_ip' => $refresh_token_db->getFromIp(),
                'issued' => $refresh_token_db->getCreatedAt()->format("Y-m-d H:i:s"),
                'is_hashed' => $is_hashed
            ],
            intval($refresh_token_db->getLifetime())
        );

        return $refresh_token;
    }

    /**
     * Revokes all related tokens to a specific auth code
     * @param $auth_code Authorization Code
     * @return mixed
     */
    public function revokeAuthCodeRelatedTokens($auth_code)
    {
        $auth_code_hashed_value = Hash::compute('sha256', $auth_code);

        $this->tx_service->transaction(function () use (
            $auth_code_hashed_value
        ) {
            //get related access tokens
            $db_access_token = $this->access_token_repository->getByAuthCode($auth_code_hashed_value);
            if (is_null($db_access_token)) return;

            $client = $db_access_token->getClient();
            $refresh_token_db = $db_access_token->getRefreshToken();
            //remove auth code from client list on cache
            $this->cache_service->deleteMemberSet
            (
                $client->getClientId() . TokenService::ClientAuthCodePrefixList,
                $auth_code_hashed_value
            );

            $this->deleteRevokedAccessToken($db_access_token, $this->getAccessTokenRevokedMarkLifetime());

            if (!is_null($refresh_token_db)) {
                $this->revokeRefreshToken($refresh_token_db->getValue(), true);
            }

        });
    }

    /**
     * Revokes a given access token
     * @param $value
     * @param bool $is_hashed
     * @param User $current_user
     * @return bool
     */
    public function revokeAccessToken($value, $is_hashed = false, ?User $current_user = null)
    {

        Log::debug
        (
            sprintf
            (
                "TokenService::revokeAccessToken value %s is_hashed %b",
                $value,
                $is_hashed
            )
        );

        return $this->tx_service->transaction(function () use (
            $value,
            $is_hashed,
            $current_user
        ) {

            //hash the given value, bc tokens values are stored hashed on DB
            $hashed_value = !$is_hashed ? Hash::compute('sha256', $value) : $value;

            $access_token_db = $this->access_token_repository->getByValue($hashed_value);

            if (is_null($access_token_db)) {
                Log::debug(sprintf("TokenService::revokeAccessToken access token %s not found", $value));
                return false;
            }

            if (!is_null($current_user) && !$current_user->belongToGroup(IGroupSlugs::SuperAdminGroup) && $access_token_db->hasOwner() && $access_token_db->getOwnerId() != $current_user->getId()) {
                throw new ValidationException
                (
                    sprintf
                    (
                        "Access Token %s does not belongs to user id %s.",
                        $value,
                        $current_user->getId()
                    )
                );
            }

            $this->deleteRevokedAccessToken($access_token_db, $this->getAccessTokenRevokedMarkLifetime());

            return true;
        });

    }

    /**
     * @param $value
     * @param bool|false $is_hashed
     * @return bool
     */
    public function expireAccessToken($value, $is_hashed = false)
    {
        return $this->tx_service->transaction(function () use (
            $value,
            $is_hashed
        ) {
            //hash the given value, bc tokens values are stored hashed on DB
            $hashed_value = !$is_hashed ? Hash::compute('sha256', $value) : $value;

            $access_token_db = $this->access_token_repository->getByValue($hashed_value);

            if (is_null($access_token_db)) return false;

            $client = $access_token_db->getClient();
            //delete from cache
            $this->cache_service->delete($hashed_value);
            $this->cache_service->deleteMemberSet
            (
                $client->getClientId() . TokenService::ClientAccessTokenPrefixList,
                $access_token_db->getValue()
            );

            $this->access_token_repository->delete($access_token_db);

            $this->markAccessTokenAsVoid($hashed_value);

            return true;
        });
    }

    /**
     * @param int $user_id
     * @param string|null $client_id
     * @return void
     * @throws Exception
     */
    public function revokeUsersToken(int $user_id, ?string $client_id = null, ?\DateTimeInterface $issued_before = null): void
    {
        Log::debug
        (
            sprintf
            (
                "TokenService::revokeUsersToken user_id %s client_id %s",
                $user_id,
                !empty($client_id) ? $client_id : 'N/A'
            )
        );

        // one transaction under the lock of the user (see IUserRepository::getByIdExclusiveLock): an issuance for
        // the user running now (a refresh, with its rotated refresh token, or a code exchange) commits before
        // the tokens are read, so they are all found; a refresh that starts now waits and then sees its refresh
        // token void (or the owner inactive, after a lock). Authorization codes are not revoked: while the owner
        // is active, a code issued before can still be exchanged until it expires (OAuth2.AuthorizationCode.Lifetime).
        // The cutoff of a lock is applied under that lock too: a token created after it was not there when the
        // account was locked, and is not revoked by a late run of the job
        $this->tx_service->transaction(function () use ($user_id, $client_id, $issued_before) {

            $user = $this->user_repository->getByIdExclusiveLock($user_id);
            if (is_null($user))
                throw new EntityNotFoundException("User not found.");

            // the user stays locked until this transaction commits, so nothing in the loops below opens a nested
            // transaction: each one flushes the entity manager, and with every token loaded on it the time under
            // the lock grows with the square of the number of tokens. All the changes are flushed once, at commit.

            // read from the DB, not from the collections of the user, which can be loaded since before
            foreach ($this->refresh_token_repository->getAllNotVoidByOwnerId($user_id) as $refreshToken) {

                if ($this->wasIssuedAfter($refreshToken, $issued_before)) {
                    Log::debug(sprintf("TokenService::revokeUsersToken refresh token %s was issued after the cutoff, skipping", $refreshToken->getId()));
                    continue;
                }

                if (!empty($client_id) && $refreshToken->hasClient() && $refreshToken->getClient()->getClientId() != $client_id) {
                    Log::debug
                    (
                        sprintf
                        (
                            "TokenService::revokeUsersToken refresh token %s does not belong to client %s belongs to client %s",
                            $refreshToken->getId(),
                            $client_id,
                            $refreshToken->getClient()->getClientId()
                        )
                    );
                    continue;
                }

                Log::debug
                (
                    sprintf
                    (
                        "TokenService::revokeUsersToken revoking refresh token %s (%s)",
                        $refreshToken->getId(),
                        $refreshToken->getValue()
                    )
                );
                // only voided here: its access tokens are revoked below, with the rest of the ones of the user
                $refreshToken->setVoid();
            }

            // read once: getConfigValue runs a transaction of its own
            $mark_lifetime = $this->getAccessTokenRevokedMarkLifetime();

            // all the access tokens of the user, the ones of the refresh tokens above included
            foreach ($this->access_token_repository->getAllByOwnerId($user_id) as $accessToken) {

                if ($this->wasIssuedAfter($accessToken, $issued_before)) {
                    Log::debug(sprintf("TokenService::revokeUsersToken access token %s was issued after the cutoff, skipping", $accessToken->getId()));
                    continue;
                }

                if (!empty($client_id) && $accessToken->hasClient() && $accessToken->getClient()->getClientId() != $client_id) {
                    Log::debug
                    (
                        sprintf
                        (
                            "TokenService::revokeUsersToken access token %s does not belong to client %s belongs to client %s",
                            $accessToken->getId(),
                            $client_id,
                            $accessToken->getClient()->getClientId()
                        )
                    );
                    continue;
                }

                Log::debug
                (
                    sprintf
                    (
                        "TokenService::revokeUsersToken revoking access token %s (%s)",
                        $accessToken->getId(),
                        $accessToken->getValue()
                    )
                );
                $this->deleteRevokedAccessToken($accessToken, $mark_lifetime);
            }
        });
    }

    /**
     * @param \App\Models\Utils\BaseEntity $token
     * @param \DateTimeInterface|null $issued_before
     * @return bool whether the token was created after the cutoff
     */
    private function wasIssuedAfter($token, ?\DateTimeInterface $issued_before): bool
    {
        if (is_null($issued_before)) return false;
        $created_at = $token->getCreatedAt();
        return !is_null($created_at) && $created_at > $issued_before;
    }

    /**
     * Revokes all related tokens to a specific client id
     * @param $client_id
     */
    public function revokeClientRelatedTokens($client_id)
    {

        Log::debug(sprintf("TokenService::revokeClientRelatedTokens client_id %s", $client_id));

        $this->tx_service->transaction(function () use (
            $client_id
        ) {
            //get client auth codes
            $auth_codes = $this->cache_service->getSet($client_id . self::ClientAuthCodePrefixList);
            //get client access tokens
            $access_tokens = $this->cache_service->getSet($client_id . self::ClientAccessTokenPrefixList);

            $client = $this->client_repository->getClientById($client_id);

            if (is_null($client)) {
                return;
            }
            //revoke on cache
            $this->cache_service->deleteArray($auth_codes);
            // read once: getConfigValue runs a transaction of its own, which flushes every token loaded below
            $mark_lifetime = $this->getAccessTokenRevokedMarkLifetime();
            // mark them all first, then delete the cache entries (see deleteRevokedAccessToken)
            foreach ($client->getValidAccessTokens() as $at) {
                $this->markAccessTokenDBAsRevoked($at, $mark_lifetime);
            }
            $this->cache_service->deleteArray($access_tokens);
            //revoke on db

            foreach ($client->getRefreshTokens() as $rt) {
                $this->markRefreshTokenAsRevoked($rt->getValue());
            }

            $client->removeAllAccessTokens();
            $client->removeAllRefreshTokens();
            //delete client list (auth codes and access tokens)
            $this->cache_service->delete($client_id . TokenService::ClientAuthCodePrefixList);
            $this->cache_service->delete($client_id . TokenService::ClientAccessTokenPrefixList);
        });
    }

    /**
     * @param string $at_hash
     */
    public function markAccessTokenAsRevoked($at_hash)
    {
        $this->addAccessTokenRevokedMark($at_hash, $this->getAccessTokenRevokedMarkLifetime());
    }

    private function getAccessTokenRevokedMarkLifetime(): int
    {
        return max
        (
            intval($this->configuration_service->getConfigValue('OAuth2.AccessToken.Revoked.Lifetime')),
            self::MinAccessTokenRevokedMarkLifetime
        );
    }

    private function addAccessTokenRevokedMark(string $at_hash, int $lifetime): void
    {
        $this->cache_service->addSingleValue
        (
            $this->getAccessTokenRevokedKey($at_hash),
            $this->getAccessTokenRevokedKey($at_hash),
            $lifetime
        );
    }

    /**
     * The mark lasts at least as long as the access token: the second level cache of Doctrine can keep the row of
     * a revoked token (a read between the flush and the commit of the revocation stores it again), and once the
     * mark is gone getAccessToken would serve it from there while its lifetime has not elapsed.
     * @param AccessTokenDB $access_token_db
     * @param int $mark_lifetime see getAccessTokenRevokedMarkLifetime
     */
    private function markAccessTokenDBAsRevoked(AccessTokenDB $access_token_db, int $mark_lifetime): void
    {
        $this->addAccessTokenRevokedMark
        (
            $access_token_db->getValue(),
            max($mark_lifetime, $access_token_db->getRemainingLifetime())
        );
    }

    /**
     * Marks an access token as revoked, drops it from the cache and removes it (not flushed: the caller's
     * transaction does it).
     * @param AccessTokenDB $access_token_db
     * @param int $mark_lifetime see getAccessTokenRevokedMarkLifetime
     */
    private function deleteRevokedAccessToken(AccessTokenDB $access_token_db, int $mark_lifetime): void
    {
        $hashed_value = $access_token_db->getValue();

        // mark first, then delete the cache entry: a read that misses the cache while the transaction is open
        // still finds the row, and its conditional store must find the mark (see storeAccessTokenDBOnCache)
        $this->markAccessTokenDBAsRevoked($access_token_db, $mark_lifetime);

        //delete from cache
        $this->cache_service->delete($hashed_value);
        $this->cache_service->deleteMemberSet
        (
            $access_token_db->getClient()->getClientId() . TokenService::ClientAccessTokenPrefixList,
            $hashed_value
        );

        //check on DB... and delete it
        $this->access_token_repository->delete($access_token_db);
    }

    /**
     * @param string $at_hash
     */
    public function markAccessTokenAsVoid($at_hash)
    {
        $this->cache_service->addSingleValue
        (
            'access.token:void:' . $at_hash,
            'access.token:void:' . $at_hash,
            $this->configuration_service->getConfigValue('OAuth2.AccessToken.Void.Lifetime')
        );
    }

    /**
     * @param string $rt_hash
     */
    public function markRefreshTokenAsRevoked($rt_hash)
    {
        $this->cache_service->addSingleValue
        (
            'refresh.token:revoked:' . $rt_hash,
            'refresh.token:revoked:' . $rt_hash,
            $this->configuration_service->getConfigValue('OAuth2.RefreshToken.Revoked.Lifetime')
        );
    }

    /**
     * @param string $at_hash
     * @return bool
     */
    public function isAccessTokenRevoked($at_hash)
    {
        return $this->cache_service->exists($this->getAccessTokenRevokedKey($at_hash));
    }

    /**
     * @param string $at_hash
     * @return string the cache key of the mark of a revoked access token
     */
    private function getAccessTokenRevokedKey($at_hash): string
    {
        return 'access.token:revoked:' . $at_hash;
    }

    /**
     * @param string $at_hash
     * @return bool
     */
    public function isAccessTokenVoid($at_hash)
    {
        return $this->cache_service->exists('access.token:void:' . $at_hash);
    }

    /**
     * @param string $rt_hash
     * @return bool
     */
    public function isRefreshTokenRevoked($rt_hash)
    {
        return $this->cache_service->exists('refresh.token:revoked:' . $rt_hash);
    }

    /**
     * Mark a given refresh token as void
     * @param string $value
     * @param bool $is_hashed
     * @parama User $current_user
     * @return bool
     */
    public function invalidateRefreshToken(string $value, bool $is_hashed = false, ?User $current_user = null)
    {
        return $this->tx_service->transaction(function () use ($value, $is_hashed, $current_user) {
            $hashed_value = !$is_hashed ? Hash::compute('sha256', $value) : $value;
            Log::debug(sprintf("TokenService::invalidateRefreshToken hash %s", $hashed_value));
            // under the row lock the refresh token grant takes: a refresh of this token running now commits
            // before it is voided. When the client does not rotate, the access tokens that refresh issued are
            // linked to this token, so they are found and revoked afterwards. Limit: with the rotate refresh
            // token policy the refresh moves its new access token to the new refresh token, and nothing links
            // that one to this token, so it (and its access token) stay valid: the same result as revoking an
            // already rotated token (revoking the tokens of the user or of the client does cover it)
            $refresh_token = $this->refresh_token_repository->getByValueForUpdate($hashed_value);
            if (is_null($refresh_token)) {
                Log::debug(sprintf("TokenService::invalidateRefreshToken refresh token hash %s not found", $hashed_value));
                return false;
            }
            if (!is_null($current_user) && !$current_user->belongToGroup(IGroupSlugs::SuperAdminGroup) && $refresh_token->hasOwner() && $refresh_token->getOwnerId() != $current_user->getId()) {
                throw new ValidationException(sprintf("Refresh Token does not belong to user id %s.", $current_user->getId()));
            }

            $refresh_token->setVoid();
            $this->refresh_token_repository->add($refresh_token);
            return true;
        });


    }

    /**
     * Revokes a give refresh token and all related access tokens.
     * It does not follow a rotation: with the rotate refresh token policy the refresh token that replaced this
     * one (and its access tokens) stays valid, also when the refresh was running while this revocation waited
     * for it (see invalidateRefreshToken). Voiding the whole family needs the new refresh token to reference
     * the one it replaced.
     * @param $value
     * @param bool $is_hashed
     * @param User $current_user
     * @return mixed
     */
    public function revokeRefreshToken(string $value, bool $is_hashed = false, ?User $current_user = null)
    {
        return $this->tx_service->transaction(function () use ($value, $is_hashed, $current_user) {
            Log::debug(sprintf("TokenService::revokeRefreshToken hash %s", !$is_hashed ? Hash::compute('sha256', $value) : $value));
            $res = $this->invalidateRefreshToken($value, $is_hashed, $current_user);
            return $res && $this->clearAccessTokensForRefreshToken($value, $is_hashed);
        });

    }

    /**
     * Revokes all access tokens for a give refresh token
     * @param string $value refresh token value
     * @param bool $is_hashed
     * @return bool|void
     */
    public function clearAccessTokensForRefreshToken($value, $is_hashed = false)
    {

        $hashed_value = !$is_hashed ? Hash::compute('sha256', $value) : $value;

        Log::debug(sprintf("TokenService::clearAccessTokensForRefreshToken hash %s", $hashed_value));

        $refresh_token_db = $this->refresh_token_repository->getByValue($hashed_value);

        if (!is_null($refresh_token_db)) {

            Log::debug
            (
                sprintf
                (
                    "TokenService::clearAccessTokensForRefreshToken refresh token %s found",
                    $refresh_token_db->getId()
                )
            );

            $access_tokens_db = $this->access_token_repository->getByRefreshToken($refresh_token_db->getId());

            if (count($access_tokens_db) == 0) {
                Log::debug
                (
                    sprintf
                    (
                        "TokenService::clearAccessTokensForRefreshToken no access tokens found for refresh token %s",
                        $refresh_token_db->getId()
                    )
                );
                return false;
            }

            foreach ($access_tokens_db as $access_token_db) {

                Log::debug(sprintf("TokenService::clearAccessTokensForRefreshToken revoking access token %s", $access_token_db->getId()));

                $this->revokeAccessToken($access_token_db->getValue(), true);
            }
        }

        return true;

    }

    /**
     * @param string $client_id
     * @param AccessToken|null $access_token
     * @param string|null $nonce
     * @param AuthorizationCode|null $auth_code
     * @return IBasicJWT
     * @throws AbsentClientException
     * @throws AbsentCurrentUserException
     * @throws ConfigurationException
     * @throws InvalidClientCredentials
     * @throws \jwt\exceptions\ClaimAlreadyExistsException
     */
    /**
     * The id_token of a code exchange that issues no access token: nothing else checks the owner again for it,
     * so it is built under the row lock of the owner, like the tokens that are stored.
     * @param AuthorizationCode $auth_code
     * @return IBasicJWT
     * @throws InvalidGrantTypeException
     */
    public function createIdTokenFromAuthorizationCode(AuthorizationCode $auth_code): IBasicJWT
    {
        return $this->tx_service->transaction(function () use ($auth_code) {
            $user_id = $auth_code->getUserId();
            $owner = $this->lockActiveOwner
            (
                is_null($user_id) ? null : intval($user_id),
                "Owner of authorization code is not active."
            );
            $this->checkAuthorizationCodeNotRevokedByLock($owner, $auth_code);

            return $this->createIdToken($auth_code->getClientId(), null, $auth_code->getNonce());
        });
    }

    public function createIdToken
    (
        string             $client_id,
        AccessToken        $access_token = null,
        ?string            $nonce = null,
        ?AuthorizationCode $auth_code = null
    ): IBasicJWT
    {
        Log::debug(sprintf("TokenService::createIdToken client id is %s", $client_id));

        $issuer = $this->configuration_service->getSiteUrl();
        if (empty($issuer)) throw new ConfigurationException('Missing IDP URL.');

        $client = $this->client_repository->getClientById($client_id);
        // the admin form bounds this value, but it can also come from the server.OAuth2_IdToken_Lifetime
        // default (env): never issue an id_token that outlives the logout revocation markers (AuthService)
        $id_token_lifetime = min(
            intval($this->configuration_service->getConfigValue('OAuth2.IdToken.Lifetime')),
            OAuth2Protocol::MaxIdTokenLifetime
        );

        if (is_null($client)) {
            throw new AbsentClientException
            (
                sprintf
                (
                    "Client id %d does not exists.",
                    $client_id
                )
            );
        }

        $user = $this->auth_service->getCurrentUser();

        if (is_null($user)) {
            $user_id = $this->principal_service->get()->getUserId();
            Log::debug(sprintf("TokenService::createIdToken user id is %s from principal service", $user_id));
            $user = $this->auth_service->getUserById($user_id);
        }

        if (is_null($user) && !is_null($access_token)) {
            $user_id = $access_token->getUserId();
            Log::debug(sprintf("TokenService::createIdToken user id is %s from access token", $user_id));
            $user = $this->auth_service->getUserById($user_id);
        }

        if (is_null($user))
            throw new AbsentCurrentUserException;

        if (!$user instanceof User)
            throw new AbsentCurrentUserException;

        // build claim set
        $epoch_now = time();

        $jti = $this->auth_service->generateJTI($client_id, $id_token_lifetime);

        $claim_set = new JWTClaimSet
        (
            $iss = new StringOrURI($issuer),
            $sub = new StringOrURI
            (
                $this->auth_service->wrapUserId
                (
                    $user->getId(),
                    $client
                )
            ),
            $aud = new StringOrURI($client_id),
            $iat = new NumericDate($epoch_now),
            $exp = new NumericDate($epoch_now + $id_token_lifetime),
            $jti = new JsonValue($jti)
        );

        // custom user info custom claims

        UserService::populateProfileClaims($claim_set, $user);
        UserService::populateAddressClaims($claim_set, $user);
        UserService::populateEmailClaims($claim_set, $user);

        if (!empty($nonce))
            $claim_set->addClaim(new JWTClaim(OAuth2Protocol::OAuth2Protocol_Nonce, new StringOrURI($nonce)));

        $id_token_response_info = $client->getIdTokenResponseInfo();
        $sig_alg = $id_token_response_info->getSigningAlgorithm();

        if (!is_null($sig_alg) && !is_null($access_token))
            $this->buildAccessTokenHashClaim($access_token, $sig_alg, $claim_set);

        if (!is_null($sig_alg) && !is_null($auth_code))
            $this->buildAuthCodeHashClaim($auth_code, $sig_alg, $claim_set);

        // auth_time claim
        $this->buildAuthTimeClaim($claim_set);

        return $this->id_token_builder->buildJWT($claim_set, $id_token_response_info, $client);
    }

    /**
     * @param AccessToken $access_token
     * @param HashFunctionAlgorithm $hashing_alg
     * @param JWTClaimSet $claim_set
     * @return JWTClaimSet
     * @throws InvalidClientCredentials
     * @throws \jwt\exceptions\ClaimAlreadyExistsException
     */
    private function buildAccessTokenHashClaim
    (
        AccessToken           $access_token,
        HashFunctionAlgorithm $hashing_alg,
        JWTClaimSet           $claim_set
    )
    {
        $at = $access_token->getValue();
        $at_len = $hashing_alg->getHashKeyLen() / 2;
        $encoder = new Base64UrlRepresentation();

        if ($at_len > ByteUtil::bitLength(strlen($at)))
            throw new InvalidClientCredentials('invalid access token length!.');

        $claim_set->addClaim
        (
            new JWTClaim
            (
                OAuth2Protocol::OAuth2Protocol_AccessToken_Hash,
                new JsonValue
                (
                    $encoder->encode
                    (
                        substr
                        (
                            hash
                            (
                                $hashing_alg->getHashingAlgorithm(),
                                $at,
                                true
                            ),
                            0,
                            $at_len / 8
                        )
                    )
                )
            )
        );

        return $claim_set;
    }

    /**
     * @param AuthorizationCode $auth_code
     * @param HashFunctionAlgorithm $hashing_alg
     * @param JWTClaimSet $claim_set
     * @return JWTClaimSet
     * @throws InvalidClientCredentials
     * @throws \jwt\exceptions\ClaimAlreadyExistsException
     */
    private function buildAuthCodeHashClaim
    (
        AuthorizationCode     $auth_code,
        HashFunctionAlgorithm $hashing_alg,
        JWTClaimSet           $claim_set
    )
    {

        $ac = $auth_code->getValue();
        $ac_len = $hashing_alg->getHashKeyLen() / 2;
        $encoder = new Base64UrlRepresentation();

        if ($ac_len > ByteUtil::bitLength(strlen($ac)))
            throw new InvalidClientCredentials('invalid auth code length!.');

        $claim_set->addClaim
        (
            new JWTClaim
            (
                OAuth2Protocol::OAuth2Protocol_AuthCode_Hash,
                new JsonValue
                (
                    $encoder->encode
                    (
                        substr
                        (
                            hash
                            (
                                $hashing_alg->getHashingAlgorithm(),
                                $ac,
                                true
                            ),
                            0,
                            $ac_len / 8
                        )
                    )
                )
            )
        );

        return $claim_set;
    }

    private function buildAuthTimeClaim(JWTClaimSet $claim_set)
    {
        if ($this->security_context_service->get()->isAuthTimeRequired()) {
            $claim_set->addClaim
            (
                new JWTClaim
                (
                    OAuth2Protocol::OAuth2Protocol_AuthTime,
                    new JsonValue
                    (
                        $this->principal_service->get()->getAuthTime()
                    )
                )
            );
        }
    }

    /**
     * @param AuthorizationCode $auth_code
     * @return AccessToken|null
     */
    public function getAccessTokenByAuthCode(AuthorizationCode $auth_code)
    {
        $auth_code_value = Hash::compute('sha256', $auth_code->getValue());
        $db_access_token = $this->access_token_repository->getByAuthCode($auth_code_value);
        if (is_null($db_access_token)) return null;
        return $this->getAccessToken($db_access_token->getValue(), true);
    }

    /**
     * @param OAuth2PasswordlessAuthenticationRequest $request
     * @param Client|null $client
     * @return OAuth2OTP
     * @throws Exception
     */
    public function createOTPFromRequest(OAuth2PasswordlessAuthenticationRequest $request, ?Client $client): OAuth2OTP
    {

        $otp = $this->tx_service->transaction(function () use ($request, $client) {
            $otp = OTPFactory::buildFromRequest($request, $this->identifier_generator, $client);

            if (is_null($client)) {
                $this->otp_repository->add($otp);
            }

            $user = $this->auth_service->getUserByUsername($otp->getUserName());
            if (!is_null($user)) {
                Log::debug
                (
                    sprintf
                    (
                        "TokenService::createOTPFromRequest requested OTP for existent user %s (%s)",
                        $user->getEmail(),
                        $user->getId()
                    )
                );
                AddUserAction::dispatch($user->getId(), IPHelper::getUserIp(), "Requested OTP");
                if (!$user->isActive())
                    throw new ValidationException
                    (
                        sprintf
                        (
                            "Your user account is currently locked. Please <a href='mailto:%s'>contact support</a> for further assistance.",
                            Config::get("app.help_email")
                        )
                    );
            }
            return $otp;
        });

        return $this->tx_service->transaction(function () use ($otp) {
            // create channel and value to send ( depending on connection and send params )
            OTPChannelStrategyFactory::build($otp->getConnection())->send
            (
                OTPTypeBuilderStrategyFactory::build($otp->getSend()),
                $otp
            );

            return $otp;
        });

    }

    /**
     * @param array $payload
     * @param Client|null $client
     * @param int|null $lifetime_override seconds; overrides the client/global OTP lifetime when given
     * @return OAuth2OTP
     * @throws Exception
     */
    public function createOTPFromPayload(array $payload, ?Client $client, ?int $lifetime_override = null, string $purpose = OAuth2OTP::PurposePasswordless): OAuth2OTP
    {

        $otp = $this->tx_service->transaction(function () use ($payload, $client, $lifetime_override, $purpose) {

            if (!is_null($client)) {
                // loaded again inside the transaction: after a retry the one the caller passed belongs
                // to the entity manager that was discarded, and the code added to it would not be stored
                $client = $this->client_repository->getById($client->getId());
                if (is_null($client)) throw new EntityNotFoundException('Client not found.');
            }

            $otp = OTPFactory::buildFromPayload($payload, $this->identifier_generator, $client, $lifetime_override);
            $otp->setPurpose($purpose);

            $user = $this->auth_service->getUserByUsername($otp->getUserName());
            if (!is_null($user)) {
                Log::debug
                (
                    sprintf
                    (
                        "TokenService::createOTPFromPayload requested OTP for existent user %s (%s)",
                        $user->getEmail(),
                        $user->getId()
                    )
                );
                AddUserAction::dispatch($user->getId(), IPHelper::getUserIp(), "Requested OTP");
                if (!$user->isActive())
                    throw new ValidationException
                    (
                        sprintf
                        (
                            "Your user account is currently locked. Please <a href='mailto:%s'>contact support</a> for further assistance.",
                            Config::get("app.help_email")
                        )
                    );
            }
            if (is_null($client)) {
                $this->otp_repository->add($otp);
            }

            return $otp;
        });

        return $this->tx_service->transaction(function () use ($otp) {
            // create channel and value to send ( depending on connection and send params )
            OTPChannelStrategyFactory::build($otp->getConnection())->send
            (
                OTPTypeBuilderStrategyFactory::build($otp->getSend()),
                $otp
            );

            return $otp;
        });

    }


    /**
     * @param OAuth2OTP $otp
     * @param Client|null $client
     * @return AccessToken
     * @throws Exception
     */
    public function createAccessTokenFromOTP(OAuth2OTP &$otp, ?Client $client): AccessToken
    {

        try {
            $otp = $this->auth_service->loginWithOTP($otp, $client);
            // build current audience ...
            $audience = $this->scope_service->getStrAudienceByScopeNames
            (
                explode
                (
                    OAuth2Protocol::OAuth2Protocol_Scope_Delimiter,
                    $otp->getScope()
                )
            );

            $access_token = $this->identifier_generator->generate
            (
                AccessToken::createFromOTP
                (
                    $otp,
                    !is_null($client) ? $client->getClientId() : null,
                    $audience,
                    $this->configuration_service->getConfigValue('OAuth2.AccessToken.Lifetime')
                )
            );

            $client_id = !is_null($client) ? $client->getClientId() : null;

            return $this->issueInTransaction(function () use ($access_token, $client_id) {
                // loaded here: a retried attempt runs on a new entity manager, and a client loaded
                // outside the transaction would be detached from it
                $client = is_null($client_id) ? null : $this->client_repository->getClientById($client_id);

                // TODO; move to a factory
                $value = $access_token->getValue();
                $hashed_value = Hash::compute('sha256', $value);

                $access_token_db = new AccessTokenDB();
                $access_token_db->setValue($hashed_value);
                $access_token_db->setFromIp($this->ip_helper->getCurrentUserIpAddress());
                $access_token_db->setLifetime($access_token->getLifetime());
                $access_token_db->setScope($access_token->getScope());
                $access_token_db->setAudience($access_token->getAudience());
                $access_token_db->setClient($client);
                // loginWithOTP checked the user before this transaction: check it again under the lock
                $owner = $this->lockActiveOwner
                (
                    $this->auth_service->getCurrentUser()->getId(),
                    "User is not active.",
                    InvalidOTPException::class
                );
                $access_token_db->setOwner($owner);

                $this->access_token_repository->add($access_token_db, true);

                //check if use refresh tokens...

                if
                (
                    $client->useRefreshToken() &&
                    $client->isPasswordlessEnabled() &&
                    str_contains($access_token->getScope(), OAuth2Protocol::OfflineAccess_Scope)
                ) {
                    Log::debug('TokenService::createAccessTokenFromOTP creating refresh token ...');
                    $this->createRefreshToken($access_token);
                }

                $this->storesAccessTokenOnCache($access_token);
                // stores brand new access token hash value on a set by client id...
                {
                    if (!is_null($client))
                        $this->cache_service->addMemberSet($client->getClientId() . TokenService::ClientAccessTokenPrefixList, $hashed_value);

                    $this->cache_service->incCounter
                    (
                        $client->getClientId() . TokenService::ClientAccessTokensQty,
                        TokenService::ClientAccessTokensQtyLifetime
                    );
                }

                return $access_token;
            });
        } catch (AuthenticationException $ex) {
            throw new InvalidOTPException($ex->getMessage());
        }
    }

    /**
     * @param OAuth2OTP $otp
     * @param Client $client
     * @return bool
     * @throws Exception
     */
    public function canCreateAccessTokenFromOTP(OAuth2OTP &$otp, Client $client): bool
    {
        return $this->tx_service->transaction(function () use ($otp, $client) {
            Log::debug
            (
                sprintf
                (
                    "TokenService::canCreateAccessTokenFromOTP otp %s user %s client %s",
                    $otp->getValue(),
                    $otp->getUserName(),
                    !is_null($client) ? $client->getClientId() : 'null'
                )
            );

            $user = $this->auth_service->getUserByUsername($otp->getUserName());
            if (is_null($user))
                return true;

            return $this->canCreateAccessToken($user, $client);
        });
    }

    /**
     * @param User $user
     * @param Client $client
     * @return bool
     * @throws \Exception
     */
    public function canCreateAccessToken(User $user, Client $client): bool
    {
        return $this->tx_service->transaction(function () use ($user, $client) {
            Log::debug(sprintf("TokenService::canCreateAccessToken user %s client %s", $user->getId(), $client->getClientId()));
            if (!$client->isLimitingAllowedSessionsPerUser()) return true;

            $current_access_token_qty = $this->access_token_repository->getValidCountByUserIdAndClientIdentifier
            (
                $user->getId(),
                $client->getId()
            );

            Log::debug(sprintf("TokenService::canCreateAccessToken current access token qty %d", $current_access_token_qty));

            if ($current_access_token_qty >= $client->getMaxAllowedUserSessions()) {
                Log::debug(sprintf("TokenService::canCreateAccessToken max allowed user sessions reached %d", $client->getMaxAllowedUserSessions()));
                return false;
            }

            return true;
        });
    }
}