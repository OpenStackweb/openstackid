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

use OAuth2\Models\AuthorizationCode;
use Tests\TestCase;

/**
 * An authorization code carries whether its auth_time is a "remember me" restoration
 * rather than an authentication, through the cache payload it is stored as.
 */
final class AuthorizationCodeRecalledTest extends TestCase
{
    private function build(bool $recalled): AuthorizationCode
    {
        return AuthorizationCode::create(
            42, 'client', 'openid', '', 'https://rp/cb',
            'online', 'auto', false, 600, null, null, 'code', false, 1700000000, null, null, null,
            $recalled
        );
    }

    /** Redis hashes hand every value back as a string, a missing field as null. */
    private function throughTheCache(AuthorizationCode $code): AuthorizationCode
    {
        $payload = array_map(fn($v) => is_null($v) ? null : (string)(is_bool($v) ? (int)$v : $v), $code->toArray());
        $payload = array_intersect_key($payload, array_flip(AuthorizationCode::getKeys()));
        $payload['value'] = 'code-value';
        return AuthorizationCode::load($payload);
    }

    public function testRecalledSurvivesTheCachePayload(): void
    {
        $this->assertTrue($this->throughTheCache($this->build(true))->isAuthTimeRecalled());
    }

    public function testAuthenticatedStaysNotRecalled(): void
    {
        $code = $this->throughTheCache($this->build(false));
        $this->assertFalse($code->isAuthTimeRecalled());
        $this->assertSame(1700000000, intval($code->getAuthTime()));
    }

    /** A code stored before the field existed (or reloaded from a token payload) has no value for it. */
    public function testCodeWithoutTheFieldIsNotRecalled(): void
    {
        $payload = array_fill_keys(AuthorizationCode::getKeys(), null);
        $payload['value'] = 'code-value';
        $payload['lifetime'] = 600;
        $this->assertFalse(AuthorizationCode::load($payload)->isAuthTimeRecalled());
        unset($payload['auth_time_recalled']);
        $this->assertFalse(AuthorizationCode::load($payload)->isAuthTimeRecalled());
    }
}
