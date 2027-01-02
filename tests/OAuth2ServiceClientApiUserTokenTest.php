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
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Class OAuth2ServiceClientApiUserTokenTest
 * A token of a user application, even one holding oauth2-clients/write, can not use the service-client API.
 * @package Tests
 */
final class OAuth2ServiceClientApiUserTokenTest extends OAuth2ProtectedApiTestCase
{
    protected function getScopes()
    {
        return [IClientScopes::Write];
    }

    public function testAUserTokenIsForbiddenOnBothEndpoints(): void
    {
        // even with the user application listed, the endpoints only serve service accounts
        Config::set('oauth2.service_clients.allowed_scopes', [$this->client_id => ['groups/read-all']]);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $before = intval(DB::table('oauth2_client')->count());
        $headers = [
            'HTTP_Authorization' => ' Bearer ' . $this->access_token,
            'CONTENT_TYPE'       => 'application/json',
        ];

        $response = $this->action('POST', 'Api\OAuth2\OAuth2ClientApiController@create', [], [], [], [], $headers, json_encode([
            'app_name'       => 'sign-42',
            'public_key_pem' => openssl_pkey_get_details($key)['key'],
            'scopes'         => ['groups/read-all'],
        ]));
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('Only service accounts are allowed.', json_decode($response->getContent(), true)['error'] ?? null);

        $response = $this->action('DELETE', 'Api\OAuth2\OAuth2ClientApiController@delete', ['client_id' => 'any.openstack.client'], [], [], [], $headers);
        $this->assertSame(403, $response->getStatusCode());

        $this->assertSame($before, intval(DB::table('oauth2_client')->count()));
    }
}
