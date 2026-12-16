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
use jwk\JSONWebKeyPublicKeyUseValues;
use OAuth2\Exceptions\InvalidClientAuthenticationContextException;
use OAuth2\Models\ClientAssertionAuthenticationContext;
use OAuth2\Models\ClientAuthenticationContext;
use OAuth2\Services\IClientJWKSetReader;
use utils\json_types\JsonValue;

/**
 * Class ClientPrivateKeyAssertionAuthContextValidator
 * @package OAuth2\Strategies
 */
final class ClientPrivateKeyAssertionAuthContextValidator extends ClientAssertionAuthContextValidator
{

    /**
     * @var IClientJWKSetReader
     */
    private $jwks_reader;

    /**
     * @param IClientJWKSetReader $jwks_reader
     * @return $this
     */
    public function setJWKSetReader(IClientJWKSetReader $jwks_reader)
    {
        $this->jwks_reader = $jwks_reader;

        return $this;
    }

    /**
     * @param ClientAuthenticationContext $context
     * @param JsonValue $kid
     * @throws InvalidClientAuthenticationContextException
     * @return IJWK
     */
    protected function getKey(ClientAuthenticationContext $context, JsonValue $kid = null)
    {

        if(!($context instanceof ClientAssertionAuthenticationContext))
            throw new InvalidClientAuthenticationContextException;

        $client = $context->getClient();

        $jws    = $context->getAssertion();

        $alg    = $jws->getJOSEHeader()->getAlgorithm()->getString();

        if(!is_null($kid))
        {
            // no other stored key can verify an assertion that names its key
            $key = $client->getPublicKeyByIdentifier($kid->getValue());
            if
            (
                !is_null($key) &&
                $key->isActive() &&
                !$key->isExpired() &&
                $key->getUse() === JSONWebKeyPublicKeyUseValues::Signature &&
                // there is no algorithm for a key saved with "none"
                $key->getAlg()?->getName() === $alg
            )
                return $key->toJWK();
        }
        else
        {
            $key = $client->getCurrentPublicKeyByUse
            (
                JSONWebKeyPublicKeyUseValues::Signature,
                $alg
            );

            if(!is_null($key)) return $key->toJWK();
        }

        // no usable public key set, try with jwks_url ...
        if (is_null($this->jwks_reader))
        {
            throw new InvalidClientAuthenticationContextException('jwks_reader not set!');
        }

        $jwk_set = $this->jwks_reader->read($client);

        if(is_null($jwk_set)) return null;

        if(!is_null($kid))
        {
            $key = $jwk_set->getKeyById($kid->getValue());
            if(!is_null($key)) return $key;
        }

        foreach ($jwk_set->getKeys() as $key)
        {
            if
            (
                $key->getKeyUse()->getString() === JSONWebKeyPublicKeyUseValues::Signature &&
                $key->getAlgorithm()->getString() === $alg
            )
            {
                return $key;
            }
        }

        return null;
    }
}