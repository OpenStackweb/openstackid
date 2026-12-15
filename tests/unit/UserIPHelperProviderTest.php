<?php
namespace Tests\unit;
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

use App\Http\Utils\UserIPHelperProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Class UserIPHelperProviderTest
 * @package Tests\unit
 */
final class UserIPHelperProviderTest extends TestCase
{
    public static function requests(): array
    {
        return [
            // prod: the k8s gateway appends the client after any forged entries (verified on
            // idp.prod.fnvirtual.com: a forged 203.0.113.7 arrived as "203.0.113.7,<client>")
            'gateway, forged entry on the left' => ['10.130.0.50', '203.0.113.7, 186.57.101.62', '186.57.101.62'],
            'gateway, single entry'             => ['10.130.0.50', '64.126.25.10', '64.126.25.10'],
            'tunnel on a docker network'        => ['172.30.0.25', '2001:db8::7', '2001:db8::7'],
            'loopback proxy'                    => ['127.0.0.1', '198.51.100.4', '198.51.100.4'],
            // no proxy in front: the forwarded header is the client's own and is ignored
            'public peer ignores the header'    => ['198.51.100.9', '203.0.113.7', '198.51.100.9'],
            // nothing usable from the proxy: every client shares the proxy's address
            'proxy without the header'          => ['10.130.0.50', null, '10.130.0.50'],
            'proxy with an invalid last entry'  => ['10.130.0.50', '203.0.113.7, unknown', '10.130.0.50'],
            'proxy with a trailing comma'       => ['10.130.0.50', '203.0.113.7,', '10.130.0.50'],
        ];
    }

    #[DataProvider('requests')]
    public function testEdgeClientIpIsTheAddressTheEdgeProxySaw(string $remote_addr, ?string $forwarded_for, string $expected): void
    {
        $server = ['REMOTE_ADDR' => $remote_addr];
        if (!is_null($forwarded_for)) {
            $server['HTTP_X_FORWARDED_FOR'] = $forwarded_for;
        }
        $this->app->instance('request', Request::create('/auth/login', 'POST', [], [], [], $server));
        Facade::clearResolvedInstance('request');

        $this->assertSame($expected, (new UserIPHelperProvider())->getEdgeClientIpAddress());
    }

    public function testEdgeClientIpIgnoresTheClientIpHeader(): void
    {
        // getCurrentUserIpAddress() takes Client-IP first; a limit keyed by it can be dodged
        // by sending a new value on every request
        $this->app->instance('request', Request::create('/auth/login', 'POST', [], [], [], [
            'REMOTE_ADDR'          => '10.130.0.50',
            'HTTP_CLIENT_IP'       => '203.0.113.99',
            'HTTP_X_FORWARDED_FOR' => '186.57.101.62',
        ]));
        Facade::clearResolvedInstance('request');

        $this->assertSame('186.57.101.62', (new UserIPHelperProvider())->getEdgeClientIpAddress());
    }
}
