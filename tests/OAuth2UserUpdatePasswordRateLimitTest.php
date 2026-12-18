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

use App\libs\OAuth2\IUserScopes;
use App\Services\Auth\ITwoFactorRateLimitService;
use Auth\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use LaravelDoctrine\ORM\Facades\EntityManager;

/**
 * PUT api/v1/users/me (OAuth2UserApiController@updateMe), the route event-site calls with an
 * access token to change the password: a wrong current_password counts against the
 * password_confirm limit of the token owner, with no session (SDS idp-mfa.md section 4.12).
 *
 * @package Tests
 */
final class OAuth2UserUpdatePasswordRateLimitTest extends OAuth2ProtectedApiTestCase
{
    private const PASSWORD     = '1Qaz2wsx!9';
    private const NEW_PASSWORD = 'NewP@ssw0rd!99';
    private const MAX_ATTEMPTS = 5;

    private int $owner_id;

    protected function getScopes()
    {
        return [
            'openid',
            IUserScopes::MeWrite,
        ];
    }

    protected function prepareForTests(): void
    {
        parent::prepareForTests();

        $owner = EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']);
        $this->owner_id = $owner->getId();
        $this->clearCounter();

        // the token is issued: from here on the request carries only the token, no session
        Auth::forgetGuards();
        Session::flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->owner_id))
            $this->clearCounter();
        parent::tearDown();
    }

    private function attempts(): int
    {
        return $this->app->make(ITwoFactorRateLimitService::class)
            ->getAttempts(ITwoFactorRateLimitService::ActionPasswordConfirm, $this->owner_id);
    }

    private function clearCounter(): void
    {
        $this->app->make(ITwoFactorRateLimitService::class)
            ->clear(ITwoFactorRateLimitService::ActionPasswordConfirm, $this->owner_id);
    }

    private function owner(): User
    {
        return EntityManager::getRepository(User::class)->find($this->owner_id);
    }

    private function changePassword(string $current_password)
    {
        return $this->action(
            "PUT",
            "Api\\OAuth2\\OAuth2UserApiController@updateMe",
            [],
            [],
            [],
            [],
            [
                "HTTP_Authorization" => " Bearer " . $this->access_token,
                "CONTENT_TYPE"       => "application/json",
            ],
            json_encode([
                'email'                 => 'sebastian.marcet@test.invalid',
                'current_password'      => $current_password,
                'password'              => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])
        );
    }

    public function testSixthWrongCurrentPasswordAnswers429NotAn500(): void
    {
        // the middleware limiter has no subject here: nothing logs the token owner into the session guard
        $this->assertNull(Auth::id());

        for ($i = 0; $i < self::MAX_ATTEMPTS; $i++) {
            $this->changePassword('not-the-password');
            $this->assertResponseStatus(412);
        }

        $response = $this->changePassword('not-the-password');
        $this->assertResponseStatus(429);
        $this->assertGreaterThan(0, (int)$response->headers->get('Retry-After'));

        // locked: not even the right password gets through until the window ends
        $this->changePassword(self::PASSWORD);
        $this->assertResponseStatus(429);
        $this->assertTrue($this->owner()->checkPassword(self::PASSWORD));
        $this->assertFalse($this->owner()->checkPassword(self::NEW_PASSWORD));
    }

    public function testCorrectCurrentPasswordWithinTheLimitChangesItAndDoesNotCount(): void
    {
        for ($i = 0; $i < self::MAX_ATTEMPTS - 1; $i++) {
            $this->changePassword('not-the-password');
            $this->assertResponseStatus(412);
        }

        $this->changePassword(self::PASSWORD);
        $this->assertResponseStatus(201);

        $this->assertTrue($this->owner()->checkPassword(self::NEW_PASSWORD));
        $this->assertSame(self::MAX_ATTEMPTS - 1, $this->attempts());
    }
}
