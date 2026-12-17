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

use App\Services\Auth\IUserService;
use Auth\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use LaravelDoctrine\ORM\Facades\EntityManager;

/**
 * Class ResetPasswordLinkSessionTest
 *
 * The "set a password" link in the welcome / verification / OTP emails points to
 * the password.reset route. Following it while a different user is logged in
 * must log that user out and show the reset form, not redirect to "/".
 */
final class ResetPasswordLinkSessionTest extends BrowserKitTestCase
{
    private User $user_a;
    private User $user_b;

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        Session::start();
        $this->user_a = EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']);
        $this->user_b = EntityManager::getRepository(User::class)->findOneBy(['identifier' => '2']);
    }

    /**
     * Same call the emails use to build their link.
     */
    private function resetLinkFor(User $user): string
    {
        return app(IUserService::class)->generatePasswordResetRequest($user->getEmail())->getResetLink();
    }

    /**
     * Core regression: user B is logged in and follows user A's reset link.
     * The form must render (no redirect to "/") and B must be logged out.
     */
    public function testDifferentUserLoggedInSeesResetFormAndIsLoggedOut(): void
    {
        $link = $this->resetLinkFor($this->user_a);
        $this->be($this->user_b);

        $response = $this->call('GET', $link);

        $this->assertResponseStatus(200);
        $this->assertStringContainsString($this->user_a->getEmail(), $response->getContent());
        $this->assertFalse(Auth::check(), 'User B must be logged out after following user A\'s reset link');
    }

    /**
     * A guest keeps getting the form, as before.
     */
    public function testGuestSeesResetForm(): void
    {
        $response = $this->call('GET', $this->resetLinkFor($this->user_a));

        $this->assertResponseStatus(200);
        $this->assertStringContainsString($this->user_a->getEmail(), $response->getContent());
    }

    /**
     * An invalid token must never log anybody out.
     */
    public function testInvalidTokenDoesNotLogOutCurrentUser(): void
    {
        $this->be($this->user_b);

        $response = $this->call('GET', route('password.reset', ['token' => 'not-a-real-token']));

        $this->assertResponseStatus(200);
        $this->assertStringNotContainsString($this->user_a->getEmail(), $response->getContent());
        $this->assertTrue(Auth::check(), 'An invalid link must not log the current user out');
        $this->assertEquals($this->user_b->getId(), Auth::user()->getId());
    }

    /**
     * Only the GET form is opened to authenticated users: the POST must still
     * be guarded so a logged-in session cannot submit a reset.
     */
    public function testResetPostStillRedirectsAuthenticatedUsers(): void
    {
        $this->be($this->user_b);

        // the POST shares the path of the GET form without its trailing {token}
        $post_url = preg_replace('#/x$#', '', route('password.reset', ['token' => 'x']));
        $response = $this->call('POST', $post_url, ['token' => 'x']);

        $this->assertResponseStatus(302);
        // RedirectIfAuthenticated sends logged-in users to "/", unlike a validation redirect back()
        $this->assertEquals(url('/'), $response->getTargetUrl());
    }
}
