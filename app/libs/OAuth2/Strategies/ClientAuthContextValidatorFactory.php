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
use OAuth2\Exceptions\InvalidTokenEndpointAuthMethodException;
use OAuth2\Models\ClientAuthenticationContext;
use OAuth2\OAuth2Protocol;
use OAuth2\Services\IClientJWKSetReader;
use Illuminate\Support\Facades\Log;
use Utils\Services\ICacheService;
/**
 * Class ClientAuthContextValidatorFactory
 * @package OAuth2\Strategies
 */
final class ClientAuthContextValidatorFactory
{
    /**
     * @var string
     */
    static private $token_endpoint_url;

    /**
     * @var string
     */
    static private $issuer;

    /**
     * @var IClientJWKSetReader
     */
    static private $jwks_reader;

    /**
     * @var ICacheService
     */
    static private $cache_service;

    /**
     * @param string $token_endpoint_url
     */
    static public function setTokenEndpointUrl($token_endpoint_url)
    {
        self::$token_endpoint_url = $token_endpoint_url;
    }

    /**
     * @param string $issuer
     */
    static public function setIssuer($issuer)
    {
        self::$issuer = $issuer;
    }

    /**
     * @param IClientJWKSetReader $jwks_reader
     */
    static public function setJWKSetReader(IClientJWKSetReader $jwks_reader)
    {
        self::$jwks_reader = $jwks_reader;
    }

    /**
     * @param ICacheService $cache_service
     */
    static public function setCacheService(ICacheService $cache_service)
    {
        self::$cache_service = $cache_service;
    }

    /**
     * @param ClientAuthenticationContext $context
     * @return IClientAuthContextValidator
     * @throws InvalidTokenEndpointAuthMethodException
     */
    static public function build(ClientAuthenticationContext $context)
    {
        switch($context->getAuthType())
        {
            case OAuth2Protocol::TokenEndpoint_AuthMethod_ClientSecretBasic:
            case OAuth2Protocol::TokenEndpoint_AuthMethod_ClientSecretPost:
            {
                return new ClientPlainCredentialsAuthContextValidator;
            }
            break;
            case OAuth2Protocol::TokenEndpoint_AuthMethod_None:
            {
                if($context->getClient()->isPKCEEnabled())
                    return new ClientPKCEAuthContextValidator;
            }
            break;
            case OAuth2Protocol::TokenEndpoint_AuthMethod_ClientSecretJwt:
            {
                $validator =  new ClientSharedSecretAssertionAuthContextValidator;
                $validator->setTokenEndpointUrl(self::$token_endpoint_url);
                $validator->setIssuer(self::$issuer);
                $validator->setCacheService(self::$cache_service);
                return $validator;
            }
            break;
            case OAuth2Protocol::TokenEndpoint_AuthMethod_PrivateKeyJwt:
            {
                $validator = new ClientPrivateKeyAssertionAuthContextValidator;
                $validator->setTokenEndpointUrl(self::$token_endpoint_url);
                $validator->setIssuer(self::$issuer);
                $validator->setJWKSetReader(self::$jwks_reader );
                $validator->setCacheService(self::$cache_service);
                return $validator;
            }
            break;
        }
        throw new InvalidTokenEndpointAuthMethodException($context->getAuthType());
    }
}