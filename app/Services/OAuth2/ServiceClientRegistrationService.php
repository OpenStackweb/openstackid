<?php namespace Services\OAuth2;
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

use App\Models\OAuth2\Factories\ClientFactory;
use App\Services\AbstractService;
use DateInterval;
use DateTime;
use DateTimeZone;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use jwa\JSONWebSignatureAndEncryptionAlgorithms;
use jwk\JSONWebKeyPublicKeyUseValues;
use jwk\JSONWebKeyTypes;
use models\exceptions\EntityNotFoundException;
use models\exceptions\ValidationException;
use Models\OAuth2\ApiScope;
use Models\OAuth2\Client;
use Models\OAuth2\ClientPublicKey;
use OAuth2\Models\IClient;
use OAuth2\OAuth2Protocol;
use OAuth2\Repositories\IApiScopeRepository;
use OAuth2\Repositories\IClientPublicKeyRepository;
use OAuth2\Repositories\IClientRepository;
use OAuth2\Services\IClientCredentialGenerator;
use OAuth2\Services\IClientService;
use OAuth2\Services\IServiceClientRegistrationService;
use OAuth2\Services\RegisteredServiceClient;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA\PublicKey as RSAPublicKey;
use phpseclib3\Exception\NoKeyLoadedException;
use libs\utils\ITransactionService;
use Utils\Exceptions\UnacquiredLockException;
use Utils\Services\ILockManagerService;

/**
 * Class ServiceClientRegistrationService
 * @package Services\OAuth2
 */
final class ServiceClientRegistrationService extends AbstractService implements IServiceClientRegistrationService
{
    /**
     * serializes the registrations of the same public key, so that two concurrent retries of the
     * same request do not both miss the existing client; the lock expires, so what guarantees one
     * client per key is the unique fingerprint of the key
     */
    const RegistrationLockPrefix   = 'service_client.registration.';
    const RegistrationLockLifetime = 30;

    const MinPublicKeyLength = 1024;

    public function __construct
    (
        private readonly IClientRepository          $client_repository,
        private readonly IClientPublicKeyRepository $public_key_repository,
        private readonly IApiScopeRepository        $scope_repository,
        private readonly IClientCredentialGenerator $client_credential_generator,
        private readonly IClientService             $client_service,
        private readonly ILockManagerService        $lock_manager_service,
        ITransactionService                         $tx_service
    )
    {
        parent::__construct($tx_service);
    }

    /**
     * @inheritDoc
     */
    public function register(string $caller_client_id, array $payload): RegisteredServiceClient
    {
        // the checks of the request itself run before the lock and the transaction
        $pem      = self::canonicalizePublicKey($payload['public_key_pem'] ?? null);
        $raw_pem  = trim((string)$payload['public_key_pem']);
        $app_name = trim((string)($payload['app_name'] ?? ''));
        $alg      = trim((string)($payload['alg'] ?? JSONWebSignatureAndEncryptionAlgorithms::RS256));
        $kid      = trim((string)($payload['kid'] ?? ''));

        // compared with '' and not empty(): "0" is a valid name and kid
        if ($app_name === '')
            throw new ValidationException('app_name is required.');
        if (!in_array($alg, OAuth2Protocol::$supported_signing_algorithms_rsa, true))
            throw new ValidationException(sprintf('alg %s is not supported.', $alg));
        if ($kid === '')
            $kid = $app_name;
        $requested_scopes = $payload['scopes'] ?? null;
        $fingerprint      = hash('sha256', $pem);

        try {
            return $this->lock_manager_service->lock(
                self::RegistrationLockPrefix . $fingerprint,
                function () use ($caller_client_id, $requested_scopes, $pem, $raw_pem, $fingerprint, $app_name, $alg, $kid) {
                    try {
                        return $this->createClient($caller_client_id, $requested_scopes, $pem, $raw_pem, $fingerprint, $app_name, $alg, $kid);
                    } catch (UniqueConstraintViolationException $ex) {
                        // the key's lock expired while this registration ran, and another registration of
                        // the key committed first: the unique fingerprint refused this one's client
                        Log::warning(sprintf("ServiceClientRegistrationService::register another registration of key %s committed first", $fingerprint));
                        $answer = $this->tx_service->transaction(function () use ($caller_client_id, $fingerprint) {
                            $key = $this->public_key_repository->getByFingerprint($fingerprint);
                            if (!$key instanceof ClientPublicKey) return null;
                            return $this->answerExistingClient($this->getCaller($caller_client_id), $key->getOwner());
                        });
                        if (is_null($answer)) throw $ex;
                        return $answer;
                    }
                },
                self::RegistrationLockLifetime
            );
        } catch (UnacquiredLockException $ex) {
            throw new ValidationException('another registration of this public key is in progress, please retry.');
        }
    }

    /**
     * @throws UniqueConstraintViolationException when another registration of the key committed first
     */
    private function createClient(
        string $caller_client_id,
        $requested_scopes,
        string $pem,
        string $raw_pem,
        string $fingerprint,
        string $app_name,
        string $alg,
        string $kid
    ): RegisteredServiceClient
    {
        return $this->tx_service->transaction(function () use ($caller_client_id, $requested_scopes, $pem, $raw_pem, $fingerprint, $app_name, $alg, $kid) {
            // loaded inside the transaction: a retry can run on a new entity manager
            $caller = $this->getCaller($caller_client_id);

            // a repeat answers the existing client before the scope policy is checked, so a
            // retry still gets its client after the caller's list changed
            $existing_client = $this->getClientByPublicKey($pem, $raw_pem);
            if (!is_null($existing_client))
                return $this->answerExistingClient($caller, $existing_client);

            $scopes = $this->getRequestedScopes($caller, $requested_scopes);

            if (!is_null($this->client_repository->getByApplicationName($app_name)))
                throw new ValidationException('there is already another application with that name, please choose another one.');

            $owner = $caller->getOwner();
            $client = ClientFactory::build([
                'app_name'                        => $app_name,
                'app_description'                 => sprintf('Service client created by %s.', $caller->getApplicationName()),
                'application_type'                => IClient::ApplicationType_Service,
                'token_endpoint_auth_method'      => OAuth2Protocol::TokenEndpoint_AuthMethod_PrivateKeyJwt,
                'token_endpoint_auth_signing_alg' => $alg,
                'owner'                           => $owner,
            ]);
            // ClientFactory adds the default scopes (openid among them, a system scope): the
            // created client carries exactly the scopes the caller asked for and may give
            foreach ($this->scope_repository->getDefaults() as $default_scope)
                $client->removeScope($default_scope);
            foreach ($scopes as $scope)
                $client->addScope($scope);

            $client = $this->client_credential_generator->generate($client);
            $client->setCreatedByClient($caller);
            $client->setEditedBy($owner);

            $now = new DateTime('now', new DateTimeZone('UTC'));
            $valid_to = (clone $now)->add(new DateInterval(sprintf('P%dY', self::getPublicKeyLifetimeYears())));
            $public_key = ClientPublicKey::buildFromPEM(
                $kid,
                JSONWebKeyTypes::RSA,
                JSONWebKeyPublicKeyUseValues::Signature,
                $pem,
                $alg,
                true,
                $now,
                $valid_to
            );
            $public_key->setFingerprint($fingerprint);
            $client->addPublicKey($public_key);

            $this->client_repository->add($client);

            Log::info(sprintf("ServiceClientRegistrationService::register caller %s created client %s (%s)", $caller->getClientId(), $client->getClientId(), $app_name));

            return new RegisteredServiceClient($client, true);
        });
    }

    /**
     * @inheritDoc
     */
    public function revoke(string $caller_client_id, string $client_id): void
    {
        $client = $this->client_repository->getClientById(trim($client_id));
        // not found only when the client does not exist: the caller reads it as already deleted
        if (is_null($client))
            throw new EntityNotFoundException(sprintf('client %s not found.', $client_id));

        $caller = $this->client_repository->getClientById($caller_client_id);
        // a token issued before the caller was deactivated or locked still reaches this point
        if (is_null($caller) || !$caller->isActive() || $caller->isLocked())
            throw new ValidationException('the calling client is not allowed to delete clients.');
        if (!$client->wasCreatedBy($caller))
            throw new ValidationException(sprintf('client %s was not created by the calling client.', $client_id));

        // dispatches oauth2.client.delete, which revokes the client's tokens
        $this->client_service->delete(intval($client->getId()));

        Log::info(sprintf("ServiceClientRegistrationService::revoke caller %s revoked client %s", $caller->getClientId(), $client->getClientId()));
    }

    /**
     * The answer to a registration of a key that is already on a client.
     * @throws ValidationException when the caller did not create that client
     */
    private function answerExistingClient(Client $caller, Client $existing_client): RegisteredServiceClient
    {
        if (!$existing_client->wasCreatedBy($caller))
            throw new ValidationException('public key already exists on another client.');
        Log::debug(sprintf("ServiceClientRegistrationService::register caller %s already registered this key on client %s", $caller->getClientId(), $existing_client->getClientId()));
        return new RegisteredServiceClient($existing_client, false);
    }

    /**
     * @param string $caller_client_id
     * @return Client
     * @throws ValidationException
     */
    private function getCaller(string $caller_client_id): Client
    {
        $caller = $this->client_repository->getClientById($caller_client_id);
        if (is_null($caller) || !$caller->isActive() || $caller->isLocked())
            throw new ValidationException('the calling client is not allowed to create clients.');
        if (!$caller->hasOwner())
            throw new ValidationException('the calling client has no owner.');
        return $caller;
    }

    /**
     * The requested scopes must all be in the list configured for the caller, exist, be active,
     * not be system scopes and, when assigned by groups, be in an active scope group of the
     * caller's owner (who owns the created client).
     * @param Client $caller
     * @param mixed $requested
     * @return ApiScope[]
     * @throws ValidationException
     */
    private function getRequestedScopes(Client $caller, $requested): array
    {
        $allowed_by_caller = Config::get('oauth2.service_clients.allowed_scopes', []);
        $allowed = $allowed_by_caller[$caller->getClientId()] ?? null;
        if (!is_array($allowed) || count($allowed) === 0)
            throw new ValidationException('the calling client is not allowed to create clients.');

        if (!is_array($requested) || count($requested) === 0)
            throw new ValidationException('scopes is required.');

        $names = [];
        foreach ($requested as $name) {
            if (!is_string($name) || trim($name) === '')
                throw new ValidationException('scopes must be a list of scope names.');
            $names[] = trim($name);
        }
        $names = array_values(array_unique($names));

        foreach ($names as $name) {
            if (!in_array($name, $allowed, true))
                throw new ValidationException(sprintf('scope %s is not allowed for the calling client.', $name));
        }

        $scopes = [];
        foreach ($this->scope_repository->getByNames($names) as $scope) {
            if (!$scope instanceof ApiScope) continue;
            $scopes[$scope->getName()] = $scope;
        }

        foreach ($names as $name) {
            if (!isset($scopes[$name]))
                throw new ValidationException(sprintf('scope %s does not exist.', $name));
            if ($scopes[$name]->isSystem())
                throw new ValidationException(sprintf('scope %s can not be given to a service client.', $name));
            // the console's rule (ClientService::addClientScope): the client's owner gets a
            // group-assigned scope only from one of its active scope groups
            if ($scopes[$name]->isAssignedByGroups() && !$caller->getOwner()->isGroupScopeAllowed($scopes[$name]))
                throw new ValidationException(sprintf('scope %s is not allowed for the owner of the calling client.', $name));
        }

        return array_values($scopes);
    }

    /**
     * Normalizes the key to its PKCS8 PEM, so the same key is found whatever its PEM formatting.
     * @param mixed $pem
     * @return string
     * @throws ValidationException
     */
    private static function canonicalizePublicKey($pem): string
    {
        if (!is_string($pem) || trim($pem) === '')
            throw new ValidationException('public_key_pem is required.');
        try {
            $key = PublicKeyLoader::load(trim($pem));
        } catch (NoKeyLoadedException | \ValueError $ex) {
            throw new ValidationException('public_key_pem is not a valid RSA public key.');
        }
        if (!$key instanceof RSAPublicKey)
            throw new ValidationException('public_key_pem is not a valid RSA public key.');
        if ($key->getLength() <= self::MinPublicKeyLength)
            throw new ValidationException(sprintf('public_key_pem must be longer than %d bits.', self::MinPublicKeyLength));

        return trim(str_replace("\r\n", "\n", $key->toString('PKCS8')));
    }

    /**
     * The web console stores the PEM as pasted, so a key is also looked up as sent and in its PKCS1 form
     * (BEGIN RSA PUBLIC KEY), the other format the console accepts.
     * @param string $pem canonical PEM
     * @param string $raw_pem PEM as sent
     * @return Client|null
     */
    private function getClientByPublicKey(string $pem, string $raw_pem): ?Client
    {
        $pkcs1_pem = trim(str_replace("\r\n", "\n", PublicKeyLoader::load($pem)->toString('PKCS1')));
        foreach (array_unique([$pem, $pkcs1_pem, $raw_pem]) as $candidate) {
            $key = $this->public_key_repository->getByPEM($candidate);
            if ($key instanceof ClientPublicKey)
                return $key->getOwner();
        }
        return null;
    }

    private static function getPublicKeyLifetimeYears(): int
    {
        return max(1, intval(Config::get('oauth2.service_clients.public_key_lifetime_years', 10)));
    }
}
