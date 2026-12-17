<?php namespace Tests;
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
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
/**
 * Every request reaches the app through proxies on private addresses: cloudflared on dev,
 * Cilium's Envoy in prod. Each of them appends the address that connected to it to
 * X-Forwarded-For, so the client is the last entry that is not one of those proxies.
 * Class TrustProxiesTest
 * @package Tests
 */
final class TrustProxiesTest extends BrowserKitTestCase
{
    private const IpRoute = '/__tests/trust-proxies/ip';
    private const UrlRoute = '/__tests/trust-proxies/url';
    private const ThrottledRoute = '/__tests/trust-proxies/throttled';

    protected function setUp(): void
    {
        parent::setUp();
        Route::get(self::IpRoute, fn (Request $request) => response($request->ip()));
        Route::get(self::UrlRoute, fn (Request $request) => response()->json([
            'scheme_and_host' => $request->getSchemeAndHttpHost(),
            'secure' => $request->isSecure(),
            'base_url' => $request->getBaseUrl(),
        ]));
        Route::get(self::ThrottledRoute, fn () => response('ok'))->middleware('throttle:2,1');
    }

    public static function proxiedRequests(): array
    {
        return [
            'cloudflared on dev' => ['172.30.0.25', '203.0.113.7', '203.0.113.7'],
            'Envoy in prod' => ['10.130.3.45', '203.0.113.7', '203.0.113.7'],
            'a value the client sent, then the one the proxy appended' => ['10.130.3.45', '198.51.100.1, 203.0.113.7', '203.0.113.7'],
            'a private hop after the client' => ['10.130.3.45', '203.0.113.7, 192.168.1.10', '203.0.113.7'],
            'an invalid value the client sent' => ['10.130.3.45', 'unknown, 203.0.113.7', '203.0.113.7'],
            'a proxy on the loopback' => ['127.0.0.1', '203.0.113.7', '203.0.113.7'],
            'a proxy on IPv6' => ['fd00::5', '2001:db8::7', '2001:db8::7'],
        ];
    }

    #[DataProvider('proxiedRequests')]
    public function testTheClientIsTheLastAddressThatIsNotAProxy(string $remote_addr, string $forwarded_for, string $client): void
    {
        $response = $this->call('GET', self::IpRoute, [], [], [], [
            'REMOTE_ADDR' => $remote_addr,
            'HTTP_X_FORWARDED_FOR' => $forwarded_for,
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($client, $response->getContent());
    }

    public static function untrustedPeers(): array
    {
        return [
            'a public address' => ['198.51.100.20'],
            // Tailscale's range: a peer on the tailnet is not one of the proxies
            'a shared address space one' => ['100.114.175.77'],
        ];
    }

    #[DataProvider('untrustedPeers')]
    public function testAPeerThatIsNotAProxyCannotSetTheClientAddress(string $remote_addr): void
    {
        $response = $this->call('GET', self::IpRoute, [], [], [], [
            'REMOTE_ADDR' => $remote_addr,
            'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
        ]);

        $this->assertSame($remote_addr, $response->getContent());
    }

    public static function configuredProxies(): array
    {
        return [
            'the configured proxy' => ['172.30.0.25', '203.0.113.7'],
            'an address in a configured range' => ['10.130.3.45', '203.0.113.7'],
            // private, so trusted by default, but not in the configured list
            'a private address that is not configured' => ['192.168.1.10', '192.168.1.10'],
        ];
    }

    #[DataProvider('configuredProxies')]
    public function testTheProxiesCanBeSetFromTheConfiguration(string $remote_addr, string $client): void
    {
        config(['trustedproxy.proxies' => ' 172.30.0.25 , 10.130.0.0/16 ']);

        $response = $this->call('GET', self::IpRoute, [], [], [], [
            'REMOTE_ADDR' => $remote_addr,
            'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
        ]);

        $this->assertSame($client, $response->getContent());
    }

    public static function tokensThatTrustOtherPeers(): array
    {
        return [
            // Laravel's, they trust whichever peer connects
            '"*"' => ['*', '198.51.100.20'],
            '"**"' => ['**', '198.51.100.20'],
            '"REMOTE_ADDR"' => ['REMOTE_ADDR', '198.51.100.20'],
            '"REMOTE_ADDR" after a range' => ['10.0.0.0/8, REMOTE_ADDR', '198.51.100.20'],
            // Symfony's, they include Tailscale's range
            '"private_ranges"' => ['private_ranges', '100.114.175.77'],
            '"PRIVATE_SUBNETS"' => ['PRIVATE_SUBNETS', '100.114.175.77'],
        ];
    }

    #[DataProvider('tokensThatTrustOtherPeers')]
    public function testOnlyAddressesAndRangesAreReadFromTheConfiguration(string $configured, string $remote_addr): void
    {
        config(['trustedproxy.proxies' => $configured]);

        $response = $this->call('GET', self::IpRoute, [], [], [], [
            'REMOTE_ADDR' => $remote_addr,
            'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
        ]);

        $this->assertSame($remote_addr, $response->getContent());
    }

    public static function configurationsWithoutAddresses(): array
    {
        return [
            'unset' => [null],
            'empty' => [''],
            'blank' => ['  '],
            'only a wildcard' => ['*'],
            'only a value that is not an address' => ['not-an-address'],
        ];
    }

    #[DataProvider('configurationsWithoutAddresses')]
    public function testAConfigurationWithoutAddressesTrustsTheDefaultRanges(?string $configured): void
    {
        // trusting no proxy would make every client look like the proxy again
        config(['trustedproxy.proxies' => $configured]);

        $response = $this->call('GET', self::IpRoute, [], [], [], [
            'REMOTE_ADDR' => '10.130.3.45',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
        ]);

        $this->assertSame('203.0.113.7', $response->getContent());
    }

    public function testTheForwardedSchemeHostPortAndPrefixAreIgnored(): void
    {
        // the OAuth2 redirects and the OIDC issuer are built from these
        $response = $this->call('GET', self::UrlRoute, [], [], [], [
            'REMOTE_ADDR' => '10.130.3.45',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'attacker.example',
            'HTTP_X_FORWARDED_PORT' => '8443',
            'HTTP_X_FORWARDED_PREFIX' => '/attacker',
        ]);

        $this->assertSame([
            'scheme_and_host' => 'http://localhost',
            'secure' => false,
            'base_url' => '',
        ], json_decode($response->getContent(), true));
    }

    public function testEachClientBehindTheProxyHasItsOwnRateLimit(): void
    {
        $client_a = ['REMOTE_ADDR' => '172.30.0.25', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7'];
        $client_b = ['REMOTE_ADDR' => '172.30.0.25', 'HTTP_X_FORWARDED_FOR' => '203.0.113.8'];

        $statuses = [];
        foreach ([$client_a, $client_a, $client_a, $client_b] as $client) {
            $statuses[] = $this->call('GET', self::ThrottledRoute, [], [], [], $client)->getStatusCode();
        }

        $this->assertSame([200, 200, 429, 200], $statuses);
    }
}
