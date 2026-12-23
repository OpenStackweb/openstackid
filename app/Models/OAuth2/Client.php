<?php namespace Models\OAuth2;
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

use App\libs\Utils\URLUtils;
use Auth\User;
use Doctrine\Common\Collections\Criteria;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use jwa\cryptographic_algorithms\ContentEncryptionAlgorithms_Registry;
use jwa\cryptographic_algorithms\DigitalSignatures_MACs_Registry;
use jwa\cryptographic_algorithms\KeyManagementAlgorithms_Registry;
use jwa\JSONWebSignatureAndEncryptionAlgorithms;
use models\exceptions\ValidationException;
use OAuth2\Exceptions\ScopeNotAllowedException;
use OAuth2\Models\IClient;
use OAuth2\Models\IClientPublicKey;
use OAuth2\Models\JWTResponseInfo;
use OAuth2\Models\TokenEndpointAuthInfo;
use OAuth2\OAuth2Protocol;
use Services\Facades\ServerConfigurationService;
use Exception;
use DateTime;
use App\Models\Utils\BaseEntity;
use Doctrine\Common\Collections\ArrayCollection;
use URL\Normalizer;
use Doctrine\ORM\Mapping AS ORM;
/**
 * @package Models\OAuth2
 */
#[ORM\Table(name: 'oauth2_client')]
#[ORM\Entity(repositoryClass: \App\Repositories\DoctrineOAuth2ClientRepository::class)]
#[ORM\Cache('NONSTRICT_READ_WRITE')] // Class Client
class Client extends BaseEntity implements IClient
{
    private static array $allowed_otp_client_types = [
        IClient::ApplicationType_JS_Client,
        IClient::ApplicationType_Native,
        IClient::ApplicationType_Web_App
    ];

    /**
     * @var string
     */
    #[ORM\Column(name: 'app_name', type: 'string')]
    private $app_name;

    /**
     * @var string
     */
    #[ORM\Column(name: 'app_description', type: 'string')]
    private $app_description;

    /**
     * @var string
     */
    #[ORM\Column(name: 'app_logo', type: 'string')]
    private $app_logo;

    /**
     * @var string
     */
    #[ORM\Column(name: 'client_id', type: 'string')]
    private $client_id;

    /**
     * @var string
     */
    #[ORM\Column(name: 'client_secret', type: 'string')]
    private $client_secret;

    /**
     * @var string
     * enum('PUBLIC', 'CONFIDENTIAL') default 'CONFIDENTIAL'
     */
    #[ORM\Column(name: 'client_type', type: 'string')]
    private $client_type;

    /**
     * @var bool
     */
    #[ORM\Column(name: 'active', type: 'boolean')]
    private $active;

    /**
     * @var bool
     */
    #[ORM\Column(name: 'pkce_enabled', type: 'boolean')]
    private $pkce_enabled;

    /**
     * @var bool
     */
    #[ORM\Column(name: 'otp_enabled', type: 'boolean')]
    private $otp_enabled;

    /**
     * @var int
     */
    #[ORM\Column(name: 'otp_length', type: 'integer')]
    private $otp_length;

    /**
     * @var int
     */
    #[ORM\Column(name: 'otp_lifetime', type: 'integer')]
    private $otp_lifetime;

    /**
     * Per-client refresh token lifetime override (seconds).
     * NULL = inherit global OAuth2.RefreshToken.Lifetime, 0 = never expires, N > 0 = N seconds
     * @var int|null
     */
    #[ORM\Column(name: 'refresh_token_lifetime', type: 'integer', nullable: true)]
    private $refresh_token_lifetime;

    /**
     * @var bool
     */
    #[ORM\Column(name: 'locked', type: 'boolean')]
    private $locked;

    /**
     * @var int
     */
    #[ORM\Column(name: 'max_auth_codes_issuance_qty', type: 'integer')]
    private $max_auth_codes_issuance_qty;

    /**
     * @var int
     */
    #[ORM\Column(name: 'max_access_token_issuance_qty', type: 'integer')]
    private $max_access_token_issuance_qty;

    /**
     * @var int
     */
    #[ORM\Column(name: 'max_access_token_issuance_basis', type: 'integer')]
    private $max_access_token_issuance_basis;

    /**
     * @var int
     */
    #[ORM\Column(name: 'max_auth_codes_issuance_basis', type: 'integer')]
    private $max_auth_codes_issuance_basis;

    /**
     * @var int
     */
    #[ORM\Column(name: 'max_refresh_token_issuance_qty', type: 'integer')]
    private $max_refresh_token_issuance_qty;

    /**
     * @var int
     */
    #[ORM\Column(name: 'max_refresh_token_issuance_basis', type: 'integer')]
    private $max_refresh_token_issuance_basis;

    /**
     * @var bool
     */
    #[ORM\Column(name: 'use_refresh_token', type: 'boolean')]
    private $use_refresh_token;

    /**
     * @var bool
     */
    #[ORM\Column(name: 'rotate_refresh_token', type: 'boolean')]
    private $rotate_refresh_token;

    /**
     * @var string
     */
    #[ORM\Column(name: 'website', type: 'string')]
    private $website;

    /**
     * @var string
     * enum('WEB_APPLICATION', 'JS_CLIENT', 'SERVICE', 'NATIVE') default 'WEB_APPLICATION'
     */
    #[ORM\Column(name: 'application_type', type: 'string')]
    private $application_type;

    /**
     * @var DateTime
     */
    #[ORM\Column(name: 'client_secret_expires_at', type: 'datetime')]
    private $client_secret_expires_at;

    /**
     * @var string
     */
    #[ORM\Column(name: 'contacts', type: 'string')]
    private $contacts;

    /**
     * @var string
     */
    #[ORM\Column(name: 'logo_uri', type: 'string')]
    private $logo_uri;

    /**
     * @var string
     */
    #[ORM\Column(name: 'tos_uri', type: 'string')]
    private $tos_uri;

    /**
     * @var string
     */
    #[ORM\Column(name: 'post_logout_redirect_uris', type: 'string')]
    private $post_logout_redirect_uris;

    /**
     * @var string
     */
    #[ORM\Column(name: 'logout_uri', type: 'string')]
    private $logout_uri;

    /**
     * @var bool
     */
    #[ORM\Column(name: 'logout_session_required', type: 'boolean')]
    private $logout_session_required;

    /**
     * @var bool
     */
    #[ORM\Column(name: 'logout_use_iframe', type: 'boolean')]
    private $logout_use_iframe;

    /**
     * @var string
     */
    #[ORM\Column(name: 'policy_uri', type: 'string')]
    private $policy_uri;

    /**
     * @var string
     */
    #[ORM\Column(name: 'jwks_uri', type: 'string')]
    private $jwks_uri;

    /**
     * @var int
     */
    #[ORM\Column(name: 'default_max_age', type: 'integer')]
    private $default_max_age;

    /**
     * @var bool
     */
    #[ORM\Column(name: 'require_auth_time', type: 'boolean')]
    private $require_auth_time;

    /**
     * @var string
     * enum('client_secret_basic', 'client_secret_post', 'client_secret_jwt', 'private_key_jwt', 'none') default 'none'
     */
    #[ORM\Column(name: 'token_endpoint_auth_method', type: 'string')]
    private $token_endpoint_auth_method;

    /**
     * @var string
     * enum('HS256', 'HS384', 'HS512', 'RS256', 'RS384', 'RS512', 'PS256', 'PS384', 'PS512', 'none') default 'none'
     */
    #[ORM\Column(name: 'token_endpoint_auth_signing_alg', type: 'string')]
    private $token_endpoint_auth_signing_alg;

    /**
     * @var string
     * enum('public', 'pairwise') default 'public'
     */
    #[ORM\Column(name: 'subject_type', type: 'string')]
    private $subject_type;

    /**
     * @var string
     * enum('HS256', 'HS384', 'HS512', 'RS256', 'RS384', 'RS512', 'PS256', 'PS384', 'PS512', 'none') default 'none'
     */
    #[ORM\Column(name: 'userinfo_signed_response_alg', type: 'string')]
    private $userinfo_signed_response_alg;

    /**
     * @var string
     * enum('RSA1_5', 'RSA-OAEP', 'RSA-OAEP-256', 'dir', 'none') default 'none'
     */
    #[ORM\Column(name: 'userinfo_encrypted_response_alg', type: 'string')]
    private $userinfo_encrypted_response_alg;

    /**
     * @var string
     * enum('A128CBC-HS256', 'A192CBC-HS384', 'A256CBC-HS512', 'none') default 'none'
     */
    #[ORM\Column(name: 'userinfo_encrypted_response_enc', type: 'string')]
    private $userinfo_encrypted_response_enc;

    /**
     * @var string
     * enum('HS256', 'HS384', 'HS512', 'RS256', 'RS384', 'RS512', 'PS256', 'PS384', 'PS512', 'none') default 'none'
     */
    #[ORM\Column(name: 'id_token_signed_response_alg', type: 'string')]
    private $id_token_signed_response_alg;

    /**
     * @var string
     * enum('RSA1_5', 'RSA-OAEP', 'RSA-OAEP-256', 'dir', 'none') default 'none'
     */
    #[ORM\Column(name: 'id_token_encrypted_response_alg', type: 'string')]
    private $id_token_encrypted_response_alg;

    /**
     * @var string
     * enum('A128CBC-HS256', 'A192CBC-HS384', 'A256CBC-HS512', 'none') default 'none'
     */
    #[ORM\Column(name: 'id_token_encrypted_response_enc', type: 'string')]
    private $id_token_encrypted_response_enc;

    /**
     * @var string
     */
    #[ORM\Column(name: 'redirect_uris', type: 'string')]
    private $redirect_uris;

    /**
     * @var string
     */
    #[ORM\Column(name: 'allowed_origins', type: 'string')]
    private $allowed_origins;

    /**
     * @var int
     */
    #[ORM\Column(name: 'max_allowed_user_sessions', type: 'integer')]
    private $max_allowed_user_sessions;

    /**
     * @var User
     */
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id')]
    #[ORM\ManyToOne(targetEntity: \Auth\User::class, inversedBy: 'clients')]
    private $user;

    /**
     * @var User
     */
    #[ORM\JoinColumn(name: 'edited_by_id', referencedColumnName: 'id')]
    #[ORM\ManyToOne(targetEntity: \Auth\User::class)]
    private $edited_by;

    /**
     * The client that created this one through the service-client API;
     * null for clients created in the web console.
     * @var Client|null
     */
    #[ORM\JoinColumn(name: 'created_by_client_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    #[ORM\ManyToOne(targetEntity: Client::class)]
    private $created_by_client;

    /**
     * @var ResourceServer
     */
    #[ORM\JoinColumn(name: 'resource_server_id', referencedColumnName: 'id')]
    #[ORM\OneToOne(targetEntity: \Models\OAuth2\ResourceServer::class, inversedBy: 'client', cascade: ['persist', 'remove'])]
    private $resource_server;

    /**
     * @var ArrayCollection
     */
    #[ORM\OneToMany(targetEntity: \Models\OAuth2\ClientPublicKey::class, mappedBy: 'owner', cascade: ['persist'], orphanRemoval: true)]
    private $public_keys;

    /**
        /**
    * @var ArrayCollection
    */
    #[ORM\JoinTable(name: 'oauth2_client_admin_users')]
    #[ORM\JoinColumn(name: 'oauth2_client_id', referencedColumnName: 'id')]
    #[ORM\InverseJoinColumn(name: 'user_id', referencedColumnName: 'id')]
    #[ORM\ManyToMany(targetEntity: \Auth\User::class, cascade: ['persist'], inversedBy: 'managed_clients')]
    private $admin_users;

    /**
     * @var ArrayCollection
     */
    #[ORM\OneToMany(targetEntity: \Models\OAuth2\RefreshToken::class, mappedBy: 'client', cascade: ['persist', 'remove'], orphanRemoval: true, fetch: 'EXTRA_LAZY')]
    private $refresh_tokens;

    /**
     * @var ArrayCollection
     */
    #[ORM\OneToMany(targetEntity: \Models\OAuth2\AccessToken::class, mappedBy: 'client', cascade: ['persist', 'remove'], orphanRemoval: true, fetch: 'EXTRA_LAZY')]
    private $access_tokens;

    /**
     * @var ArrayCollection
     */
    #[ORM\JoinTable(name: 'oauth2_client_api_scope')]
    #[ORM\JoinColumn(name: 'client_id', referencedColumnName: 'id')]
    #[ORM\InverseJoinColumn(name: 'scope_id', referencedColumnName: 'id')]
    #[ORM\ManyToMany(targetEntity: \Models\OAuth2\ApiScope::class, cascade: ['persist'])]
    private $scopes;

    /**
     * @var ArrayCollection
     */
    #[ORM\OneToMany(targetEntity: \Models\OAuth2\OAuth2OTP::class, mappedBy: 'client', cascade: ['persist', 'remove'], orphanRemoval: true, fetch: 'EXTRA_LAZY')]
    private $otp_grants;

    /**
     * Client constructor.
     */
    public function __construct()
    {
        parent::__construct();
        $this->public_keys = new ArrayCollection();
        $this->access_tokens = new ArrayCollection();
        $this->refresh_tokens = new ArrayCollection();
        $this->admin_users = new ArrayCollection();
        $this->otp_grants = new ArrayCollection();
        $this->scopes = new ArrayCollection();
        $this->locked = false;
        $this->active = false;
        $this->use_refresh_token = false;
        $this->rotate_refresh_token = false;
        $this->token_endpoint_auth_method = OAuth2Protocol::TokenEndpoint_AuthMethod_ClientSecretBasic;
        $this->token_endpoint_auth_signing_alg = JSONWebSignatureAndEncryptionAlgorithms::None;
        $this->userinfo_signed_response_alg = JSONWebSignatureAndEncryptionAlgorithms::None;
        $this->userinfo_encrypted_response_alg = JSONWebSignatureAndEncryptionAlgorithms::None;
        $this->userinfo_encrypted_response_enc = JSONWebSignatureAndEncryptionAlgorithms::None;
        $this->id_token_encrypted_response_alg = JSONWebSignatureAndEncryptionAlgorithms::None;
        $this->id_token_encrypted_response_enc = JSONWebSignatureAndEncryptionAlgorithms::None;
        $this->id_token_signed_response_alg = JSONWebSignatureAndEncryptionAlgorithms::None;
        $this->subject_type = IClient::SubjectType_Public;
        $this->logout_session_required = false;
        $this->logout_use_iframe = false;
        $this->require_auth_time = false;
        $this->default_max_age = 0;
        $this->max_auth_codes_issuance_qty = 0;
        $this->max_auth_codes_issuance_basis = 0;
        $this->max_access_token_issuance_basis = 0;
        $this->max_access_token_issuance_qty = 0;
        $this->max_refresh_token_issuance_basis = 0;
        $this->max_refresh_token_issuance_qty = 0;
        $this->max_allowed_user_sessions = 0;
        $this->pkce_enabled = false;
        $this->otp_enabled = false;
        $this->otp_lifetime = intval(Config::get("otp.lifetime"));
        $this->otp_length = intval(Config::get("otp.length"));
    }

    public static  $valid_app_types = [
        IClient::ApplicationType_Service,
        IClient::ApplicationType_JS_Client,
        IClient::ApplicationType_Web_App,
        IClient::ApplicationType_Native
    ];

    public static $valid_subject_types = [
        IClient::SubjectType_Public,
        IClient::SubjectType_Pairwise
    ];

    public static $valid_token_endpoint_auth_methods = [
        OAuth2Protocol::TokenEndpoint_AuthMethod_ClientSecretBasic,
        OAuth2Protocol::TokenEndpoint_AuthMethod_ClientSecretPost,
        OAuth2Protocol::TokenEndpoint_AuthMethod_ClientSecretJwt,
        OAuth2Protocol::TokenEndpoint_AuthMethod_PrivateKeyJwt,
        OAuth2Protocol::TokenEndpoint_AuthMethod_None,
    ];


    /**
     * @param $application_type
     * @throws \InvalidArgumentException
     */
    public function setApplicationType(string $application_type)
    {
        if(!in_array(strtoupper($application_type), self::$valid_app_types)){
            throw new \InvalidArgumentException("Invalid application_type");
        }
        $this->application_type = strtoupper($application_type);
        $this->client_type = $this->inferClientTypeFromAppType($this->application_type);
    }

    /**
     * @return bool
     */
    public function canRequestRefreshTokens():bool{
        return
            $this->getApplicationType() == IClient::ApplicationType_Native ||
            $this->getApplicationType() == IClient::ApplicationType_Web_App ||
            // PCKE
            $this->pkce_enabled ||
            // Passwordless
            $this->otp_enabled;
    }

    /**
     * @param string $app_type
     * @return string
     */
    private function inferClientTypeFromAppType(string $app_type)
    {
        switch($app_type)
        {
            case IClient::ApplicationType_JS_Client:
                return IClient::ClientType_Public;
            break;
            default:
                return IClient::ClientType_Confidential;
            break;
        }
    }

    /**
     * @return $this
     */
    public function removeAllScopes()
    {
        $this->scopes->clear();
        return $this;
    }

    /**
     * @return $this
     */
    public function removeAllAccessTokens(){
        $this->access_tokens->clear();
        return $this;
    }

    /**
     * @return $this
     */
    public function removeAllRefreshTokens(){
        $this->refresh_tokens->clear();
        return $this;
    }

    public function removeAllVoidAccessTokens(): void {
        $query = $this->createQuery("delete from Models\OAuth2\AccessToken t 
        WHERE t.id in (select c.id from  Models\OAuth2\Client c where c.id = :client_id ) AND DATEADD(t.created_at, t.lifetime, 'SECOND') <= UTC_TIMESTAMP()
        ");
        $query
            ->setParameter('client_id', $this->getIdentifier())
            ->execute();
    }

    /**
     * @return bool
     */
    public function hasAccessTokens():bool {
        return $this->access_tokens->count() > 0;
    }

    public function getClientId()
    {
        return $this->client_id;
    }

    public function getClientSecret()
    {
        return $this->client_secret;
    }

    public function getClientType()
    {
        return $this->client_type;
    }

    /**
     * @return ApiScope[]
     */
    public function getClientScopes():array
    {
        $criteria = Criteria::create();
        $criteria->where(Criteria::expr()->eq('active', true));
        $active_scopes = $this->scopes->matching($criteria);
        $res = [];

        foreach($active_scopes as $active_scope)
        {
            if($active_scope->hasApi() && $active_scope->getApi()->isActive())
                $res[] = $active_scope;
        }
        return $res;
    }

    public function getRedirectUris()
    {
        return explode(',',$this->redirect_uris);
    }

    public function getRawRedirectUris()
    {
        return $this->redirect_uris;
    }

    /**
     * @param string $name
     * @return ApiScope|null
     */
    public function getActiveScope(string $name):?ApiScope {

        $criteria = Criteria::create();
        $criteria
            ->where(Criteria::expr()->eq('active', true))
            ->andWhere(Criteria::expr()->eq('name', $name));
        $active_scopes = $this->scopes->matching($criteria);

        return $active_scopes->count() > 0 ? $active_scopes->first() : null;
    }

    /**
     * @param string $scope
     * @return bool
     * @throws ScopeNotAllowedException
     */
    public function isScopeAllowed(string $scope):bool
    {
        if(empty($scope)) return false;
        $res            = true;
        $desired_scopes = explode(" ", $scope);
        foreach($desired_scopes as $desired_scope){
            //check if desired scope belongs to application given scopes
            $activeScope     = $this->getActiveScope($desired_scope);
            $api             = !is_null($activeScope) ? $activeScope->getApi() : null;
            $resource_server = !is_null($api) ? $api->getResourceServer() : null;

            if(is_null($activeScope) ||(!is_null($api) && !$api->isActive()) || (!is_null($resource_server) && !$resource_server->isActive())){
                Log::debug(sprintf("Client::isScopeAllowed client %s scope %s not allowed.", $this->client_id, $desired_scope));
                throw new ScopeNotAllowedException($desired_scope);
            }
        }
        return $res;
    }

    /**
     * Single source of truth for "is this scheme disallowed for a Native client's URI fields" (redirect_uris,
     * allowed_origins, post_logout_redirect_uris). The deny-list itself lives on IClient (domain policy, not a
     * generic HTTP concern); this is the one place that interprets it, called by both the write-time validator
     * (ClientService) and the runtime allow-gates (isUriAllowed/isPostLogoutUriAllowed below).
     *
     * @param string $scheme
     * @param string|null $host enables the RFC 8252 http-loopback carve-out (see IClient::NATIVE_LOOPBACK_HOSTS)
     * @return bool
     */
    public static function isDisallowedNativeUriScheme(string $scheme, ?string $host = null): bool
    {
        $scheme = strtolower($scheme);
        if ($scheme === 'http') {
            return !in_array(strtolower((string)$host), IClient::NATIVE_LOOPBACK_HOSTS);
        }
        return in_array($scheme, IClient::DISALLOWED_NATIVE_URI_SCHEMES);
    }

    /**
     * @param string $scheme
     * @param string|null $host enables the RFC 8252 http-loopback carve-out (see isDisallowedNativeUriScheme)
     * @return bool
     */
    private function isNativeDangerousScheme(string $scheme, ?string $host = null): bool
    {
        return $this->application_type === IClient::ApplicationType_Native && self::isDisallowedNativeUriScheme($scheme, $host);
    }

    /**
     * RFC 8252 SS7.3: a Native client's http-loopback redirect binds an EPHEMERAL port at request
     * time - "the authorization server MUST allow any port to be specified at the time of the
     * request for loopback IP redirect URIs". Single place this rule is decided; both redirect
     * gates (isUriAllowed() per the RFC's mandate, isPostLogoutUriAllowed() by extension - the
     * ephemeral-port reality is identical for a loopback logout redirect) feed it into the
     * matching pipeline as "ignore the port on both sides" (see ADR-0001, decision 3).
     *
     * @param array|false $parts result of parse_url() on the requested URI
     * @return bool
     */
    private function isRfc8252LoopbackRedirect($parts): bool
    {
        return $this->application_type === IClient::ApplicationType_Native
            && $parts !== false
            && isset($parts['scheme'], $parts['host'])
            && strtolower($parts['scheme']) === 'http'
            && in_array(strtolower($parts['host']), IClient::NATIVE_LOOPBACK_HOSTS);
    }

    /**
     * @param string $uri
     * @return bool
     */
    public function isUriAllowed(string $uri):bool
    {
        Log::debug(sprintf("Client::isUriAllowed client %s original uri %s", $this->client_id, $uri));

        $original_parts = @parse_url($uri);
        if ($original_parts !== false && isset($original_parts['scheme']) && $this->isNativeDangerousScheme($original_parts['scheme'], $original_parts['host'] ?? null)) {
            Log::debug(sprintf("Client::isUriAllowed url %s scheme is not allowed for native client %s", $uri, $this->client_id));
            return false;
        }

        // RFC 8252 SS7.3 loopback redirects are compared port-agnostically - only the port is
        // ignored: scheme, host and path still require an exact match, and the loopback hosts are
        // not cross-matched (see isRfc8252LoopbackRedirect).
        $use_port = !$this->isRfc8252LoopbackRedirect($original_parts);

        $canonical_uri = URLUtils::canonicalUrl($uri, $use_port);
        if(empty($canonical_uri)) {
            Log::debug(sprintf("Client::isUriAllowed url %s is not valid", $uri));
            return false;
        }
        // evaluated on the canonical (pre-normalization) form: normalizeUrl() lowercases the scheme,
        // and this check has always been case-sensitive on it.
        if
        (
            ($this->application_type !== IClient::ApplicationType_Native && !URLUtils::isHTTPS($canonical_uri))
            && (ServerConfigurationService::getConfigValue("SSL.Enable"))
        )
        {
            Log::debug(sprintf("Client::isUriAllowed url %s is not under ssl schema", $canonical_uri));
            return false;
        }

        $requested_uri = URLUtils::normalizeUrl($canonical_uri);
        if(empty($requested_uri)) return false;

        // exact match against each registered value, both sides through the same canonicalize+normalize
        // pipeline (URLUtils::anyCanonicalMatchesList) - a registered value must not be accepted merely
        // as a *prefix* of the requested URI (e.g. "myapp://callback" matching "myapp://callback/<x>").
        if(URLUtils::anyCanonicalMatchesList(
            [$requested_uri],
            $this->redirect_uris,
            $use_port,
            sprintf("Client::isUriAllowed client %s", $this->client_id)))
            return true;

        Log::debug(sprintf("Client::isUriAllowed url %s is not allowed as return url for client %s", $requested_uri, $this->client_id));
        return false;
    }

    public function getApplicationName()
    {
        return $this->app_name;
    }

    public function getApplicationLogo()
    {
        $app_logo = $this->app_logo;
        if(is_null($app_logo) || empty($app_logo))
            $app_logo = asset('assets/img/oauth2.default.logo.png');
        $app_logo_url = $this->logo_uri;
        if(!empty($app_logo_url))
            $app_logo = $app_logo_url;
        return $app_logo;
    }

    public function getApplicationDescription()
    {
        return $this->app_description;
    }

    public function getDeveloperEmail()
    {
        $user  = $this->user;
        $email = $user->getEmail();
        return $email;
    }

    /**
     * @return bool
     */
    public function hasUser():bool{
        return $this->getUserId() > 0;
    }

    /**
     * @return int
     */
    public function getUserId():int{
        try {
            return !is_null($this->user) ? $this->user->getId() : 0;
        } catch (\Exception $ex) {
            return 0;
        }
    }

    /**
     * @return User
     */
    public function getOwner():User{
        return $this->user;
    }

    /**
     * @return bool
     */
    public function hasOwner(): bool
    {
        return !is_null($this->user);
    }

    public function getId()
    {
        return $this->id;
    }

    public function isLocked()
    {
        return $this->locked;
    }

    public function isActive():bool
    {
        return $this->active;
    }

    public function isResourceServerClient():bool
    {
       return $this->hasResourceServer();
    }

    /**
     * @return int
     */
    public function getResourceServerId(): int{
        try {
            return is_null($this->resource_server) ? 0 : $this->resource_server->getId();
        }
        catch(\Exception $ex){
            return 0;
        }
    }

    /**
     * @return bool
     */
    public function hasResourceServer():bool{
        return $this->getResourceServerId() > 0;
    }

    public function getResourceServer():ResourceServer
    {
       return $this->resource_server;
    }

    public function getApplicationType():string
    {
        return $this->application_type;
    }

    /**
     * @return string
     * @throws Exception
     */
    public function getFriendlyApplicationType()
    {
        switch($this->application_type){
            case IClient::ApplicationType_JS_Client:
                return 'Client Side (JS)';
                break;
            case IClient::ApplicationType_Service:
                return 'Service Account';
                break;
            case IClient::ApplicationType_Web_App:
                return 'Web Server Application';
                break;
            case IClient::ApplicationType_Native:
                return 'Native Application';
                break;
        }
        throw new Exception('Invalid Application Type');
    }

    public function getClientAllowedOrigins()
    {
        return explode(',', $this->allowed_origins);
    }

    public function getRawClientAllowedOrigins()
    {
        return $this->allowed_origins;
    }

    /**
     * the origin is the triple {protocol, host, port}
     * @param $origin
     * @return bool
     */
    public function isOriginAllowed(string $origin):bool
    {
        // exact match against each registered value, both sides through the same canonicalize+normalize
        // pipeline (URLUtils::anyCanonicalMatchesList) - a registered origin must not match merely
        // because the requested origin is a string prefix of it. The requested origin is offered in
        // TWO canonical forms: without its port (so a registered origin with no explicit port matches
        // the request on any port) and with it (so a registered origin WITH a port only matches the
        // request carrying that exact port). canonicalizeForMatch() yielding null on either side can
        // never false-match - a null requested form is dropped, a null registered item is skipped.
        $requested_origins = [];

        $originWithoutPort = URLUtils::canonicalizeForMatch($origin, false);
        if(is_null($originWithoutPort)) return false;
        $requested_origins[] = $originWithoutPort;

        $originWithPort = URLUtils::canonicalizeForMatch($origin);
        if(!is_null($originWithPort)) $requested_origins[] = $originWithPort;

        return URLUtils::anyCanonicalMatchesList(
            $requested_origins,
            $this->allowed_origins,
            true,
            sprintf("Client::isOriginAllowed client %s", $this->client_id));
    }

    public function getWebsite()
    {
        return $this->website;
    }

    /**
     * @return DateTime
     */
    public function getClientSecretExpiration()
    {
        $exp_date = $this->client_secret_expires_at;
        if(is_null($exp_date)) return null;

        if($exp_date instanceof DateTime)
            return $exp_date;
        return new DateTime($exp_date);
    }

    /**
     * @return bool
     */
    public function isClientSecretExpired()
    {
        $now      = new DateTime();
        $exp_date = $this->getClientSecretExpiration();

        if(is_null($exp_date)) return false;
        return $exp_date < $now;
    }

    /**
     * @return string[]
     */
    public function getContacts()
    {
        return explode(',',$this->contacts);
    }

    public function getRawContacts(){
        return $this->contacts;
    }

    /**
     * @return int
     */
    public function getDefaultMaxAge()
    {
        return (int)$this->default_max_age;
    }

    /**
     * @return bool
     */
    public function requireAuthTimeClaim()
    {
        return $this->require_auth_time;
    }

    /**
     * @return string
     */
    public function getLogoUri()
    {
        return $this->logo_uri;
    }

    /**
     * @return string
     */
    public function getPolicyUri()
    {
        return $this->policy_uri;
    }

    /**
     * @return string
     */
    public function getTermOfServiceUri()
    {
        return $this->tos_uri;
    }

    /**
     * @return string[]
     */
    public function getPostLogoutUris()
    {
        return explode(',', $this->post_logout_redirect_uris);
    }

    /**
     * @return string
     */
    public function getLogoutUri()
    {
        return $this->logout_uri;
    }

    /**
     * @return JWTResponseInfo
     */
    public function getIdTokenResponseInfo()
    {
        return new JWTResponseInfo
        (
            DigitalSignatures_MACs_Registry::getInstance()->get($this->id_token_signed_response_alg),
            KeyManagementAlgorithms_Registry::getInstance()->get($this->id_token_encrypted_response_alg),
            ContentEncryptionAlgorithms_Registry::getInstance()->get($this->id_token_encrypted_response_enc)
        );
    }

    /**
     * @return JWTResponseInfo
     */
    public function getUserInfoResponseInfo()
    {
        return new JWTResponseInfo
        (
            DigitalSignatures_MACs_Registry::getInstance()->get($this->userinfo_signed_response_alg),
            KeyManagementAlgorithms_Registry::getInstance()->get($this->userinfo_encrypted_response_alg),
            ContentEncryptionAlgorithms_Registry::getInstance()->get($this->userinfo_encrypted_response_enc)
        );
    }

    /**
     * @return TokenEndpointAuthInfo
     */
    public function getTokenEndpointAuthInfo()
    {
       return new TokenEndpointAuthInfo(
           $this->token_endpoint_auth_method,
           DigitalSignatures_MACs_Registry::getInstance()->isSupported($this->token_endpoint_auth_signing_alg) ?
               DigitalSignatures_MACs_Registry::getInstance()->get($this->token_endpoint_auth_signing_alg) :
               null
       );
    }

    /**
     * @return string
     */
    public function getSubjectType()
    {
        return $this->subject_type;
    }

    /**
     * @return IClientPublicKey[]
     */
    public function getPublicKeys()
    {
       return $this->public_keys;
    }

    /**
     * @return IClientPublicKey[]
     */
    public function getPublicKeysByUse($use)
    {
        $criteria = Criteria::create();
        $criteria->where(Criteria::expr()->eq('usage', $use));

        return $this->public_keys->matching($criteria);
    }

    /**
     * @param string $kid
     * @return IClientPublicKey|null
     */
    public function getPublicKeyByIdentifier($kid)
    {
        $criteria = Criteria::create();
        $criteria->where(Criteria::expr()->eq('kid', $kid));
        $res = $this->public_keys->matching($criteria)->first();
        return !$res ? null: $res;
    }

    /**
     * @param ClientPublicKey $public_key
     * @return $this
     */
    public function addPublicKey(ClientPublicKey $public_key)
    {
        if($this->public_keys->contains($public_key)) return;
        $this->public_keys->add($public_key);
        $public_key->setOwner($this);
    }

    /**
     * @return string
     */
    public function getJWKSUri()
    {
       return $this->jwks_uri;
    }

    /**
     * @param string $use
     * @param string $alg
     * @return IClientPublicKey|null
     */
    public function getCurrentPublicKeyByUse($use, $alg)
    {
        $now = new \DateTime('now', new \DateTimeZone('UTC'));
        try {
            $query = $this->createQuery("SELECT k from Models\OAuth2\ClientPublicKey k 
        JOIN k.owner c 
        WHERE 
        c.id = :client_id AND 
        k.usage = :use AND
        k.alg = :alg AND
        k.active = 1 AND
        k.valid_from <= :now AND
        k.valid_to >= :now
        ");

            return $query
                ->setParameter('client_id', $this->getIdentifier())
                ->setParameter('use', trim($use))
                ->setParameter('alg', trim($alg))
                ->setParameter('now', $now)
                ->getSingleResult();
        }
        catch (Exception $ex){
            return null;
        }
    }


    /**
     * @param string $type
     * @param string $use
     * @param string $alg
     * @param $valid_from
     * @param $valid_to
     * @return IClientPublicKey|null any of the matching keys, a client can have more than one
     */
    public function getCurrentPublicKeyByTypeUseAlgAndRange(string $type, string $use, string $alg, $valid_from, $valid_to)
    {
        $query = $this->createQuery("SELECT k from Models\OAuth2\ClientPublicKey k 
        JOIN k.owner c 
        WHERE 
        c.id = :client_id AND 
        k.type = :type AND
        k.usage = :use AND
        k.alg = :alg AND
        k.active = 1 AND
        k.valid_from <= :valid_from AND
        k.valid_to >= :valid_to
        ");

        return $query
            ->setParameter('client_id', $this->getIdentifier())
            ->setParameter('use', trim($use))
            ->setParameter('alg', trim($alg))
            ->setParameter('type', trim($type))
            ->setParameter('valid_from', $valid_from)
            ->setParameter('valid_to', $valid_to)
            ->setMaxResults(1)
            ->getOneOrNullResult();
    }

    /**
     * @param string $post_logout_uri
     * @return bool
     */
    public function isPostLogoutUriAllowed($post_logout_uri)
    {
        if(empty($this->post_logout_redirect_uris)) return false;
        if(empty($post_logout_uri)) return false;

        // no FILTER_VALIDATE_URL gate here: it rejects the RFC 8252 SS7.1 authority-less form
        // (com.example.app:/logout) that native clients may register. Validity is enforced by the
        // scheme checks below plus canonicalUrl() (which still applies FILTER_VALIDATE_URL to
        // authority-bearing URIs and requires a rooted path for authority-less ones).
        $parts = @parse_url($post_logout_uri);

        if ($parts == false || !isset($parts['scheme'])) {
            return false;
        }
        // native clients may register custom schemes (myapp://...); every other app type requires https
        if($this->application_type !== IClient::ApplicationType_Native && strtolower($parts['scheme'])!=='https')
            return false;

        // defense-in-depth: re-check the scheme deny-list at the runtime allow-gate, not just at write time
        // (ClientService::assertNativeCustomSchemesAllowed). A row can reach storage through a path other than
        // ClientService (e.g. ClientFactory::build() called directly by a seeder or a future write path), so
        // the gate that actually authorizes the live 302 redirect must not be the only enforcement point.
        if($this->isNativeDangerousScheme($parts['scheme'], $parts['host'] ?? null))
            return false;

        // NOTE: no isset($parts['host']) guard here - authority-less URIs go through the matching
        // pipeline, which either canonicalizes them (RFC 8252 SS7.1 rooted-path form) or yields null
        // (opaque forms like mailto:foo@bar), so the host-less crash this gate used to have cannot recur.

        // exact match against each registered value, both sides through the same canonicalize+normalize
        // pipeline (URLUtils::anyCanonicalMatchesList): the full path is part of the comparison,
        // scheme/host stay case-insensitive, and query strings remain tolerated (dropped from both
        // sides), so a client's dynamic ?state=.../?session=... params never break the match. Native
        // http-loopback logout redirects are compared port-agnostically, same as isUriAllowed() - the
        // app binds its loopback port at request time (see isRfc8252LoopbackRedirect / ADR-0001
        // decision 3); only the port is ignored, scheme/host/path stay exact.
        $use_port = !$this->isRfc8252LoopbackRedirect($parts);

        $requested_uri = URLUtils::canonicalizeForMatch($post_logout_uri, $use_port);
        if(is_null($requested_uri)) return false;

        return URLUtils::anyCanonicalMatchesList(
            [$requested_uri],
            $this->post_logout_redirect_uris,
            $use_port,
            sprintf("Client::isPostLogoutUriAllowed client %s", $this->client_id));
    }

    public function getAdminUsers(){
        return $this->admin_users;
    }

    /**
     * @param User $user
     * @return $this
     */
    public function addAdminUser(User $user)
    {
        if($this->admin_users->contains($user)) return $this;
        $this->admin_users->add($user);
        return $this;
    }

    /**
     * @param User $user
     * @return $this
     */
    public function removeAdminUser(User $user)
    {
        if(!$this->admin_users->contains($user)) return $this;
        $this->admin_users->removeElement($user);
        return $this;
    }

    /**
     * @return $this
     */
    public function removeAllAdminUsers(){
        $this->admin_users->clear();
        return $this;
    }

    /**
     * @param User $user
     * @return bool
     */
    public function canEdit(User $user):bool
    {
        $criteria = Criteria::create();
        $criteria->where(Criteria::expr()->eq('id', $user->getId()));
        $is_admin = $this->admin_users->contains($user);
        $is_owner = intval($this->user->getId()) === intval($user->getId());
        return $is_owner || $is_admin;
    }

    /**
     * @param User $user
     * @return bool
     */
    public function canDelete(User $user):bool
    {
        return $this->isOwner($user);
    }

    /**
     * @param User $user
     * @return bool
     */
    public function isOwner(User $user):bool
    {
        if(!$this->hasUser()) return false;
        return intval($this->user->getId()) === intval($user->getId());
    }

    /**
     * @param User $user
     * @return $this
     */
    public function setOwner(User $user)
    {
        $this->user = $user;
        return $this;
    }

    /**
     * @param ApiScope $scope
     * @return $this
     */
    public function addScope(ApiScope $scope)
    {
        if($this->scopes->contains($scope)) return $this;
        $this->scopes->add($scope);
        return $this;
    }

    /**
     * @param ApiScope $scope
     * @return $this|void
     */
    public function removeScope(ApiScope $scope){
        if(!$this->scopes->contains($scope)) return;
        $this->scopes->removeElement($scope);
        return $this;
    }

    /**
     * @param User $editing_user
     * @return $this
     */
    public function setEditedBy(User $editing_user){
        $this->edited_by = $editing_user;
        return $this;
    }

    /**
     * @return Client|null
     */
    public function getCreatedByClient(): ?Client
    {
        return $this->created_by_client;
    }

    /**
     * @param Client $client
     * @return $this
     */
    public function setCreatedByClient(Client $client)
    {
        $this->created_by_client = $client;
        return $this;
    }

    /**
     * @param Client $client
     * @return bool true when this client was created by $client through the service-client API
     */
    public function wasCreatedBy(Client $client): bool
    {
        $creator = $this->created_by_client;
        return !is_null($creator) && !is_null($client->getId()) && intval($creator->getId()) === intval($client->getId());
    }

    public function getEditedByNice()
    {
        $user = $this->edited_by;
        return is_null($user)? 'N/A':$user->getEmail();
    }

    public function getOwnerNice()
    {
        $user = $this->user;
        return is_null($user)? 'N/A':$user->getEmail();
    }

    /**
     * @return bool
     */
    public function useRefreshToken():bool
    {
        return (bool)$this->use_refresh_token;
    }

    /**
     * @return bool
     */
    public function useRotateRefreshTokenPolicy(): bool
    {
        return (bool)$this->rotate_refresh_token;
    }

    /**
     * @return bool
     */
    public function useLogoutIframe(): bool
    {
        return $this->logout_use_iframe;
    }

    /**
     * @return AccessToken[]
     */
    public function getValidAccessTokens(): array
    {
        $query = $this->createQuery("SELECT t from Models\OAuth2\AccessToken t 
        JOIN t.client c 
        WHERE c.id = :client_id AND DATEADD(t.created_at, t.lifetime, 'SECOND') >= UTC_TIMESTAMP()
        ");
        return $query
            ->setParameter('client_id', $this->getIdentifier())
            ->getResult();
    }

    /**
     * @return bool
     */
    public function getLogoutSessionRequired(): bool
    {
        return $this->logout_session_required;
    }

    /**
     * @param string $token_endpoint_auth_method
     */
    public function setTokenEndpointAuthMethod(string $token_endpoint_auth_method): void
    {
        if (!in_array($token_endpoint_auth_method, self::$valid_token_endpoint_auth_methods)) {
            throw new \InvalidArgumentException("Invalid token_endpoint_auth_method");
        }
        $this->token_endpoint_auth_method = $token_endpoint_auth_method;
    }

    /**
     * @param string $app_name
     */
    public function setAppName(string $app_name): void
    {
        $this->app_name = $app_name;
    }

    /**
     * @param string $app_description
     */
    public function setAppDescription(string $app_description): void
    {
        $this->app_description = $app_description;
    }

    /**
     * @param string $app_logo
     */
    public function setAppLogo(string $app_logo): void
    {
        $this->app_logo = $app_logo;
    }

    /**
     * @param string $client_id
     */
    public function setClientId(string $client_id): void
    {
        $this->client_id = $client_id;
    }

    /**
     * @param string $client_secret
     */
    public function setClientSecret(string $client_secret): void
    {
        $this->client_secret = $client_secret;
    }

    /**
     * @param string $client_type
     */
    public function setClientType(string $client_type): void
    {
        $this->client_type = $client_type;
    }

    /**
     * @param bool $active
     */
    public function setActive(bool $active): void
    {
        $this->active = $active;
    }

    /**
     * @param bool $locked
     */
    public function setLocked(bool $locked): void
    {
        $this->locked = $locked;
    }

    /**
     * @param int $max_auth_codes_issuance_qty
     */
    public function setMaxAuthCodesIssuanceQty(int $max_auth_codes_issuance_qty): void
    {
        $this->max_auth_codes_issuance_qty = $max_auth_codes_issuance_qty;
    }

    /**
     * @param int $max_access_token_issuance_qty
     */
    public function setMaxAccessTokenIssuanceQty(int $max_access_token_issuance_qty): void
    {
        $this->max_access_token_issuance_qty = $max_access_token_issuance_qty;
    }

    /**
     * @param int $max_access_token_issuance_basis
     */
    public function setMaxAccessTokenIssuanceBasis(int $max_access_token_issuance_basis): void
    {
        $this->max_access_token_issuance_basis = $max_access_token_issuance_basis;
    }

    /**
     * @param int $max_refresh_token_issuance_qty
     */
    public function setMaxRefreshTokenIssuanceQty(int $max_refresh_token_issuance_qty): void
    {
        $this->max_refresh_token_issuance_qty = $max_refresh_token_issuance_qty;
    }

    /**
     * @param int $max_refresh_token_issuance_basis
     */
    public function setMaxRefreshTokenIssuanceBasis(int $max_refresh_token_issuance_basis): void
    {
        $this->max_refresh_token_issuance_basis = $max_refresh_token_issuance_basis;
    }

    /**
     * @param bool $use_refresh_token
     */
    public function setUseRefreshToken(bool $use_refresh_token): void
    {
        $this->use_refresh_token = $use_refresh_token;
    }

    /**
     * @param bool $rotate_refresh_token
     */
    public function setRotateRefreshToken(bool $rotate_refresh_token): void
    {
        $this->rotate_refresh_token = $rotate_refresh_token;
    }

    /**
     * @param string $website
     */
    public function setWebsite(string $website): void
    {
        $this->website = $website;
    }

    /**
     * @param DateTime $client_secret_expires_at
     */
    public function setClientSecretExpiresAt(DateTime $client_secret_expires_at): void
    {
        $this->client_secret_expires_at = $client_secret_expires_at;
    }

    public function setClientSecretNoExpiration():void{
        $this->client_secret_expires_at = null;
    }

    /**
     * @param string $contacts
     */
    public function setContacts(string $contacts): void
    {
        $this->contacts = $contacts;
    }

    /**
     * @param string $logo_uri
     */
    public function setLogoUri(string $logo_uri): void
    {
        $this->logo_uri = $logo_uri;
    }

    /**
     * @param string $tos_uri
     */
    public function setTosUri(string $tos_uri): void
    {
        $this->tos_uri = $tos_uri;
    }

    /**
     * @param string $post_logout_redirect_uris
     */
    public function setPostLogoutRedirectUris(string $post_logout_redirect_uris): void
    {
        $this->post_logout_redirect_uris = $post_logout_redirect_uris;
    }

    /**
     * @param string $logout_uri
     */
    public function setLogoutUri(string $logout_uri): void
    {
        $this->logout_uri = $logout_uri;
    }

    /**
     * @param bool $logout_session_required
     */
    public function setLogoutSessionRequired(bool $logout_session_required): void
    {
        $this->logout_session_required = $logout_session_required;
    }

    /**
     * @param bool $logout_use_iframe
     */
    public function setLogoutUseIframe(bool $logout_use_iframe): void
    {
        $this->logout_use_iframe = $logout_use_iframe;
    }

    /**
     * @param string $policy_uri
     */
    public function setPolicyUri(string $policy_uri): void
    {
        $this->policy_uri = $policy_uri;
    }

    /**
     * @param string $jwks_uri
     */
    public function setJwksUri(string $jwks_uri): void
    {
        $this->jwks_uri = $jwks_uri;
    }

    /**
     * @param int $default_max_age
     */
    public function setDefaultMaxAge(int $default_max_age): void
    {
        $this->default_max_age = $default_max_age;
    }

    /**
     * @param bool $require_auth_time
     */
    public function setRequireAuthTime(bool $require_auth_time): void
    {
        $this->require_auth_time = $require_auth_time;
    }

    /**
     * @param string $token_endpoint_auth_signing_alg
     */
    public function setTokenEndpointAuthSigningAlg(string $token_endpoint_auth_signing_alg): void
    {
        $this->token_endpoint_auth_signing_alg = $token_endpoint_auth_signing_alg;
    }

    /**
     * @param string $subject_type
     */
    public function setSubjectType(string $subject_type): void
    {
        $this->subject_type = $subject_type;
    }

    /**
     * @param string $userinfo_signed_response_alg
     */
    public function setUserinfoSignedResponseAlg(string $userinfo_signed_response_alg): void
    {
        $this->userinfo_signed_response_alg = $userinfo_signed_response_alg;
    }

    /**
     * @param string $userinfo_encrypted_response_alg
     */
    public function setUserinfoEncryptedResponseAlg(string $userinfo_encrypted_response_alg): void
    {
        $this->userinfo_encrypted_response_alg = $userinfo_encrypted_response_alg;
    }

    /**
     * @param string $userinfo_encrypted_response_enc
     */
    public function setUserinfoEncryptedResponseEnc(string $userinfo_encrypted_response_enc): void
    {
        $this->userinfo_encrypted_response_enc = $userinfo_encrypted_response_enc;
    }

    /**
     * @param string $id_token_signed_response_alg
     */
    public function setIdTokenSignedResponseAlg(string $id_token_signed_response_alg): void
    {
        $this->id_token_signed_response_alg = $id_token_signed_response_alg;
    }

    /**
     * @param string $id_token_encrypted_response_alg
     */
    public function setIdTokenEncryptedResponseAlg(string $id_token_encrypted_response_alg): void
    {
        $this->id_token_encrypted_response_alg = $id_token_encrypted_response_alg;
    }

    /**
     * @param string $id_token_encrypted_response_enc
     */
    public function setIdTokenEncryptedResponseEnc(string $id_token_encrypted_response_enc): void
    {
        $this->id_token_encrypted_response_enc = $id_token_encrypted_response_enc;
    }

    /**
     * @param string $redirect_uris
     */
    public function setRedirectUris(string $redirect_uris): void
    {
        $this->redirect_uris = $redirect_uris;
    }

    /**
     * @param string $allowed_origins
     */
    public function setAllowedOrigins(string $allowed_origins): void
    {
        $this->allowed_origins = $allowed_origins;
    }

    /**
     * @param User $user
     */
    public function setUser(User $user): void
    {
        $this->user = $user;
    }

    /**
     * @param ResourceServer $resource_server
     */
    public function setResourceServer(ResourceServer $resource_server): void
    {
        $this->resource_server = $resource_server;
    }

    /**
     * @param ArrayCollection $public_keys
     */
    public function setPublicKeys(ArrayCollection $public_keys): void
    {
        $this->public_keys = $public_keys;
    }

    /**
     * @param ArrayCollection $access_tokens
     */
    public function setAccessTokens(ArrayCollection $access_tokens): void
    {
        $this->access_tokens = $access_tokens;
    }

    /**
     * @return ArrayCollection
     */
    public function getRefreshTokens() {
        return $this->refresh_tokens;
    }

    /**
     * @param $name
     * @return mixed
     */
    public function __get($name) {
        if($name == 'user_id')
            return $this->getUserId();
        return $this->{$name};
    }

    public function isPKCEEnabled():bool{
        return $this->pkce_enabled;
    }

    public function enablePCKE(){
        if($this->client_type != self::ClientType_Public){
            throw new ValidationException("Only Public Clients could use PCKE.");
        }
        $this->pkce_enabled = true;
        $this->token_endpoint_auth_method = OAuth2Protocol::TokenEndpoint_AuthMethod_None;
    }

    public function disablePCKE(){
        if($this->client_type != self::ClientType_Public){
            throw new ValidationException("Only Public Clients could use PCKE.");
        }
        $this->pkce_enabled = false;
    }

    /**
     * @return bool
     */
    public function isPasswordlessEnabled(): bool
    {
        return $this->otp_enabled;
    }

    public function enablePasswordless(): void
    {
        $app_type = $this->getApplicationType();
        if (!in_array($this->getApplicationType(), self::$allowed_otp_client_types)) {
            throw new ValidationException("This application type ($app_type) does not allow passwordless.");
        }
        $this->otp_enabled = true;
        $this->otp_length = intval(Config::get("otp.length"));
        $this->otp_lifetime = intval(Config::get("otp.lifetime"));
    }

    public function disablePasswordless(): void
    {
        $this->otp_enabled = false;
    }

    /**
     * @return int
     */
    public function getOtpLength(): int
    {
        $res = $this->otp_length;
        if(is_null($res)){
            $res = intval(Config::get("otp.length"));
        }
        return $res;
    }

    /**
     * @param int $otp_length
     */
    public function setOtpLength(int $otp_length): void
    {
        $this->otp_length = $otp_length;
    }

    /**
     * @return int
     */
    public function getOtpLifetime(): int
    {
        $res = $this->otp_lifetime;

        if(is_null($res)){
            $res = intval(Config::get("otp.lifetime"));
        }
        return $res;
    }

    /**
     * @param int $otp_lifetime
     */
    public function setOtpLifetime(int $otp_lifetime): void
    {
        $this->otp_lifetime = $otp_lifetime;
    }

    /**
     * @return int|null null means "inherit the global OAuth2.RefreshToken.Lifetime"
     */
    public function getRefreshTokenLifetime(): ?int
    {
        return is_null($this->refresh_token_lifetime) ? null : intval($this->refresh_token_lifetime);
    }

    /**
     * Lifetime in seconds of a new refresh token of this client: its own override when set
     * (0 = never expires), otherwise the server wide OAuth2.RefreshToken.Lifetime.
     * @return int
     */
    public function getEffectiveRefreshTokenLifetime(): int
    {
        $res = $this->getRefreshTokenLifetime();
        if (is_null($res)) {
            $res = intval(ServerConfigurationService::getConfigValue('OAuth2.RefreshToken.Lifetime'));
        }
        return $res;
    }

    /**
     * @param int|null $refresh_token_lifetime null = inherit global, 0 = never expires, N > 0 = N seconds
     */
    public function setRefreshTokenLifetime(?int $refresh_token_lifetime): void
    {
        // upper bound: oauth2_refresh_token.lifetime is a signed 32 bit int, a larger override would
        // pass here but fail when the refresh token row is inserted
        if (!is_null($refresh_token_lifetime) && ($refresh_token_lifetime < 0 || $refresh_token_lifetime > 2147483647))
            throw new ValidationException("refresh_token_lifetime must be null or between 0 and 2147483647.");
        $this->refresh_token_lifetime = $refresh_token_lifetime;
    }

    public function getOTPGrantsByEmailNotRedeemed(string $email){
        $criteria = Criteria::create();
        $criteria->where(Criteria::expr()->eq('email', trim($email)));
        $criteria->where(Criteria::expr()->isNull("redeemed_at"));
        return $this->otp_grants->matching($criteria);
    }

    public function getOTPGrantsByPhoneNumberNotRedeemed(string $phone_number){
        $criteria = Criteria::create();
        $criteria->where(Criteria::expr()->eq('phone_number', trim($phone_number)));
        $criteria->where(Criteria::expr()->isNull("redeemed_at"));
        return $this->otp_grants->matching($criteria);
    }

    public function addOTPGrant(OAuth2OTP $otp){
        if($this->otp_grants->contains($otp)) return;
        $this->otp_grants->add($otp);
        $otp->setClient($this);
    }

    public function removeOTPGrant(OAuth2OTP $otp){
        if(!$this->otp_grants->contains($otp)) return;
        $this->otp_grants->removeElement($otp);
        $otp->clearClient();
    }

    public function getOTPByValue(string $value):?OAuth2OTP{
        $criteria = Criteria::create();
        $criteria->where(Criteria::expr()->eq('value', trim($value)));
        $res = $this->otp_grants->matching($criteria)->first();
        return !$res ? null : $res;
    }

    /**
     * @param string $value
     * @return bool
     */
    public function hasOTP(string $value):bool{
        return !is_null($this->getOTPByValue($value));
    }

    /**
     * @return int
     */
    public function getMaxAllowedUserSessions(): int
    {
        return $this->max_allowed_user_sessions;
    }

    public function isLimitingAllowedSessionsPerUser():bool{
        return  $this->max_allowed_user_sessions > 0;
    }

    /**
     * @param int $max_allowed_user_sessions
     * @throws ValidationException
     */
    public function setMaxAllowedUserSessions(int $max_allowed_user_sessions): void
    {
        if($max_allowed_user_sessions < 0){
            throw new ValidationException("Allowed user sessions must be 0 or more.");
        }

        if (!in_array(strtoupper($this->application_type),
            [self::ApplicationType_JS_Client, self::ApplicationType_Native, self::ApplicationType_Web_App])){
            throw new ValidationException("This type of application ({$this->application_type}) doesn't allow setting the maximum number of sessions per user.");
        }

        $this->max_allowed_user_sessions = $max_allowed_user_sessions;
    }
}