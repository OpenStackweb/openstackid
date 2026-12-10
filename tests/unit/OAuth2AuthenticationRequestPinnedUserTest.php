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

use OAuth2\OAuth2Message;
use OAuth2\OAuth2Protocol;
use OAuth2\Requests\OAuth2AuthenticationRequest;
use OAuth2\Requests\OAuth2AuthorizationRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A request that names its user (login_hint / id_token_hint) cannot be handed to another
 * account: the consent screen hides "Switch account" and the switch endpoint refuses it.
 */
final class OAuth2AuthenticationRequestPinnedUserTest extends TestCase
{
    private function request(array $extra): OAuth2AuthenticationRequest
    {
        $params = array_merge([
            OAuth2Protocol::OAuth2Protocol_ResponseType => OAuth2Protocol::OAuth2Protocol_ResponseType_Code,
            OAuth2Protocol::OAuth2Protocol_ClientId => 'client',
            OAuth2Protocol::OAuth2Protocol_RedirectUri => 'https://rp.example.com/cb',
            OAuth2Protocol::OAuth2Protocol_Scope => 'openid profile',
            OAuth2Protocol::OAuth2Protocol_State => 'state',
        ], $extra);

        return new OAuth2AuthenticationRequest(new OAuth2AuthorizationRequest(new OAuth2Message($params)));
    }

    public static function pinnedProvider(): array
    {
        return [
            'login_hint email'        => [[OAuth2Protocol::OAuth2Protocol_LoginHint => 'user@example.com']],
            // "0" is falsy for empty(): it must still count as a hint
            'login_hint "0"'          => [[OAuth2Protocol::OAuth2Protocol_LoginHint => '0']],
            'id_token_hint'           => [[OAuth2Protocol::OAuth2Protocol_IDTokenHint => 'header.payload.signature']],
        ];
    }

    #[DataProvider('pinnedProvider')]
    public function testRequestNamingAUserIsPinned(array $hint): void
    {
        $this->assertTrue($this->request($hint)->isPinnedToUser());
    }

    public static function notPinnedProvider(): array
    {
        return [
            'no hints'           => [[]],
            'empty login_hint'   => [[OAuth2Protocol::OAuth2Protocol_LoginHint => '']],
            'blank login_hint'   => [[OAuth2Protocol::OAuth2Protocol_LoginHint => '   ']],
        ];
    }

    #[DataProvider('notPinnedProvider')]
    public function testRequestWithoutAUserHintIsNotPinned(array $hint): void
    {
        $this->assertFalse($this->request($hint)->isPinnedToUser());
    }
}
