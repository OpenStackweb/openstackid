<?php namespace App\Http\Middleware;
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
use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;
/**
 * Requests reach the app through proxies on private addresses (cloudflared on dev, Cilium's
 * Envoy in prod), and each one appends the address that connected to it to X-Forwarded-For.
 * Trusting them makes $request->ip() the last address in that header that is not one of them:
 * the real client, which a client cannot forge by sending its own X-Forwarded-For.
 * Class TrustProxies
 * @package App\Http\Middleware
 */
final class TrustProxies extends Middleware
{
    /**
     * Trusted when TRUSTED_PROXIES lists no address: the private and loopback ranges among those that
     * UserIPHelperProvider::isPrivateAddress() treats as private (it also counts link-local and other
     * reserved ranges). Listed instead of Symfony's "private_ranges", which also trusts
     * 100.64.0.0/10: that is Tailscale's range, and a peer on the tailnet is not a proxy.
     */
    private const DefaultProxies = [
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
        '127.0.0.0/8',
        'fc00::/7',
        '::1',
    ];

    /**
     * Only the client address. Trusting X-Forwarded-Proto, Host, Port or Prefix would change the
     * URLs the app builds, which the OAuth2 redirects and the OIDC issuer depend on.
     * @var int
     */
    protected $headers = Request::HEADER_X_FORWARDED_FOR;

    /**
     * TRUSTED_PROXIES (config trustedproxy.proxies), a comma-separated list of addresses or CIDR
     * ranges, can narrow the proxies down to an environment's own. Any other entry is dropped:
     * Laravel's "*", "**" and "REMOTE_ADDR" trust whichever peer connects, and Symfony's
     * "private_ranges" and "PRIVATE_SUBNETS" trust the tailnet. A list with no address left falls
     * back to the defaults: trusting no proxy would make every client look like the proxy again, and
     * an empty result would make the parent class read the unfiltered value.
     * @return array<int, string>
     */
    protected function proxies()
    {
        $proxies = array_values(array_filter(
            array_map(trim(...), explode(',', (string) config('trustedproxy.proxies'))),
            fn (string $proxy) => filter_var(explode('/', $proxy, 2)[0], FILTER_VALIDATE_IP) !== false
        ));

        return $proxies === [] ? self::DefaultProxies : $proxies;
    }
}
