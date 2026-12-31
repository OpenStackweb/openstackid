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

use App\Events\OAuth2ClientLocked;
use App\libs\Utils\URLUtils;
use App\Models\OAuth2\Factories\ClientFactory;
use App\Services\AbstractService;
use Auth\Repositories\IUserRepository;
use Auth\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Input;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Request;
use Models\OAuth2\ApiScope;
use Models\OAuth2\Client;
use models\utils\IEntity;
use OAuth2\Exceptions\InvalidClientAuthMethodException;
use OAuth2\Exceptions\MissingClientAuthorizationInfo;
use OAuth2\Models\ClientAssertionAuthenticationContext;
use OAuth2\Models\ClientAuthenticationContext;
use OAuth2\Models\ClientCredentialsAuthenticationContext;
use OAuth2\Models\IClient;
use OAuth2\OAuth2Protocol;
use OAuth2\Repositories\IApiScopeRepository;
use OAuth2\Repositories\IClientRepository;
use OAuth2\Services\IApiScopeService;
use OAuth2\Services\IClientCredentialGenerator;
use OAuth2\Services\IClientService;
use models\exceptions\ValidationException;
use libs\utils\ITransactionService;
use models\exceptions\EntityNotFoundException;
use Utils\Exceptions\UnacquiredLockException;
use Utils\Http\HttpUtils;
use Utils\Services\IAuthService;
use Utils\Services\ILockManagerService;
use Utils\Services\IServerConfigurationService;
use Closure;
/**
 * Class ClientService
 * @package Services\OAuth2
 */
final class ClientService extends AbstractService implements IClientService
{
    /**
     * SHORTCUT: a single global lock name serializes ALL Native client create()/update() calls that
     * touch a custom URI scheme, not just the ones that would actually collide on the same scheme -
     * acceptable given self-service client registration is low-throughput. Upgrade trigger: move to
     * per-scheme locks (sorted acquisition order to avoid deadlock) if native client registration
     * volume makes this a bottleneck.
     */
    const NATIVE_CUSTOM_SCHEME_REGISTRATION_LOCK = 'client.native.custom_scheme.registration';

    /**
     * seconds - long enough to cover one create()/update() transaction, short enough that a crashed
     * request doesn't block native client scheme registration for long.
     */
    const NATIVE_CUSTOM_SCHEME_REGISTRATION_LOCK_LIFETIME = 30;

    /**
     * Single source of truth for which payload fields carry Native-client custom URI schemes - shared by
     * assertNativeCustomSchemesAllowed() (what to validate) and payloadTouchesNativeCustomSchemeFields()
     * (whether the TOCTOU lock is worth taking). Keeping both reads from one list means they can't drift:
     * a field that stops needing validation automatically stops needing the lock too.
     */
    const NATIVE_CUSTOM_SCHEME_URI_FIELDS = ['redirect_uris', 'allowed_origins', 'post_logout_redirect_uris'];

    /**
     * @var IAuthService
     */
    private $auth_service;
    /**
     * @var IApiScopeService
     */
    private $scope_service;
    /**
     * @var IUserRepository
     */
    private $user_repository;
    /**
     * @var IClientCredentialGenerator
     */
    private $client_credential_generator;

    /**
     * @var IClientRepository
     */
    private $client_repository;

    /**
     * @var IApiScopeRepository
     */
    private $scope_repository;

    /**
     * @var ILockManagerService
     */
    private $lock_manager_service;

    /**
     * @var IServerConfigurationService
     */
    private $configuration_service;

    /**
     * ClientService constructor.
     * @param IUserRepository $user_repository
     * @param IClientRepository $client_repository
     * @param IAuthService $auth_service
     * @param IApiScopeService $scope_service
     * @param IClientCredentialGenerator $client_credential_generator
     * @param IApiScopeRepository $scope_repository
     * @param ITransactionService $tx_service
     * @param ILockManagerService $lock_manager_service
     * @param IServerConfigurationService $configuration_service
     */
    public function __construct
    (
        IUserRepository             $user_repository,
        IClientRepository           $client_repository,
        IAuthService                $auth_service,
        IApiScopeService            $scope_service,
        IClientCredentialGenerator  $client_credential_generator,
        IApiScopeRepository         $scope_repository,
        ITransactionService         $tx_service,
        ILockManagerService         $lock_manager_service,
        IServerConfigurationService $configuration_service
    )
    {
        parent::__construct($tx_service);
        $this->configuration_service       = $configuration_service;
        $this->auth_service                = $auth_service;
        $this->user_repository             = $user_repository;
        $this->scope_service               = $scope_service;
        $this->client_credential_generator = $client_credential_generator;
        $this->client_repository           = $client_repository;
        $this->scope_repository            = $scope_repository;
        $this->lock_manager_service        = $lock_manager_service;
    }

    /**
     * Closes the TOCTOU race in IClientRepository::hasCustomSchemeRegisteredOnAnotherClientThan():
     * without this, two concurrent create()/update() calls can both pass the "is this scheme already
     * registered" uniqueness check before either transaction commits, letting two different clients
     * claim the same custom scheme - defeating the OS-level interception-prevention guarantee the
     * uniqueness check exists for.
     *
     * @param Closure $fn
     * @return IEntity
     * @throws ValidationException
     */
    private function withNativeCustomSchemeLock(Closure $fn): IEntity
    {
        try {
            return $this->lock_manager_service->lock(
                self::NATIVE_CUSTOM_SCHEME_REGISTRATION_LOCK,
                $fn,
                self::NATIVE_CUSTOM_SCHEME_REGISTRATION_LOCK_LIFETIME
            );
        } catch (UnacquiredLockException $ex) {
            throw new ValidationException('another native client custom URI scheme registration is in progress, please retry.');
        }
    }

    /**
     * Gates the TOCTOU lock to payloads that actually register a custom URI scheme. A Native client
     * write that doesn't touch redirect_uris/allowed_origins/post_logout_redirect_uris (e.g. renaming
     * app_name) never calls hasCustomSchemeRegisteredOnAnotherClientThan(), so there is no race to close
     * and no reason to serialize it behind every other tenant's scheme registration.
     *
     * @param array $payload
     * @return bool
     */
    private function payloadTouchesNativeCustomSchemeFields(array $payload): bool
    {
        foreach (self::NATIVE_CUSTOM_SCHEME_URI_FIELDS as $field) {
            if (!empty($payload[$field])) return true;
        }
        return false;
    }


    /**
     * Clients in possession of a client password MAY use the HTTP Basic
     * authentication scheme as defined in [RFC2617] to authenticate with
     * the authorization server
     * Alternatively, the authorization server MAY support including the
     * client credentials in the request-body using the following
     * parameters:
     * implementation of @see http://tools.ietf.org/html/rfc6749#section-2.3.1
     * implementation of @see http://openid.net/specs/openid-connect-core-1_0.html#ClientAuthentication
     * @throws InvalidClientAuthMethodException
     * @throws MissingClientAuthorizationInfo
     * @return ClientAuthenticationContext
     */
    public function getCurrentClientAuthInfo()
    {

        if
        (
            Request::has(OAuth2Protocol::OAuth2Protocol_ClientAssertionType) &&
            Request::has(OAuth2Protocol::OAuth2Protocol_ClientAssertion)
        )
        {
            Log::debug
            (
                sprintf
                (
                    "ClientService::getCurrentClientAuthInfo params %s - %s present",
                    OAuth2Protocol::OAuth2Protocol_ClientAssertionType,
                    OAuth2Protocol::OAuth2Protocol_ClientAssertion
                )
            );

            return new ClientAssertionAuthenticationContext
            (
                Request::input(OAuth2Protocol::OAuth2Protocol_ClientAssertionType, ''),
                Request::input(OAuth2Protocol::OAuth2Protocol_ClientAssertion, '')
            );
        }


        if(Request::hasHeader('Authorization'))
        {

            Log::debug
            (
                "ClientService::getCurrentClientAuthInfo Authorization Header present"
            );

            $auth_header = Request::header('Authorization');
            $auth_header = trim($auth_header);
            $auth_header = explode(' ', $auth_header);

            if (!is_array($auth_header) || count($auth_header) < 2)
            {
                throw new MissingClientAuthorizationInfo('Wrong Authorization header format.');
            }

            $auth_header_content = $auth_header[1];
            $auth_header_content = base64_decode($auth_header_content);
            $auth_header_content = explode(':', $auth_header_content);

            if (!is_array($auth_header_content) || count($auth_header_content) !== 2)
            {
                throw new MissingClientAuthorizationInfo('Wrong Authorization header format.');
            }

            Log::debug
            (
                sprintf
                (
                    "ClientService::getCurrentClientAuthInfo client id %s - client secret %s",
                    $auth_header_content[0],
                    $auth_header_content[1]
                )
            );

            return new ClientCredentialsAuthenticationContext
            (
                urldecode($auth_header_content[0]),
                urldecode($auth_header_content[1]),
                OAuth2Protocol::TokenEndpoint_AuthMethod_ClientSecretBasic
            );
        }

        if(Request::has(OAuth2Protocol::OAuth2Protocol_ClientId))
        {
            Log::debug
            (
                sprintf
                (
                    "ClientService::getCurrentClientAuthInfo params %s - %s present",
                    OAuth2Protocol::OAuth2Protocol_ClientId,
                    OAuth2Protocol::OAuth2Protocol_ClientSecret
                )
            );

            $client_secret = null;
            $auth_type = OAuth2Protocol::TokenEndpoint_AuthMethod_None;

            if(Request::has(OAuth2Protocol::OAuth2Protocol_ClientSecret)){
                $client_secret =  urldecode(Request::input(OAuth2Protocol::OAuth2Protocol_ClientSecret, ''));
                $auth_type = OAuth2Protocol::TokenEndpoint_AuthMethod_ClientSecretPost;
            }

            return new ClientCredentialsAuthenticationContext
            (
                urldecode(Request::input(OAuth2Protocol::OAuth2Protocol_ClientId, '')),
                $client_secret,
                $auth_type
            );
        }

        throw new InvalidClientAuthMethodException;
    }

    /**
     * Native clients may register genuine custom app URI schemes (e.g. myapp://, com.example.app://) in
     * redirect_uris, allowed_origins, and post_logout_redirect_uris. They may NOT register plain http://
     * outside the RFC 8252 loopback carve-out, nor dangerous/launch pseudo-schemes (javascript:, data:,
     * intent:, ...): redirect_uris carries the authorization code, and the other two fields become live
     * 302 redirect targets at end-session. See IClient::DISALLOWED_NATIVE_URI_SCHEMES for the deny-list
     * (shared with the runtime allow-gates in Client::isUriAllowed/isPostLogoutUriAllowed). Also enforces
     * cross-client scheme uniqueness: a scheme claimed by another client in any of these fields creates the
     * same OS-level interception risk regardless of which field either client used it in.
     *
     * @param array $payload
     * @param int $exclude_client_id the client being written; -1 (never a real id) when creating a new one
     * @throws ValidationException
     */
    private function assertNativeCustomSchemesAllowed(array $payload, int $exclude_client_id = -1): void
    {
        foreach (self::NATIVE_CUSTOM_SCHEME_URI_FIELDS as $field) {
            if (empty($payload[$field])) continue;
            foreach (explode(',', $payload[$field]) as $uri) {
                $parts = @parse_url(trim($uri));
                if (!isset($parts['scheme'])) {
                    throw new ValidationException(sprintf('invalid scheme on %s uri.', $field));
                }
                $scheme = strtolower($parts['scheme']);
                if (Client::isDisallowedNativeUriScheme($scheme, $parts['host'] ?? null)) {
                    throw new ValidationException(sprintf('scheme %s:// is not allowed.', $scheme));
                }
                // write/runtime symmetry: if the runtime matcher cannot canonicalize the value
                // (URLUtils::canonicalizeForMatch - requires an authority or a rooted path), it can
                // never match a redirect, so storing it would create a silently dead registration.
                // Rejects opaque URIs like "com.example.app:oauth2redirect" (the one-character typo
                // of the RFC 8252 SS7.1 form) with a clear 412 at registration time instead.
                if (is_null(URLUtils::canonicalizeForMatch(trim($uri)))) {
                    throw new ValidationException(sprintf('uri %s on %s is not an acceptable redirect location - use scheme://host/... or scheme:/path.', trim($uri), $field));
                }
                if (HttpUtils::isCustomSchema($scheme)
                    && $this->client_repository->hasCustomSchemeRegisteredOnAnotherClientThan($exclude_client_id, $scheme)) {
                    throw new ValidationException(sprintf('schema %s:// already registered for another client.', $scheme));
                }
            }
        }
    }

    /**
     * Validates a per client refresh token lifetime override. Only checked when the payload carries the
     * field AND it changes the stored value: the console resends the current value on every save, and an
     * unrelated edit must not be blocked because of a value that was stored earlier (or by someone else).
     *
     * - A finite value shorter than the access token lifetime makes still-valid access tokens fail
     *   introspection (invalid_grant) as soon as their refresh token expires, because the linked refresh
     *   token is reloaded on every access token lookup and an expired one is rejected the same way a
     *   revoked one is. Until expiry and invalidation are told apart, 0 (never expires) or a value >=
     *   OAuth2.AccessToken.Lifetime are the only safe overrides.
     * - The global OAuth2.RefreshToken.Lifetime is a server admin policy. When it is finite, a user that
     *   is not a server admin can only choose a value in (0, global]: 0 (never expires) and longer
     *   lifetimes would let a client owner opt out of it. null (inherit the global) is always allowed.
     * - When the access token lifetime is 0 (never expires) no finite refresh token lifetime is safe: the
     *   access token would outlive its refresh token and then fail introspection.
     *
     * The server lifetimes are read by the caller BEFORE it touches the managed Client, see
     * getRefreshTokenLifetimePolicy().
     * @param Client $client client already holding the new value
     * @param array $payload
     * @param int|null $previous_value value stored before this request (null on create)
     * @param User|null $user user making the change
     * @param array|null $policy result of getRefreshTokenLifetimePolicy(), null when the payload does not carry the field
     * @throws ValidationException
     */
    private function assertRefreshTokenLifetimeAllowed(Client $client, array $payload, ?int $previous_value, ?User $user, ?array $policy): void
    {
        if (is_null($policy) || !array_key_exists('refresh_token_lifetime', $payload)) return;
        $value = $client->getRefreshTokenLifetime();
        if (is_null($value) || $value === $previous_value) return;

        $access_token_lifetime = $policy['access_token_lifetime'];
        if ($value !== 0 && ($access_token_lifetime === 0 || $value < $access_token_lifetime))
            throw new ValidationException
            (
                $access_token_lifetime === 0
                    ? 'refresh_token_lifetime must be 0 (never expires) while the access token lifetime is 0 (never expires).'
                    : sprintf
                    (
                        'refresh_token_lifetime must be 0 (never expires) or at least the access token lifetime (%s seconds).',
                        $access_token_lifetime
                    )
            );

        if (!is_null($user) && $user->isOpenIdServerAdmin()) return;

        $global_lifetime = $policy['refresh_token_lifetime'];
        if ($global_lifetime > 0 && ($value === 0 || $value > $global_lifetime))
            throw new ValidationException
            (
                sprintf
                (
                    'refresh_token_lifetime can not exceed the server refresh token lifetime (%s seconds); only server administrators can set 0 (never expires) or a longer value.',
                    $global_lifetime
                )
            );
    }

    /**
     * Reads the server lifetimes assertRefreshTokenLifetimeAllowed() compares against. getConfigValue() runs
     * inside tx_service->transaction(), which ends in $em->flush(): it must run BEFORE the managed Client is
     * populated, otherwise that flush pushes a not yet validated change through the UnitOfWork and a rejected
     * update leaves an audit entry and a stale second level cache entry behind.
     * @param array $payload
     * @return array|null null when the payload does not carry refresh_token_lifetime (nothing to validate)
     */
    private function getRefreshTokenLifetimePolicy(array $payload): ?array
    {
        if (!array_key_exists('refresh_token_lifetime', $payload)) return null;
        return [
            'access_token_lifetime'  => intval($this->configuration_service->getConfigValue('OAuth2.AccessToken.Lifetime')),
            'refresh_token_lifetime' => intval($this->configuration_service->getConfigValue('OAuth2.RefreshToken.Lifetime')),
        ];
    }

    /**
     * @param array $payload
     * @return IEntity
     * @throws \Exception
     */
    public function create(array $payload):IEntity
    {
        $do_create = function () use ($payload) {
            return $this->tx_service->transaction(function () use ($payload) {

                $current_user  = $this->loadCurrentUser();

                $app_name =  trim($payload['app_name']);

                if($this->client_repository->getByApplicationName($app_name) != null){
                    throw new ValidationException('there is already another application with that name, please choose another one.');
                }

                // same scheme deny-list + cross-client uniqueness rule update() enforces (only reachable
                // for native clients, where the runtime https gate is relaxed) - now covers redirect_uris too.
                if (($payload['application_type'] ?? null) === IClient::ApplicationType_Native) {
                    $this->assertNativeCustomSchemesAllowed($payload);
                }

                $refresh_token_lifetime_policy = $this->getRefreshTokenLifetimePolicy($payload);
                $client = ClientFactory::build($payload);
                $this->assertRefreshTokenLifetimeAllowed($client, $payload, null, $current_user, $refresh_token_lifetime_policy);
                $client = $this->client_credential_generator->generate($client);

                if(isset($payload['admin_users']) && is_array($payload['admin_users'])) {
                    $admin_users = $payload['admin_users'];
                    //add admin users
                    foreach ($admin_users as $user_id) {
                        $user = $this->user_repository->getById(intval($user_id));
                        if (is_null($user)) throw new EntityNotFoundException(sprintf('user %s not found.', $user_id));
                        if(!$user instanceof User) continue;
                        $client->addAdminUser($user);
                    }
                }

                $client->setOwner($current_user);

                $this->client_repository->add($client);

                return $client;
            });
        };

        if (($payload['application_type'] ?? null) === IClient::ApplicationType_Native
            && $this->payloadTouchesNativeCustomSchemeFields($payload)) {
            return $this->withNativeCustomSchemeLock($do_create);
        }

        return $do_create();
    }


    /**
     * @param int $id
     * @param array $payload
     * @return IEntity
     * @throws ValidationException
     * @throws EntityNotFoundException
     */
    public function update(int $id, array $payload):IEntity
    {
        $do_update = function () use ($id, $payload) {
            return $this->tx_service->transaction(function () use ($id, $payload) {

                $editing_user = $this->loadCurrentUser();

                $client = $this->client_repository->getById($id);

                if (is_null($client) || !$client instanceof Client) {
                    throw new EntityNotFoundException(sprintf('client id %s does not exists.', $id));
                }
                $app_name   = isset($payload['app_name']) ? trim($payload['app_name']) : null;
                if(!empty($app_name)) {
                    $old_client = $this->client_repository->getByApplicationName($app_name);
                    if(!is_null($old_client) && $old_client->getId() !== $client->getId())
                        throw new ValidationException('there is already another application with that name, please choose another one.');
                }
                $current_app_type = $client->getApplicationType();
                if($current_app_type !== $payload['application_type'])
                {
                    throw new ValidationException('application type does not match.');
                }

                $previous_refresh_token_lifetime = $client->getRefreshTokenLifetime();
                // read the server lifetimes while the client is still clean (see getRefreshTokenLifetimePolicy)
                $refresh_token_lifetime_policy = $this->getRefreshTokenLifetimePolicy($payload);
                ClientFactory::populate($client, $payload);
                $this->assertRefreshTokenLifetimeAllowed($client, $payload, $previous_refresh_token_lifetime, $editing_user, $refresh_token_lifetime_policy);

                // validate uris
                switch($client->getApplicationType()) {
                    case IClient::ApplicationType_Native: {
                        // redirect_uris, allowed_origins, and post_logout_redirect_uris all share the same
                        // scheme deny-list + cross-client uniqueness rule; assertNativeCustomSchemesAllowed
                        // validates whichever of the three are present in the payload.
                        $this->assertNativeCustomSchemesAllowed($payload, $id);
                    }
                    break;
                    case IClient::ApplicationType_Web_App:
                    case IClient::ApplicationType_JS_Client: {
                        if (isset($payload['redirect_uris'])){
                            if (!empty($payload['redirect_uris'])) {
                                $redirect_uris = explode(',', $payload['redirect_uris']);
                                foreach ($redirect_uris as $uri) {
                                    $uri = @parse_url($uri);
                                    if (!isset($uri['scheme'])) {
                                        throw new ValidationException('invalid scheme on redirect uri.');
                                    }
                                    if (!HttpUtils::isHttpsSchema($uri['scheme'])) {
                                        throw new ValidationException(sprintf('scheme %s:// is invalid.', $uri['scheme']));
                                    }
                                }
                            }
                        }
                        if($client->getApplicationType() === IClient::ApplicationType_JS_Client && isset($payload['allowed_origins']) &&!empty($payload['allowed_origins'])){
                            $allowed_origins = explode(',', $payload['allowed_origins']);
                            foreach ($allowed_origins as $uri) {
                                $uri = @parse_url($uri);
                                if (!isset($uri['scheme'])) {
                                    throw new ValidationException('invalid scheme on allowed origin uri.');
                                }
                                if (!HttpUtils::isHttpsSchema($uri['scheme'])) {
                                    throw new ValidationException(sprintf('scheme %s:// is invalid.', $uri['scheme']));
                                }
                            }
                        }
                    }
                        break;
                }

                // admin users are managed by the application owner only; delegated admins resend the
                // unchanged list on every save, so silently ignore it instead of failing the request
                if(isset($payload['admin_users']) && is_array($payload['admin_users']) && $client->isOwner($editing_user)) {
                    $admin_users = $payload['admin_users'];
                    //add admin users
                    $client->removeAllAdminUsers();
                    foreach ($admin_users as $user_id) {
                        $user = $this->user_repository->getById(intval($user_id));
                        if (is_null($user)) throw new EntityNotFoundException(sprintf('user %s not found.', $user_id));
                        if(!$user instanceof User) continue;
                        $client->addAdminUser($user);
                    }
                }

                $client->setEditedBy($editing_user);
                return $client;
            });
        };

        $client = ($payload['application_type'] ?? null) === IClient::ApplicationType_Native
            && $this->payloadTouchesNativeCustomSchemeFields($payload)
                ? $this->withNativeCustomSchemeLock($do_update)
                : $do_update();

        // grants load the client through a result cache (10 min TTL): evict it once the update is
        // committed (not inside the transaction, or a concurrent grant could repopulate it with the old row)
        if ($client instanceof Client)
            $this->client_repository->evictClientByIdCache($client->getClientId());

        return $client;
   }

    /**
     * @param int $id
     * @param int $scope_id
     * @return Client|null
     * @throws \Exception
     */
    public function addClientScope(int $id, int $scope_id):?Client
    {
        return $this->tx_service->transaction(function() use ($id, $scope_id){
            $client = $this->client_repository->getById($id);
            if (is_null($client) || !$client instanceof Client) {
                throw new EntityNotFoundException(sprintf("client id %s does not exists!", $id));
            }
            $owner = $client->getOwner();
            $scope = $this->scope_repository->getById($scope_id);
            if (is_null($scope) || !$scope instanceof ApiScope) {
                throw new EntityNotFoundException(sprintf("scope id %s does not exists!", $scope_id));
            }

            if($scope->isAssignedByGroups()) {
                if(!$owner->isGroupScopeAllowed($scope))
                    throw new ValidationException(sprintf('you cant assign to this client api scope %s', $scope_id));
            }

            if($scope->isSystem() && !$owner->canUseSystemScopes())
                throw new ValidationException(sprintf('you cant assign to this client api scope %s', $scope_id));

            $client->addScope($scope);
            $client->setEditedBy($this->loadCurrentUser());
            return $client;
        });
    }

    /**
     * @param $id
     * @param $scope_id
     * @return IClient
     * @throws EntityNotFoundException
     */
    public function deleteClientScope(int $id, int $scope_id):?Client
    {
        return $this->tx_service->transaction(function() use ($id, $scope_id){
            $client = $this->client_repository->getById($id);
            if (is_null($client) || !$client instanceof Client) {
                throw new EntityNotFoundException(sprintf("Client id %s does not exists.", $id));
            }
            $scope = $this->scope_repository->getById($scope_id);
            if (is_null($scope) || !$scope instanceof ApiScope) {
                throw new EntityNotFoundException(sprintf("Scope id %s does not exists.", $scope_id));
            }
            if($scope->getName() == OAuth2Protocol::OpenIdConnect_Scope){
                throw new ValidationException(sprintf("Scope %s can not be removed.",  OAuth2Protocol::OpenIdConnect_Scope));
            }
            if($scope->getName() == OAuth2Protocol::OfflineAccess_Scope && $client->canRequestRefreshTokens()){
                throw new ValidationException(sprintf("Scope %s can not be removed.",  OAuth2Protocol::OfflineAccess_Scope));
            }
            $client->removeScope($scope);
            $client->setEditedBy($this->loadCurrentUser());
            return $client;
        });

    }

    /**
     * @param int $id
     * @throws \Exception
     */
    public function delete(int $id):void
    {
         $this->tx_service->transaction(function () use ($id) {
            $client = $this->client_repository->getById($id);
            if (is_null($client) || !$client instanceof Client) {
                throw new EntityNotFoundException(sprintf("client id %s does not exists!", $id));
            }
            Event::dispatch('oauth2.client.delete', [$client->getClientId()]);
            $this->client_repository->delete($client);
        });
    }

    /**
     * @param int $id
     * @return Client|null
     * @throws \Exception
     */
    public function regenerateClientSecret(int $id):?Client
    {

        return $this->tx_service->transaction(function () use ($id)
        {
            $current_user = $this->loadCurrentUser();

            $client = $this->client_repository->getById($id);

            if (is_null($client) || !$client instanceof Client)
            {
                throw new EntityNotFoundException(sprintf("client id %d does not exists!.", $id));
            }

            if ($client->getClientType() != IClient::ClientType_Confidential)
            {
                throw new ValidationException
                (
                    sprintf
                    (
                        "client id %d is not confidential type!.",
                        $id
                    )
                );
            }

            $client = $this->client_credential_generator->generate($client, true);
            $client->setEditedBy($current_user);

            Event::dispatch('oauth2.client.regenerate.secret', array($client->getClientId()));

            return $client;
        });
    }

    /**
     * @param int $id
     * @return Client|null
     * @throws \Exception
     */
    public function lockClient(int $id):?Client
    {
        return $this->tx_service->transaction(function () use ($id) {

            $client = $this->client_repository->getById($id);
            if (is_null($client) || !$client instanceof Client) {
                throw new EntityNotFoundException($id, sprintf("client id %s does not exists!", $id));
            }
            $client->setLocked(true);
            $client->setEditedBy($this->loadCurrentUser());
            // its listener mails the owner: once the lock is committed, and only once
            $client_id = $client->getClientId();
            $this->tx_service->afterCommit(fn() => Event::dispatch(new OAuth2ClientLocked($client_id)));
            return $client;
        });

    }

    /**
     * @param int $id
     * @return bool
     * @throws EntityNotFoundException
     */
    public function unlockClient(int $id):?Client
    {
        return $this->tx_service->transaction(function () use ($id) {

            $client = $this->client_repository->getClientByIdentifier($id);
            if (is_null($client) || !$client instanceof Client) {
                throw new EntityNotFoundException($id, sprintf("client id %s does not exists!", $id));
            }
            $client->setLocked(false);
            $client->setEditedBy($this->loadCurrentUser());
            return $client;
        });

    }

    /**
     * @param int $id
     * @param bool $active
     * @return Client|null
     * @throws \Exception
     */
    public function activateClient(int $id, bool $active):?Client
    {

        return $this->tx_service->transaction(function () use ($id, $active) {

            $client = $this->client_repository->getClientByIdentifier($id);
            if (is_null($client) || !$client instanceof Client) {
                throw new EntityNotFoundException($id, sprintf("client id %s does not exists!", $id));
            }
            $client->setActive($active);
            $client->setEditedBy($this->loadCurrentUser());
            return $client;
        });
    }

    /**
     * @param int $id
     * @param bool $use_refresh_token
     * @return Client|null
     * @throws \Exception
     */
    public function setRefreshTokenUsage(int $id, bool $use_refresh_token):?Client
    {
        return $this->tx_service->transaction(function () use ($id, $use_refresh_token) {

            $client = $this->client_repository->getClientByIdentifier($id);
            if (is_null($client) || !$client instanceof Client) {
                throw new EntityNotFoundException($id, sprintf("client id %s does not exists!", $id));
            }
            $client->setUseRefreshToken($use_refresh_token);
            $client->setEditedBy($this->loadCurrentUser());
            return $client;
        });
    }

    /**
     * @param int $id
     * @param bool $rotate_refresh_token
     * @return Client|null
     * @throws \Exception
     */
    public function setRotateRefreshTokenPolicy(int $id, bool $rotate_refresh_token):?Client
    {
        return $this->tx_service->transaction(function () use ($id, $rotate_refresh_token) {

            $client = $this->client_repository->getClientByIdentifier($id);
            if (is_null($client) || !$client instanceof Client) {
                throw new EntityNotFoundException($id, sprintf("client id %s does not exists!", $id));
            }

            $client->setRotateRefreshToken($rotate_refresh_token);
            $client->setEditedBy($this->loadCurrentUser());
            return $client;
        });
    }

    /**
     * The signed in user as the current EntityManager manages it. The session guard holds the instance
     * loaded by the request: a transaction that is retried runs on a new EntityManager, which does not
     * know it.
     * @return User|null
     */
    private function loadCurrentUser(): ?User
    {
        $user = $this->auth_service->getCurrentUser();
        return is_null($user) ? null : $this->auth_service->getUserById($user->getId());
    }
}
