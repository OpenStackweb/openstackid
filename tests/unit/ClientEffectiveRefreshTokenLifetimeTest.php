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

use Models\OAuth2\Client;
use Services\Facades\ServerConfigurationService;
use Tests\BrowserKitTestCase;

/**
 * Class ClientEffectiveRefreshTokenLifetimeTest
 * Client owns the meaning of its refresh token lifetime override:
 * null inherits the server wide OAuth2.RefreshToken.Lifetime, 0 never expires, N is N seconds.
 * @package Tests\unit
 */
class ClientEffectiveRefreshTokenLifetimeTest extends BrowserKitTestCase
{
    private const GLOBAL_LIFETIME = 2592000;

    /**
     * @param int $times how many times the server setting is expected to be read
     */
    private function expectGlobalRead(int $times): void
    {
        ServerConfigurationService::shouldReceive('getConfigValue')
            ->with('OAuth2.RefreshToken.Lifetime')
            ->times($times)
            ->andReturn(self::GLOBAL_LIFETIME);
    }

    public function testNullOverrideInheritsTheServerSetting(): void
    {
        $this->expectGlobalRead(1);
        $client = new Client;
        $client->setRefreshTokenLifetime(null);
        $this->assertSame(self::GLOBAL_LIFETIME, $client->getEffectiveRefreshTokenLifetime());
    }

    public function testServerSettingIsReadAsInteger(): void
    {
        ServerConfigurationService::shouldReceive('getConfigValue')
            ->with('OAuth2.RefreshToken.Lifetime')
            ->once()
            ->andReturn('3600');
        $this->assertSame(3600, (new Client)->getEffectiveRefreshTokenLifetime());
    }

    public function testZeroOverrideMeansNeverExpiresEvenWithFiniteServerSetting(): void
    {
        $this->expectGlobalRead(0);
        $client = new Client;
        $client->setRefreshTokenLifetime(0);
        $this->assertSame(0, $client->getEffectiveRefreshTokenLifetime());
    }

    public function testPositiveOverrideWinsOverTheServerSetting(): void
    {
        $this->expectGlobalRead(0);
        $client = new Client;
        $client->setRefreshTokenLifetime(600);
        $this->assertSame(600, $client->getEffectiveRefreshTokenLifetime());
    }
}
