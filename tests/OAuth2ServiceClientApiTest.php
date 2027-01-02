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

use App\libs\OAuth2\IClientScopes;
use App\libs\OAuth2\IGroupScopes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use LaravelDoctrine\ORM\Facades\EntityManager;
use OAuth2\Models\ClientAssertionAuthenticationContext;
use OAuth2\OAuth2Protocol;
use OAuth2\Repositories\IClientRepository;
use OAuth2\Services\ITokenService;

/**
 * Class OAuth2ServiceClientApiTest
 * POST/DELETE /api/v1/clients over HTTP. The calling service is the seeded SERVICE client, which gets
 * its token with client_credentials as stream-api does; the created client then gets its own token
 * with client_credentials + private_key_jwt.
 * @package Tests
 */
final class OAuth2ServiceClientApiTest extends OpenStackIDBaseTestCase
{
    private const CallerClientId     = '11z87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';
    private const CallerClientSecret = '11c/6Y5N7kOtGKhg11c/6Y5N7kOtGKhg11c/6Y5N7kOtGKhg11c/6Y5N7kOtGKhg';
    private const ConsoleClientId    = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';

    /** @var string[] name => private key PEM */
    private static array $private_keys = [];
    /** @var string[] name => public key PEM */
    private static array $public_keys = [];

    private string $caller_token;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        foreach (['sign' => 2048, 'weak' => 1024] as $name => $bits) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]);
            openssl_pkey_export($key, self::$private_keys[$name]);
            self::$public_keys[$name] = openssl_pkey_get_details($key)['key'];
        }
    }

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        Config::set('oauth2.service_clients.allowed_scopes', [
            self::CallerClientId => [IGroupScopes::ReadAll, 'users-read-all'],
        ]);
        $this->caller_token = $this->callerToken([IClientScopes::Write]);
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private function callerToken(array $scopes): string
    {
        $response = $this->action(
            'POST',
            'OAuth2\OAuth2ProviderController@token',
            [
                OAuth2Protocol::OAuth2Protocol_GrantType => OAuth2Protocol::OAuth2Protocol_GrantType_ClientCredentials,
                OAuth2Protocol::OAuth2Protocol_Scope     => implode(' ', $scopes),
            ],
            [],
            [],
            [],
            ['HTTP_Authorization' => ' Basic ' . base64_encode(self::CallerClientId . ':' . self::CallerClientSecret)]
        );
        $this->assertResponseStatus(200);
        return json_decode($response->getContent())->access_token;
    }

    private function createClient(array $data, ?string $token = null)
    {
        $response = $this->action(
            'POST',
            'Api\OAuth2\OAuth2ClientApiController@create',
            [],
            [],
            [],
            [],
            [
                'HTTP_Authorization' => ' Bearer ' . ($token ?? $this->caller_token),
                'CONTENT_TYPE'       => 'application/json',
            ],
            json_encode($data)
        );
        return json_decode($response->getContent(), true);
    }

    private function revokeClient(string $client_id, ?string $token = null)
    {
        $response = $this->action(
            'DELETE',
            'Api\OAuth2\OAuth2ClientApiController@delete',
            ['client_id' => $client_id],
            [],
            [],
            [],
            ['HTTP_Authorization' => ' Bearer ' . ($token ?? $this->caller_token)]
        );
        return $response;
    }

    private function signPayload(array $overrides = []): array
    {
        return array_merge([
            'app_name'       => 'sign-42',
            'public_key_pem' => self::$public_keys['sign'],
            'scopes'         => [IGroupScopes::ReadAll],
        ], $overrides);
    }

    private function clientCount(): int
    {
        return intval(DB::table('oauth2_client')->count());
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * client_credentials + private_key_jwt, signed with the private key of the sign
     */
    private function requestTokenAs(string $client_id, string $kid): object
    {
        $header = ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid];
        $claims = [
            'iss' => $client_id,
            'sub' => $client_id,
            'aud' => URL::action('OAuth2\OAuth2ProviderController@token'),
            'iat' => time(),
            'exp' => time() + 60,
            'jti' => bin2hex(random_bytes(16)),
        ];
        $input = self::base64Url(json_encode($header, JSON_UNESCAPED_SLASHES)) . '.' . self::base64Url(json_encode($claims, JSON_UNESCAPED_SLASHES));
        openssl_sign($input, $signature, self::$private_keys['sign'], OPENSSL_ALGO_SHA256);

        $response = $this->action('POST', 'OAuth2\OAuth2ProviderController@token', [
            OAuth2Protocol::OAuth2Protocol_GrantType           => OAuth2Protocol::OAuth2Protocol_GrantType_ClientCredentials,
            OAuth2Protocol::OAuth2Protocol_Scope               => IGroupScopes::ReadAll,
            OAuth2Protocol::OAuth2Protocol_ClientAssertionType => ClientAssertionAuthenticationContext::RegisteredAssertionType,
            OAuth2Protocol::OAuth2Protocol_ClientAssertion     => $input . '.' . self::base64Url($signature),
        ]);
        return json_decode($response->getContent());
    }

    private function getGroupsWith(string $token): int
    {
        $response = $this->action('GET', 'Api\OAuth2\OAuth2GroupApiController@getAll', [], [], [], [], [
            'HTTP_Authorization' => ' Bearer ' . $token,
        ]);
        return $response->getStatusCode();
    }

    // ------------------------------------------------------------------
    // create
    // ------------------------------------------------------------------

    public function testCreateAnswers201WithTheClientIdAndNoSecret(): void
    {
        $before = $this->clientCount();

        $body = $this->createClient($this->signPayload());

        $this->assertResponseStatus(201);
        $this->assertNotEmpty($body['client_id']);
        $this->assertArrayNotHasKey('client_secret', $body);
        $this->assertStringNotContainsString('secret', json_encode($body));
        $this->assertSame('sign-42', $body['app_name']);
        $this->assertSame('SERVICE', $body['application_type']);
        $this->assertSame(OAuth2Protocol::TokenEndpoint_AuthMethod_PrivateKeyJwt, $body['token_endpoint_auth_method']);
        $this->assertSame([IGroupScopes::ReadAll], $body['scopes']);
        $this->assertSame($before + 1, $this->clientCount());
    }

    public function testTheSameRequestAgainAnswers200WithTheSameClient(): void
    {
        $first = $this->createClient($this->signPayload());
        $this->assertResponseStatus(201);
        $count = $this->clientCount();

        $second = $this->createClient($this->signPayload());

        $this->assertResponseStatus(200);
        $this->assertSame($first['client_id'], $second['client_id']);
        $this->assertSame($count, $this->clientCount());
    }

    public function testTheCreatedClientGetsATokenAndLosesItWhenRevoked(): void
    {
        $client_id = $this->createClient($this->signPayload())['client_id'];
        $this->assertResponseStatus(201);

        $token = $this->requestTokenAs($client_id, 'sign-42');
        $this->assertResponseStatus(200);
        $this->assertNotEmpty($token->access_token);
        $this->assertSame(200, $this->getGroupsWith($token->access_token));

        $response = $this->revokeClient($client_id);
        $this->assertSame(204, $response->getStatusCode());

        // the current token is rejected and no new one is issued
        $this->assertNotEquals(200, $this->getGroupsWith($token->access_token));
        $denied = $this->requestTokenAs($client_id, 'sign-42');
        $this->assertResponseStatus(400);
        $this->assertObjectNotHasProperty('access_token', $denied);
    }

    public function testAScopeOutsideTheListIsRejectedAndCreatesNothing(): void
    {
        $before = $this->clientCount();

        $this->createClient($this->signPayload(['scopes' => [IGroupScopes::ReadAll, 'users/write']]));

        $this->assertResponseStatus(412);
        $this->assertSame($before, $this->clientCount());
    }

    public function testAnInvalidKeyIsRejectedAndCreatesNothing(): void
    {
        $before = $this->clientCount();

        $this->createClient($this->signPayload(['public_key_pem' => "-----BEGIN PUBLIC KEY-----\nnot a key\n-----END PUBLIC KEY-----"]));
        $this->assertResponseStatus(412);

        $this->createClient($this->signPayload(['public_key_pem' => self::$public_keys['weak']]));
        $this->assertResponseStatus(412);

        $this->assertSame($before, $this->clientCount());
    }

    public function testAKeyThatIsNotAStringIsRejected(): void
    {
        $before = $this->clientCount();

        $this->createClient($this->signPayload(['public_key_pem' => [self::$public_keys['sign']]]));

        $this->assertResponseStatus(412);
        $this->assertSame($before, $this->clientCount());
    }

    public function testAnApplicationNameWithHtmlIsRejected(): void
    {
        $before = $this->clientCount();

        // the name is shown to administrators, as on the locked clients page
        foreach (['<script>alert(1)</script>', '<img src=x onerror=alert(1)>', ['sign-42']] as $app_name) {
            $this->createClient($this->signPayload(['app_name' => $app_name]));
            $this->assertResponseStatus(412);
        }

        $this->assertSame($before, $this->clientCount());
    }

    public function testAKeyIdWithHtmlIsRejected(): void
    {
        $before = $this->clientCount();

        // the key id is shown unescaped in the client editor
        foreach (['<img src=x onerror=alert(1)>', '"><script>alert(1)</script>', ['sign-42-key']] as $kid) {
            $this->createClient($this->signPayload(['kid' => $kid]));
            $this->assertResponseStatus(412);
        }
        $this->assertSame($before, $this->clientCount());

        $this->createClient($this->signPayload(['kid' => 'sign-42-key']));
        $this->assertResponseStatus(201);
    }

    public function testAMissingFieldIsRejected(): void
    {
        $payload = $this->signPayload();
        unset($payload['scopes']);

        $this->createClient($payload);

        $this->assertResponseStatus(412);
    }

    public function testATokenWithoutTheScopeIsForbidden(): void
    {
        $token = $this->callerToken([IGroupScopes::ReadAll]);
        $before = $this->clientCount();

        $this->createClient($this->signPayload(), $token);
        $this->assertResponseStatus(403);

        $this->assertSame(403, $this->revokeClient(self::ConsoleClientId, $token)->getStatusCode());
        $this->assertSame($before, $this->clientCount());
    }

    // ------------------------------------------------------------------
    // revoke
    // ------------------------------------------------------------------

    public function testRevokeOfAConsoleClientAnswers412AndKeepsIt(): void
    {
        $before = $this->clientCount();

        // 404 is kept for a client that does not exist, which the caller reads as already deleted
        $this->assertSame(412, $this->revokeClient(self::ConsoleClientId)->getStatusCode());

        $this->assertSame($before, $this->clientCount());
        $this->assertSame(1, intval(DB::table('oauth2_client')->where('client_id', self::ConsoleClientId)->count()));
    }

    public function testRevokeOfAnUnknownClientAnswers404(): void
    {
        $this->assertSame(404, $this->revokeClient('does-not-exist.openstack.client')->getStatusCode());
    }

    public function testRevokeTwiceAnswers404TheSecondTime(): void
    {
        $client_id = $this->createClient($this->signPayload())['client_id'];

        $this->assertSame(204, $this->revokeClient($client_id)->getStatusCode());
        $this->assertSame(404, $this->revokeClient($client_id)->getStatusCode());
    }

    // ------------------------------------------------------------------
    // idp:delete-client, for a client the caller can no longer revoke
    // ------------------------------------------------------------------

    /**
     * the created client is reassigned to another creator, as when the caller is replaced by a client
     * with another client_id: the caller's revoke answers 412 from then on
     */
    private function orphan(string $client_id): void
    {
        $clients = $this->app->make(IClientRepository::class);
        $clients->getClientById($client_id)->setCreatedByClient($clients->getClientById(self::ConsoleClientId));
        EntityManager::flush();
        EntityManager::clear();
    }

    public function testTheDeleteCommandDeletesAClientTheCallerCanNoLongerRevoke(): void
    {
        $client_id = $this->createClient($this->signPayload())['client_id'];
        $this->assertResponseStatus(201);
        $token = $this->requestTokenAs($client_id, 'sign-42');
        $this->assertSame(200, $this->getGroupsWith($token->access_token));
        $this->orphan($client_id);
        $this->assertSame(412, $this->revokeClient($client_id)->getStatusCode());
        $before = $this->clientCount();

        $code = Artisan::call('idp:delete-client', ['client_id' => $client_id, '--reason' => 'sign 42 stolen']);

        $this->assertSame(0, $code);
        $this->assertStringContainsString($client_id, Artisan::output());
        $this->assertSame($before - 1, $this->clientCount());
        // its token is rejected, no new one is issued, and the caller reads it as already deleted
        $this->assertNotEquals(200, $this->getGroupsWith($token->access_token));
        $this->requestTokenAs($client_id, 'sign-42');
        $this->assertResponseStatus(400);
        $this->assertSame(404, $this->revokeClient($client_id)->getStatusCode());
    }

    /**
     * as in a new Artisan process: nothing has built the token service yet, and its constructor is what
     * registers the oauth2.client.delete listener that revokes a deleted client's tokens
     */
    private function startAsANewProcess(): void
    {
        $this->app->forgetInstance(ITokenService::class);
        Event::forget('oauth2.client.delete');
    }

    public function testTheDeleteCommandRevokesTheClientsTokensInANewProcess(): void
    {
        $client_id = $this->createClient($this->signPayload())['client_id'];
        $this->assertResponseStatus(201);
        $token = $this->requestTokenAs($client_id, 'sign-42');
        $this->assertSame(200, $this->getGroupsWith($token->access_token));
        $this->startAsANewProcess();

        $code = Artisan::call('idp:delete-client', ['client_id' => $client_id, '--reason' => 'sign 42 stolen']);

        $this->assertSame(0, $code);
        // the token the IdP keeps in its cache is revoked too, not only the client
        $this->assertNotEquals(200, $this->getGroupsWith($token->access_token));
    }

    public function testTheDeleteCommandWithoutAReasonDeletesNothing(): void
    {
        $before = $this->clientCount();

        foreach ([[], ['--reason' => '  ']] as $options) {
            $code = Artisan::call('idp:delete-client', ['client_id' => self::ConsoleClientId] + $options);
            $this->assertSame(1, $code);
        }

        $this->assertSame($before, $this->clientCount());
        $this->assertSame(1, intval(DB::table('oauth2_client')->where('client_id', self::ConsoleClientId)->count()));
    }

    public function testTheDeleteCommandOfAnUnknownClientFails(): void
    {
        $before = $this->clientCount();

        $code = Artisan::call('idp:delete-client', ['client_id' => 'does-not-exist.openstack.client', '--reason' => 'cleanup']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('not found', Artisan::output());
        $this->assertSame($before, $this->clientCount());
    }
}
