<?php namespace Tests;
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
use Services\Utils\ServerConfigurationService;
/**
 * Class StubServerConfigurationService
 */
class StubServerConfigurationService extends ServerConfigurationService
{

    public function getConfigValue($value)
    {
        if ($value === 'OAuth2.AccessToken.Lifetime' && isset($_ENV['access.token.lifetime'])) {
            return intval($_ENV['access.token.lifetime']);
        }

        if ($value === 'OAuth2.AccessToken.RefreshJitter' && isset($_ENV['access.token.refresh.jitter'])) {
            return intval($_ENV['access.token.refresh.jitter']);
        }

        if ($value === 'OAuth2.RefreshToken.Lifetime' && isset($_ENV['refresh.token.lifetime'])) {
            return intval($_ENV['refresh.token.lifetime']);
        }

        if ($value === 'OAuth2.AccessToken.Revoked.Lifetime' && isset($_ENV['access.token.revoked.lifetime'])) {
            return intval($_ENV['access.token.revoked.lifetime']);
        }

        if ($value === 'OAuth2.IdToken.Lifetime' && isset($_ENV['id.token.lifetime'])) {
            return intval($_ENV['id.token.lifetime']);
        }

        return parent::getConfigValue($value);
    }
}