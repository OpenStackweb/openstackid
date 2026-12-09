<?php
namespace Tests\unit;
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

use App\Http\Utils\CookieConstants;
use App\Services\Auth\IRememberedAccountsService;
use App\Services\Auth\RememberedAccountsService;
use Auth\User;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Cookie\CookieJar;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Facade;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * Class RememberedAccountsServiceTest
 *
 * The cookie only ever carries user ids (most recent first, capped); name and
 * photo are resolved server-side when the account chooser renders.
 *
 * @package Tests\unit
 */
final class RememberedAccountsServiceTest extends TestCase
{
    private Container $app;
    private Store $session;

    protected function setUp(): void
    {
        parent::setUp();
        Facade::clearResolvedInstances();
        $this->app = new Container();
        $this->app->instance('config', new Repository(['session' => ['path' => '/', 'domain' => null]]));
        $this->app->instance('cookie', new CookieJar());
        $this->session = new Store('test', new ArraySessionHandler(120));
        $this->app->instance('session', $this->session);
        Facade::setFacadeApplication($this->app);
        $this->withCookie(null);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        parent::tearDown();
    }

    private function withCookie(?string $value): void
    {
        $cookies = is_null($value) ? [] : [CookieConstants::RememberedAccounts => $value];
        $this->app->instance('request', Request::create('/', 'GET', [], $cookies));
    }

    private function user(int $id): User
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn($id);
        return $user;
    }

    /**
     * @return array|null ids carried by the queued cookie, null when none queued, [] when it expires it
     */
    private function queuedIds(): ?array
    {
        $queued = Cookie::getQueuedCookies();
        if (count($queued) === 0) return null;
        $cookie = end($queued);
        $this->assertSame(CookieConstants::RememberedAccounts, $cookie->getName());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        if ($cookie->getValue() === '') {
            $this->assertLessThan(time(), $cookie->getExpiresTime(), 'an empty list must expire the cookie');
            return [];
        }
        // lifetime is expressed in minutes: ~365 days, not a unix timestamp
        $this->assertEqualsWithDelta(time() + 365 * 86400, $cookie->getExpiresTime(), 120);
        return json_decode($cookie->getValue(), true);
    }

    public function testAddPutsUserFirstAndDeduplicates(): void
    {
        $this->withCookie('[3,2,1]');
        $service = new RememberedAccountsService();

        $service->add($this->user(2));

        $this->assertSame([2, 3, 1], $this->queuedIds());
    }

    public function testAddKeepsFiveMostRecentIds(): void
    {
        $this->withCookie('[5,4,3,2,1]');
        $service = new RememberedAccountsService();

        $service->add($this->user(6));

        $this->assertSame([6, 5, 4, 3, 2], $this->queuedIds());
    }

    public function testAddClearsSkipChooserFlag(): void
    {
        $this->session->put(IRememberedAccountsService::SkipChooserSessionKey, true);
        $service = new RememberedAccountsService();

        $service->add($this->user(1));

        $this->assertFalse($this->session->has(IRememberedAccountsService::SkipChooserSessionKey));
    }

    /**
     * @dataProvider garbageCookieProvider
     */
    public function testGarbageCookieYieldsNoIds(?string $raw): void
    {
        $this->withCookie($raw);

        $this->assertSame([], (new RememberedAccountsService())->getIds());
    }

    public static function garbageCookieProvider(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'not json' => ['not-json'],
            'json scalar' => ['42'],
            'json object of strings' => ['{"a":"b"}'],
        ];
    }

    public function testGetIdsDropsNonPositiveIntegersAndDuplicates(): void
    {
        $this->withCookie('[7,"x",0,-3,7,8,null,1.5]');

        $this->assertSame([7, 8], (new RememberedAccountsService())->getIds());
    }

    public function testRemoveDropsOnlyThatId(): void
    {
        $this->withCookie('[3,2,1]');

        $remaining = (new RememberedAccountsService())->remove(2);

        $this->assertSame([3, 1], $this->queuedIds());
        $this->assertSame([3, 1], $remaining, 'the request still reads the old cookie: the ids left come back to the caller');
    }

    public function testRemovingTheLastIdExpiresTheCookie(): void
    {
        $this->withCookie('[9]');

        (new RememberedAccountsService())->remove(9);

        $this->assertSame([], $this->queuedIds());
    }

    /**
     * @dataProvider sessionSameSiteProvider
     */
    public function testCookieFollowsTheSessionCookieSameSitePolicy(string $policy): void
    {
        // Sign in with Apple returns through a cross-site POST: a Lax cookie would not
        // reach that callback, and the account it records would replace the whole list.
        $this->app->make('config')->set('session.same_site', $policy);

        (new RememberedAccountsService())->replaceIds([1]);

        $queued = Cookie::getQueuedCookies();
        $this->assertSame($policy, end($queued)->getSameSite());
    }

    public static function sessionSameSiteProvider(): array
    {
        return [
            'none (default, survives the Apple form_post)' => ['none'],
            'lax (plain-http environments)' => ['lax'],
        ];
    }

    public function testReplaceIdsCapsAndRewritesTheCookie(): void
    {
        $this->withCookie('[1,2,3]');

        (new RememberedAccountsService())->replaceIds([10, 11, 12, 13, 14, 15]);

        $this->assertSame([10, 11, 12, 13, 14], $this->queuedIds());
    }
}
