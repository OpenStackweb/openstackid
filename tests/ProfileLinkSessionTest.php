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

use Auth\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Session;
use Auth\MFAConstants;
use OAuth2\Models\SecurityContext;
use Services\OAuth2\SecurityContextService;
use Illuminate\Support\Facades\URL;
use LaravelDoctrine\ORM\Facades\EntityManager;

/**
 * Class ProfileLinkSessionTest
 *
 * Regression tests for the session-overlap bug: clicking a profile link from
 * an email while a different user is already logged in must NOT land on the
 * currently-authenticated user's profile.
 */
final class ProfileLinkSessionTest extends BrowserKitTestCase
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

    private function profileLinkFor(User $user): string
    {
        // same construction as the mailables: relative signature, absolute URL
        return url(URL::signedRoute('auth.profile-link', ['user_id' => $user->getId()], null, false));
    }

    /**
     * A tampered or forged signature must be rejected immediately with 403.
     * This prevents an attacker from crafting links for arbitrary user IDs.
     */
    public function testTamperedSignatureReturns403(): void
    {
        $url = $this->profileLinkFor($this->user_a);
        $tampered = preg_replace('/signature=[^&]+/', 'signature=invalid_forged_value', $url);

        $this->call('GET', $tampered);

        $this->assertResponseStatus(403);
    }

    /**
     * Behind a TLS-terminating proxy (no trusted-proxy setup) the request reaches
     * PHP over plain HTTP while the link was signed as https://. The relative
     * signature ignores scheme and host, so the link must still validate.
     */
    public function testValidLinkFollowedOverPlainHttpIsAccepted(): void
    {
        // the signature is relative (path + query), so the scheme is chosen here and does
        // not depend on APP_URL / the environment's scheme forcing
        $relative = URL::signedRoute('auth.profile-link', ['user_id' => $this->user_a->getId()], null, false);
        $http_url = 'http://localhost' . $relative;
        // deployments behind the proxy run without SSLMiddleware's http->https redirect
        Config::set('server.ssl_enabled', false);

        $response = $this->call('GET', $http_url);

        $this->assertResponseStatus(302);
        $this->assertStringContainsString('login', $response->getTargetUrl());
    }

    /**
     * The signature covers the query string: swapping user_id for another
     * user's id while keeping the original signature must be rejected.
     */
    public function testChangedUserIdWithOriginalSignatureReturns403(): void
    {
        $url = $this->profileLinkFor($this->user_a);
        $forged = preg_replace('/user_id=\d+/', 'user_id=' . $this->user_b->getId(), $url);

        $this->call('GET', $forged);

        $this->assertResponseStatus(403);
    }

    /**
     * An unauthenticated visitor following a valid link is redirected to the
     * login page pre-filled with the email address of the link's owner.
     */
    public function testGuestFollowsLinkRedirectsToLoginWithHint(): void
    {
        $response = $this->call('GET', $this->profileLinkFor($this->user_a));

        $this->assertResponseStatus(302);
        $target = $response->getTargetUrl();
        $this->assertStringContainsString('login', $target);
        $this->assertStringContainsString(urlencode($this->user_a->getEmail()), $target);
    }

    /**
     * The link's owner, already authenticated, is sent straight to their profile
     * without having to log in again.
     */
    public function testOwnerAlreadyLoggedInRedirectsToProfile(): void
    {
        $this->be($this->user_a);

        $response = $this->call('GET', $this->profileLinkFor($this->user_a));

        $this->assertResponseStatus(302);
        $this->assertStringContainsString('profile', $response->getTargetUrl());
    }

    /**
     * Core regression: user B is logged in and follows user A's profile link.
     * Must redirect to the login page (not to user B's profile), pre-filled
     * with user A's email so the correct person can authenticate.
     */
    public function testDifferentUserLoggedInRedirectsToLoginNotProfile(): void
    {
        $this->be($this->user_b);

        $response = $this->call('GET', $this->profileLinkFor($this->user_a));

        $this->assertResponseStatus(302);
        $target = $response->getTargetUrl();
        $this->assertStringNotContainsString('profile', $target);
        $this->assertStringContainsString('login', $target);
        // Hint must point to user A, not user B
        $this->assertStringContainsString(urlencode($this->user_a->getEmail()), $target);
        $this->assertStringNotContainsString(urlencode($this->user_b->getEmail()), $target);
    }

    /**
     * A guest in the middle of B's login (password accepted, MFA challenge
     * pending) follows A's link. B's pending challenge and the UI state of the
     * login page must be dropped, otherwise B's OTP would still complete B's
     * login and A would see B's name/picture on the login screen.
     */
    public function testGuestWithPendingMfaStateOfAnotherUserHasItCleared(): void
    {
        Session::put(MFAConstants::SESSION_KEY_PENDING_USER_ID, $this->user_b->getId());
        Session::put(MFAConstants::SESSION_KEY_PENDING_AT, time());
        Session::put('mfa_method', 'email_otp');
        Session::put('user_fullname', $this->user_b->getFullName());

        $response = $this->call('GET', $this->profileLinkFor($this->user_a));

        $this->assertResponseStatus(302);
        $this->assertStringContainsString(urlencode($this->user_a->getEmail()), $response->getTargetUrl());
        $this->assertFalse(Session::has(MFAConstants::SESSION_KEY_PENDING_USER_ID), 'pending MFA user must be cleared');
        $this->assertFalse(Session::has(MFAConstants::SESSION_KEY_PENDING_AT));
        $this->assertFalse(Session::has('mfa_method'));
        $this->assertFalse(Session::has('user_fullname'));
    }

    /**
     * A requested-user id preserved in the security context (prompt=login
     * re-authentication leaves one on a guest session) takes precedence over
     * the login_hint, so it must not survive a profile link.
     */
    public function testGuestWithRequestedUserIdInSecurityContextHasItCleared(): void
    {
        $ctx = new SecurityContext();
        $ctx->setRequestedUserId($this->user_b->getId());
        app(\OAuth2\Services\ISecurityContextService::class)->save($ctx);

        $this->call('GET', $this->profileLinkFor($this->user_a));

        $this->assertResponseStatus(302);
        $this->assertNull(Session::get(SecurityContextService::RequestedUserIdParam));
    }

    /**
     * After authenticating, the visitor must land on the profile editor linked in
     * the email, not on the OpenID identity page that postLogin() falls back to.
     * The destination is the app's "backurl", consumed by getIdentity().
     */
    public function testGuestLinkSetsProfileAsPostLoginDestination(): void
    {
        $this->call('GET', $this->profileLinkFor($this->user_a));

        $this->assertResponseStatus(302);
        $this->assertSame(action('UserController@getProfile'), Session::get('backurl'));
    }

    /**
     * logout() flushes the session, so the destination must be stored after it.
     */
    public function testDifferentUserLinkSetsProfileAsPostLoginDestination(): void
    {
        $this->be($this->user_b);
        Session::put('backurl', 'https://example.test/stale');

        $this->call('GET', $this->profileLinkFor($this->user_a));

        $this->assertResponseStatus(302);
        $this->assertSame(action('UserController@getProfile'), Session::get('backurl'));
    }

    /**
     * The owner is already authenticated and goes straight to the profile:
     * no pending destination must be left behind.
     */
    public function testOwnerAlreadyLoggedInLeavesNoBackurl(): void
    {
        $this->be($this->user_a);

        $this->call('GET', $this->profileLinkFor($this->user_a));

        $this->assertResponseStatus(302);
        $this->assertNull(Session::get('backurl'));
    }

    /**
     * End to end: follow the link as a guest, authenticate as the link's owner and
     * open the identity page (where postLogin() sends the user): it must forward to
     * the profile editor.
     */
    public function testAfterLoginTheIdentityPageForwardsToProfile(): void
    {
        $this->call('GET', $this->profileLinkFor($this->user_a));
        $this->be($this->user_a);

        $response = $this->call('GET', action('UserController@getIdentity', ['identifier' => $this->user_a->getIdentifier()]));

        $this->assertResponseStatus(302);
        $this->assertSame(action('UserController@getProfile'), $response->getTargetUrl());
    }

    /**
     * After user B follows user A's link, user B's session is invalidated.
     * Auth::check() must return false — if it were true, user B's profile
     * would still be accessible from the same browser.
     */
    public function testDifferentUserSessionIsInvalidatedAfterFollowingLink(): void
    {
        $this->be($this->user_b);

        $this->call('GET', $this->profileLinkFor($this->user_a));

        $this->assertFalse(Auth::check(), 'User B must be logged out after following user A\'s profile link');
    }
}
