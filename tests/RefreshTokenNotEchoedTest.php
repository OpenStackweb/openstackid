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

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LaravelDoctrine\ORM\Facades\EntityManager;
use OAuth2\OAuth2Protocol;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Traits\OAuth2CodeFlow;

/**
 * Class RefreshTokenNotEchoedTest
 * The error answered for a refresh token that is rejected does not carry the token: it reaches the logs, and a
 * token presented by another client is still valid for its own.
 * @package Tests
 */
final class RefreshTokenNotEchoedTest extends OpenStackIDBaseTestCase
{
    use OAuth2CodeFlow;

    public static function rejectedTokenProvider(): array
    {
        return [
            'refresh, unknown'                       => ['token', 'unknown'],
            'refresh, void'                          => ['token', 'void'],
            'refresh, of another client'             => ['token', 'foreign'],
            'revocation, unknown'                    => ['revoke', 'unknown'],
            'revocation with hint, of another client' => ['revoke', 'foreign'],
            // without the right hint the token is looked up as an access token first
            'revocation without hint, of another client'           => ['revoke', 'foreign', null],
            'revocation with access token hint, of another client' => ['revoke', 'foreign', OAuth2Protocol::OAuth2Protocol_AccessToken],
        ];
    }

    #[DataProvider('rejectedTokenProvider')]
    public function testTheErrorDoesNotEchoTheRefreshToken(
        string $endpoint,
        string $case,
        ?string $hint = OAuth2Protocol::OAuth2Protocol_RefreshToken
    ): void
    {
        [, $refresh_token] = $this->issueTokens();
        $row = DB::table('oauth2_refresh_token')->where('value', hash('sha256', $refresh_token));

        if ($case === 'unknown')
            $refresh_token = 'unknown-refresh-token';
        if ($case === 'void')
            $row->update(['void' => 1]);
        if ($case === 'foreign') {
            $other = DB::table('oauth2_client')->where('client_id', '!=', self::ClientId)->value('id');
            $row->update(['client_id' => $other]);
            // this process still holds the entity it issued: read it again, as a new request would
            EntityManager::clear();
            EntityManager::getCache()->evictEntityRegions();
        }

        $logged = [];
        Log::listen(function (MessageLogged $log) use (&$logged, $refresh_token) {
            if (str_contains($log->message, $refresh_token))
                $logged[] = substr($log->message, 0, 200);
        });

        if ($endpoint === 'token') {
            $response = $this->refresh($refresh_token);
        } else {
            $this->asClientOnly();
            $params = ['token' => $refresh_token];
            if (!is_null($hint)) $params['token_type_hint'] = $hint;
            $response = $this->action("POST", "OAuth2\OAuth2ProviderController@revoke", $params, [], [], [],
                $this->clientAuthHeader());
        }

        // the revocation endpoint always answers OK
        if ($endpoint === 'token')
            $this->assertGreaterThanOrEqual(400, $response->getStatusCode());
        $this->assertStringNotContainsString($refresh_token, $response->getContent());
        $this->assertSame([], $logged);
    }
}
