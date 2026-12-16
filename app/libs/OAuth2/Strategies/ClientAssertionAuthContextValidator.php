<?php namespace OAuth2\Strategies;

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

use jwk\IJWK;
use OAuth2\Exceptions\InvalidClientAuthenticationContextException;
use OAuth2\Models\ClientAssertionAuthenticationContext;
use OAuth2\Models\ClientAuthenticationContext;
use utils\json_types\JsonValue;
use Utils\Services\ICacheService;

/**
 * Class ClientAssertionAuthContextValidator
 * @package OAuth2\Strategies
 */
abstract class ClientAssertionAuthContextValidator implements IClientAuthContextValidator
{
    /**
     * seconds since its iat during which an assertion is accepted
     */
    const AssertionMaxAge = 180;

    /**
     * extra seconds to remember a used jti, so it is never forgotten while its assertion is still accepted
     */
    const UsedJTIExtraLifetime = 60;

    const UsedJTICachePrefix = 'oauth2.client_assertion.jti:';

    /**
     * @var string
     */
    private $token_endpoint_url;

    /**
     * @var string
     */
    private $issuer;

    /**
     * @var ICacheService
     */
    private $cache_service;

    /**
     * @param string $token_endpoint_url
     * @return $this
     */
    public function setTokenEndpointUrl($token_endpoint_url)
    {
        $this->token_endpoint_url = $token_endpoint_url;
        return $this;
    }

    /**
     * @param string $issuer
     * @return $this
     */
    public function setIssuer($issuer)
    {
        $this->issuer = $issuer;
        return $this;
    }

    /**
     * @param ICacheService $cache_service
     * @return $this
     */
    public function setCacheService(ICacheService $cache_service)
    {
        $this->cache_service = $cache_service;
        return $this;
    }

    /**
     * @param ClientAuthenticationContext $context
     * @param  JsonValue $kid
     * @throws InvalidClientAuthenticationContextException
     * @return IJWK
     */
    abstract protected function getKey(ClientAuthenticationContext $context, JsonValue $kid = null);

    /**
     * @param ClientAuthenticationContext $context
     * @return bool
     * @throws InvalidClientAuthenticationContextException
     */
    public function validate(ClientAuthenticationContext $context)
    {
        if(!($context instanceof ClientAssertionAuthenticationContext))
            throw new InvalidClientAuthenticationContextException;

        if(empty($this->token_endpoint_url))
            throw new InvalidClientAuthenticationContextException('token_endpoint_url not set!');

        if(empty($this->issuer))
            throw new InvalidClientAuthenticationContextException('issuer not set!');

        if(is_null($this->cache_service))
            throw new InvalidClientAuthenticationContextException('cache_service not set!');

        if( $context->getClient()->getTokenEndpointAuthInfo()->getAuthenticationMethod() !== $context->getAuthType())
            return false;

        $jws          = $context->getAssertion();

        $client       = $context->getClient();

        $original_alg = $client->getTokenEndpointAuthInfo()->getSigningAlgorithm()->getName();

        if($original_alg !== $jws->getJOSEHeader()->getAlgorithm()->getString())
            return false;

        $key = $this->getKey
        (
            $context,
            $jws->getJOSEHeader()->getKeyID()
        );

        if(is_null($key))
            return false;

        $verified = $jws->setKey($key)->verify($original_alg);

        if(!$verified) return false;

        $claim_set = $jws->getClaimSet();
        $jti       = $claim_set->getJWTID();

        // RFC 7523 makes iat optional, but without it AssertionMaxAge cannot be checked, and the assertion could be
        // used again once its jti is forgotten
        if
        (
            is_null($claim_set->getSubject()) ||
            is_null($claim_set->getIssuedAt()) ||
            is_null($claim_set->getExpirationTime()) ||
            is_null($jti)
        )
            return false;

        $iss = $claim_set->getIssuer()->getString();

        if($iss !== $claim_set->getSubject()->getString())
            throw new InvalidClientAuthenticationContextException('iss not match with sub!');

        $audience = $context->getAudience();

        if(!in_array($this->token_endpoint_url, $audience, true) && !in_array($this->issuer, $audience, true))
            return false;

        if($jws->isExpired(self::AssertionMaxAge)) return false;

        // must be the last check: an assertion that is rejected does not use up its jti
        return $this->markAsUsed($iss, $jti);

    }

    /**
     * @param string $client_id
     * @param JsonValue $jti
     * @return bool false when the client already used this jti
     */
    private function markAsUsed(string $client_id, JsonValue $jti): bool
    {
        return (bool)$this->cache_service->addSingleValue
        (
            self::UsedJTICachePrefix . hash('sha256', json_encode([$client_id, $jti->getValue()])),
            '1',
            self::AssertionMaxAge + self::UsedJTIExtraLifetime
        );
    }
}