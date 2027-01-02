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

use App\Jobs\AddUserAction;
use Auth\User;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Models\OAuth2\AccessToken as AccessTokenDB;
use Models\OAuth2\Client;
use Models\OAuth2\RefreshToken as RefreshTokenDB;
use OAuth2\Exceptions\InvalidAccessTokenException;
use OAuth2\Exceptions\InvalidGrantTypeException;
use OAuth2\Exceptions\RevokedAccessTokenException;
use OAuth2\Models\AccessToken;
use OAuth2\OAuth2Protocol;
use OAuth2\Repositories\IClientRepository;
use OAuth2\Services\ITokenService;
use Services\OAuth2\ClientService;
use Services\OAuth2\TokenService;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Concurrency\HookedCacheService;
use Tests\Traits\FailsFlush;
use Tests\Traits\OAuth2CodeFlow;
use RuntimeException;
use Utils\Services\IAuthService;
use Utils\Services\ICacheService;

/**
 * Class TokenRevocationRaceTest
 * A revocation (or a lock) that returns leaves no token alive, even when an issuance of tokens was running
 * at the same time.
 * @package Tests
 */
final class TokenRevocationRaceTest extends OpenStackIDBaseTestCase
{
    use OAuth2CodeFlow;
    use FailsFlush;

    /**
     * @return string[] the hashed values of the access tokens of the client listed on the cache
     */
    private function cachedAccessTokensOfTheClient(): array
    {
        return app(ICacheService::class)->getSet(self::ClientId . TokenService::ClientAccessTokenPrefixList) ?? [];
    }

    private function isStoredOnTheDB(string $hashed_value): bool
    {
        return DB::table('oauth2_access_token')->where('value', $hashed_value)->exists();
    }

    // -------------------------------------------------------------------------
    // Retried issuance
    // -------------------------------------------------------------------------

    /**
     * A refresh whose transaction is rolled back and retried leaves on the cache only the access token it
     * finally committed: the one of the rolled back attempt would be valid (getAccessToken looks at the cache
     * first) and no revocation could find it (they all start from the DB).
     */
    public function testRetriedRefreshLeavesNoUncommittedAccessTokenOnTheCache(): void
    {
        [, $refresh_token] = $this->issueTokens();
        $cached_before = $this->cachedAccessTokensOfTheClient();

        $recorder = $this->recordPersistedAccessTokens();
        $this->failNextAccessTokenInsertWithADeadlock();
        $response = $this->refresh($refresh_token);

        // the retry issued the tokens
        $this->assertResponseStatus(200);
        $access_token = json_decode($response->getContent())->access_token;

        // the access token of the rolled back attempt is gone from the cache itself (getAccessToken reads the hash
        // directly), not only from the index of the client
        $this->assertCount(1, $recorder->hashes, 'the rolled back attempt persisted its access token');
        $this->assertNotEquals(hash('sha256', $access_token), $recorder->hashes[0]);
        $this->assertFalse(
            app(ICacheService::class)->exists($recorder->hashes[0]),
            'the access token of the rolled back attempt is still on the cache'
        );
        $this->assertFalse($this->isStoredOnTheDB($recorder->hashes[0]));

        $cached_now = array_values(array_diff($this->cachedAccessTokensOfTheClient(), $cached_before));
        foreach ($cached_now as $hashed_value) {
            $this->assertTrue(
                $this->isStoredOnTheDB($hashed_value),
                sprintf('access token %s is on the cache but was never committed', $hashed_value)
            );
        }
        $this->assertEquals([hash('sha256', $access_token)], $cached_now);

        $this->introspect($access_token);
        $this->assertResponseStatus(200);
    }

    public function testRetriedRefreshQueuesTheRenewalAuditOnce(): void
    {
        [, $refresh_token] = $this->issueTokens();

        $queued = 0;
        $real = app(BusDispatcher::class);
        $counting = Mockery::mock($real)->makePartial();
        $counting->shouldReceive('dispatch')->andReturnUsing(function ($job) use ($real, &$queued) {
            if ($job instanceof AddUserAction && str_contains(serialize($job), 'Access token renewed'))
                $queued++;
            return $real->dispatch($job);
        });
        $this->app->instance(BusDispatcher::class, $counting);

        // the audit of the first attempt is registered before the insert that fails
        $deadlock = $this->failNextAccessTokenInsertWithADeadlock();
        $this->refresh($refresh_token);

        $this->assertTrue($deadlock->thrown, 'the first attempt was not rolled back');
        $this->assertResponseStatus(200);
        $this->assertSame(1, $queued);
    }

    public function testIssuanceFailedByAnErrorLeavesNoUncommittedAccessTokenOnTheCache(): void
    {
        [, $refresh_token] = $this->issueTokens();

        $recorder = $this->recordPersistedAccessTokens();
        // an \Error is not an \Exception, and the transaction service rolls back on it too
        $this->failNextInsertOf(AccessTokenDB::class, new \TypeError('failure while the access token is stored'));
        $this->refresh($refresh_token);

        $this->assertResponseStatus(500);
        $this->assertCount(1, $recorder->hashes, 'the rolled back attempt persisted its access token');
        $this->assertFalse(
            app(ICacheService::class)->exists($recorder->hashes[0]),
            'the access token of the rolled back attempt is still on the cache'
        );
        $this->assertFalse($this->isStoredOnTheDB($recorder->hashes[0]));
    }

    // -------------------------------------------------------------------------
    // Owner deactivated while the issuance runs
    // -------------------------------------------------------------------------

    /**
     * Deactivates the user from another connection (a concurrent request), leaving the entity this process
     * already loaded with the state it had before.
     */
    private function deactivateFromAnotherConnection(): void
    {
        DB::table('users')->where('id', $this->user->getId())->update(['active' => 0]);
        $this->assertTrue($this->user->isActive(), 'the entity loaded before must keep the former state');
    }

    /**
     * The refresh decides on the state of the owner read under its lock, not on the one loaded before:
     * a deactivation committed in between is seen.
     */
    public function testRefreshSeesADeactivationCommittedAfterTheOwnerWasLoaded(): void
    {
        [, $refresh_token] = $this->issueTokens();

        $this->deactivateFromAnotherConnection();
        $response = $this->refresh($refresh_token);

        $this->assertResponseStatus(400);
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, json_decode($response->getContent())->error);
    }

    public function testCodeExchangeSeesADeactivationCommittedAfterTheOwnerWasLoaded(): void
    {
        $code = $this->issueCode();

        $this->deactivateFromAnotherConnection();
        $this->asClientOnly();
        $response = $this->exchangeCode($code);

        $this->assertResponseStatus(400);
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, json_decode($response->getContent())->error);
    }

    /**
     * Implicit flow: the access token goes out from the authorization endpoint for the session of the owner.
     */
    public function testImplicitFlowSeesADeactivationCommittedAfterTheOwnerWasLoaded(): void
    {
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);

        $this->deactivateFromAnotherConnection();
        $response = $this->action("POST", "OAuth2\OAuth2ProviderController@auth", [
            OAuth2Protocol::OAuth2Protocol_ClientId     => '1234/Vcvr6fvQbH4HyNgwKlfSyQ3x.openstack.client',
            OAuth2Protocol::OAuth2Protocol_RedirectUri  => 'https://www.test.com/oauth2',
            OAuth2Protocol::OAuth2Protocol_ResponseType => OAuth2Protocol::OAuth2Protocol_ResponseType_Token,
            OAuth2Protocol::OAuth2Protocol_Scope        => sprintf('%s/resource-server/read', $this->current_realm),
            OAuth2Protocol::OAuth2Protocol_State        => '123456',
        ], [], [], []);

        $this->assertResponseStatus(302);
        $fragment = [];
        parse_str((string)parse_url($response->getTargetUrl(), PHP_URL_FRAGMENT), $fragment);
        $this->assertArrayNotHasKey('access_token', $fragment);
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_AccessDenied, $fragment['error'] ?? null);
    }

    /**
     * Hybrid flow ("code token"): the access token goes out from the authorization endpoint too, so the error is
     * the one of that endpoint and not the invalid_grant of the token endpoint.
     */
    public function testHybridFlowSeesADeactivationCommittedAfterTheOwnerWasLoaded(): void
    {
        Session::put("openid.authorization.response", IAuthService::AuthorizationResponse_AllowOnce);

        $this->deactivateFromAnotherConnection();
        $response = $this->action("POST", "OAuth2\OAuth2ProviderController@auth", [
            OAuth2Protocol::OAuth2Protocol_ClientId     => self::ClientId,
            OAuth2Protocol::OAuth2Protocol_RedirectUri  => 'https://www.test.com/oauth2',
            OAuth2Protocol::OAuth2Protocol_ResponseType => 'code token',
            OAuth2Protocol::OAuth2Protocol_Scope        => 'openid profile email',
            OAuth2Protocol::OAuth2Protocol_Nonce        => 'n-0S6_WzA2Mj',
            OAuth2Protocol::OAuth2Protocol_State        => '123456',
        ], [], [], []);

        $this->assertResponseStatus(302);
        $fragment = [];
        parse_str((string)parse_url($response->getTargetUrl(), PHP_URL_FRAGMENT), $fragment);
        $this->assertArrayNotHasKey('access_token', $fragment);
        $this->assertArrayNotHasKey('code', $fragment);
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_AccessDenied, $fragment['error'] ?? null);
    }

    // -------------------------------------------------------------------------
    // Refresh token revoked while the refresh runs
    // -------------------------------------------------------------------------

    /**
     * The refresh token grant loads the refresh token before the transaction that issues the access token:
     * a revocation that commits in between must still stop the issuance.
     */
    public function testRefreshTokenRevokedAfterTheGrantLoadedItIssuesNoAccessToken(): void
    {
        [, $refresh_token_value] = $this->issueTokens();
        $token_service = app(ITokenService::class);

        // what RefreshBearerTokenGrantType does before issuing the access token
        $refresh_token = $token_service->getRefreshToken($refresh_token_value);

        // a revocation commits in between
        $token_service->revokeRefreshToken($refresh_token_value);
        $access_tokens_before = DB::table('oauth2_access_token')->count();

        try {
            $token_service->createAccessTokenFromRefreshToken($refresh_token);
            $this->fail('the access token must not be issued from a revoked refresh token');
        } catch (InvalidGrantTypeException $ex) {
            $this->assertStringContainsString('is revoked', $ex->getMessage());
        }

        $this->assertEquals($access_tokens_before, DB::table('oauth2_access_token')->count());
    }

    /**
     * A token revoked before the issuance writes it to the cache is not written: a writer that runs after its
     * commit (no lock of the owner held) would otherwise publish a revoked token.
     */
    public function testAnIssuanceDoesNotCacheATokenRevokedAlready(): void
    {
        $token_service = app(ITokenService::class);
        $access_token = AccessToken::createFromParams('openid', self::ClientId, '', $this->user->getId(), 3600);
        $access_token->generateValue();
        $hashed_value = hash('sha256', $access_token->getValue());

        $token_service->markAccessTokenAsRevoked($hashed_value);

        try {
            (new ReflectionMethod(TokenService::class, 'storesAccessTokenOnCache'))->invoke($token_service, $access_token);
            $this->fail('a revoked access token must not be written to the cache');
        } catch (InvalidAccessTokenException $ex) {
            $this->assertFalse(app(ICacheService::class)->exists($hashed_value));
        }
    }

    // -------------------------------------------------------------------------
    // Refresh token rotation
    // -------------------------------------------------------------------------

    /**
     * With rotation the refresh issues the access token and the new refresh token, and voids the former one.
     */
    public function testRotationLinksTheNewAccessTokenToTheNewRefreshTokenAndVoidsTheFormerOne(): void
    {
        [, $former_refresh_token] = $this->issueTokens();

        $response = $this->refresh($former_refresh_token);
        $this->assertResponseStatus(200);
        $content = json_decode($response->getContent());
        $this->assertNotEmpty($content->refresh_token);
        $this->assertNotEquals($former_refresh_token, $content->refresh_token);

        $former = DB::table('oauth2_refresh_token')->where('value', hash('sha256', $former_refresh_token))->first();
        $new = DB::table('oauth2_refresh_token')->where('value', hash('sha256', $content->refresh_token))->first();
        $this->assertEquals(1, $former->void);
        $this->assertEquals(0, $new->void);
        $this->assertEquals(
            $new->id,
            DB::table('oauth2_access_token')->where('value', hash('sha256', $content->access_token))->value('refresh_token_id')
        );

        // the former refresh token cannot be used again (replay)
        $response = $this->refresh($former_refresh_token);
        $this->assertResponseStatus(400);
        $this->assertEquals(OAuth2Protocol::OAuth2Protocol_Error_InvalidGrant, json_decode($response->getContent())->error);
    }

    public static function clientRefreshTokenLifetimeProvider(): array
    {
        return ['never expires' => [0], 'one hour' => [3600]];
    }

    /**
     * A client with its own refresh token lifetime resolves it without reading the server configuration, so
     * nothing flushes the access token of the refresh before the rotation looks it up in the same transaction:
     * the refresh must flush it itself.
     */
    #[DataProvider('clientRefreshTokenLifetimeProvider')]
    public function testRotationOfAClientWithItsOwnRefreshTokenLifetime(int $lifetime): void
    {
        [, $former_refresh_token] = $this->issueTokens();

        $client_repository = app(IClientRepository::class);
        $client = EntityManager::getRepository(Client::class)->findOneBy(['client_id' => self::ClientId]);
        $client->setRefreshTokenLifetime($lifetime);
        EntityManager::flush();
        $client_repository->evictClientByIdCache(self::ClientId);

        try {
            $response = $this->refresh($former_refresh_token);
            $this->assertResponseStatus(200);
            $content = json_decode($response->getContent());
            $this->assertNotEmpty($content->refresh_token);

            $new = DB::table('oauth2_refresh_token')->where('value', hash('sha256', $content->refresh_token))->first();
            $this->assertNotNull($new);
            $this->assertEquals($lifetime, intval($new->lifetime));
            $this->assertEquals(0, $new->void);
            $this->assertEquals(
                1,
                DB::table('oauth2_refresh_token')->where('value', hash('sha256', $former_refresh_token))->value('void')
            );
            $this->assertEquals(
                $new->id,
                DB::table('oauth2_access_token')->where('value', hash('sha256', $content->access_token))->value('refresh_token_id')
            );
        } finally {
            DB::table('oauth2_client')->where('client_id', self::ClientId)->update(['refresh_token_lifetime' => null]);
            $client_repository->evictClientByIdCache(self::ClientId);
        }
    }

    /**
     * The access token, the new refresh token and the invalidation of the former one are one transaction:
     * when issuing the new refresh token fails, no access token is left alive and the former refresh token
     * still works.
     */
    public function testFailedRotationIssuesNothing(): void
    {
        [, $former_refresh_token] = $this->issueTokens();
        $access_tokens_before = DB::table('oauth2_access_token')->count();
        $cached_before = $this->cachedAccessTokensOfTheClient();

        $recorder = $this->recordPersistedAccessTokens();
        $this->failNextInsertOf(RefreshTokenDB::class, new RuntimeException('the new refresh token cannot be stored'));
        $this->refresh($former_refresh_token);
        $this->assertResponseStatus(400);

        // the access token of the failed attempt is gone from the cache itself, not only from the index of the client
        $this->assertCount(1, $recorder->hashes, 'the failed attempt persisted its access token');
        $this->assertFalse(
            app(ICacheService::class)->exists($recorder->hashes[0]),
            'the access token of the failed rotation is still on the cache'
        );

        $this->assertEquals($access_tokens_before, DB::table('oauth2_access_token')->count());
        $this->assertEquals([], array_values(array_diff($this->cachedAccessTokensOfTheClient(), $cached_before)));
        $this->assertEquals(
            0,
            DB::table('oauth2_refresh_token')->where('value', hash('sha256', $former_refresh_token))->value('void')
        );

        $this->refresh($former_refresh_token);
        $this->assertResponseStatus(200);
    }

    // -------------------------------------------------------------------------
    // Revocation of all the tokens of a user
    // -------------------------------------------------------------------------

    /**
     * Stores a copy of the given token row with a new value from another connection, as a concurrent issuance
     * committing would, without touching the entity manager of this process.
     * @return string the hashed value of the copy
     */
    private function commitACopyFromAnotherConnection(string $table, string $hashed_value): string
    {
        $row = (array)DB::table($table)->where('value', $hashed_value)->first();
        unset($row['id']);
        $row['value'] = hash('sha256', uniqid('concurrent', true));
        DB::table($table)->insert($row);
        return $row['value'];
    }

    /**
     * revokeUsersToken reads the tokens of the user from the DB when it runs, not from the collections of the
     * user loaded before (a long running queue worker keeps them): the tokens committed in between, as the
     * ones of a refresh that was running, are revoked too.
     */
    public function testRevokingAllTokensOfAUserCoversTheTokensCommittedAfterTheUserWasLoaded(): void
    {
        [$access_token, $refresh_token] = $this->issueTokens();

        // the user and its tokens are loaded now
        $this->assertCount(1, $this->user->getRefreshTokens()->toArray());
        $this->assertCount(1, $this->user->getAccessTokens()->toArray());

        // an issuance commits afterwards
        $concurrent_refresh_token = $this->commitACopyFromAnotherConnection('oauth2_refresh_token', hash('sha256', $refresh_token));
        $concurrent_access_token = $this->commitACopyFromAnotherConnection('oauth2_access_token', hash('sha256', $access_token));

        app(ITokenService::class)->revokeUsersToken($this->user->getId());

        $this->assertEquals(
            1,
            DB::table('oauth2_refresh_token')->where('value', $concurrent_refresh_token)->value('void'),
            'the refresh token committed after the user was loaded is still valid'
        );
        $this->assertFalse(
            DB::table('oauth2_access_token')->where('value', $concurrent_access_token)->exists(),
            'the access token committed after the user was loaded is still valid'
        );
        $this->assertEquals(0, DB::table('oauth2_access_token')->where('user_id', $this->user->getId())->count());
        $this->assertEquals(
            0,
            DB::table('oauth2_refresh_token')->where('user_id', $this->user->getId())->where('void', 0)->count()
        );

        $this->refresh($refresh_token);
        $this->assertResponseStatus(400);
    }

    /**
     * The audit of the renewal is queued once the issuance is committed. A queue that rejects it must not
     * fail the response: with rotation the former refresh token is void already, and the client would be left
     * without the new one.
     */
    public function testQueueFailureOnTheRenewalAuditDoesNotLoseTheCommittedRotation(): void
    {
        [, $former_refresh_token] = $this->issueTokens();

        $real = app(BusDispatcher::class);
        $failing = Mockery::mock($real)->makePartial();
        $failing->shouldReceive('dispatch')->andReturnUsing(function ($job) use ($real) {
            if ($job instanceof AddUserAction && str_contains(serialize($job), 'Access token renewed'))
                throw new RuntimeException('the audit queue is down');
            return $real->dispatch($job);
        });
        $this->app->instance(BusDispatcher::class, $failing);

        $response = $this->refresh($former_refresh_token);

        $this->assertResponseStatus(200);
        $content = json_decode($response->getContent());
        $this->assertNotEmpty($content->access_token);
        $this->assertNotEmpty($content->refresh_token);
        $this->assertEquals(
            1,
            DB::table('oauth2_refresh_token')->where('value', hash('sha256', $former_refresh_token))->value('void')
        );
        $this->assertEquals(
            0,
            DB::table('oauth2_refresh_token')->where('value', hash('sha256', $content->refresh_token))->value('void')
        );
    }

    // -------------------------------------------------------------------------
    // Access token read from the DB while it is being revoked
    // -------------------------------------------------------------------------

    /**
     * Introspects the access token from another process, which reads the DB on its own connection.
     */
    public function introspectFromAnotherProcess(string $access_token): array
    {
        $process = proc_open(
            [PHP_BINARY, base_path('tests/Concurrency/run_step.php'), 'introspect', json_encode([
                'token'         => $access_token,
                'client_id'     => self::ClientId,
                'client_secret' => self::ClientSecret,
            ])],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            array_merge(getenv(), ['APP_ENV' => 'testing', 'SSL_ENABLED' => 'false', 'XDEBUG_MODE' => 'off'])
        );
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        proc_close($process);
        $lines = array_values(array_filter(array_map('trim', explode(PHP_EOL, $output))));
        $result = json_decode(end($lines) ?: '', true);
        $this->assertIsArray($result, sprintf("the introspection printed no outcome:\n%s\n%s", $output, $errors));
        return $result;
    }

    /**
     * A read that misses the cache while the revocation transaction is open finds the row (it commits later) and
     * stores the token on the cache again: it must not stay valid once revokeUsersToken returned.
     */
    public function testAccessTokenReadWhileAllTheTokensOfTheUserAreRevokedDoesNotSurviveOnTheCache(): void
    {
        [$access_token] = $this->issueTokens();
        $hashed_value = hash('sha256', $access_token);

        $read = [];
        $listener = new class($this, $access_token, $read) {
            private bool $done = false;

            public function __construct(private TokenRevocationRaceTest $test, private string $access_token, private array &$read)
            {
            }

            public function onFlush(OnFlushEventArgs $args): void
            {
                if ($this->done) return;
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityDeletions() as $entity) {
                    if ($entity instanceof AccessTokenDB) {
                        $this->done = true;
                        // the cache entry is deleted already, the row is still committed
                        $this->read = $this->test->introspectFromAnotherProcess($this->access_token);
                        return;
                    }
                }
            }
        };
        EntityManager::getEventManager()->addEventListener([Events::onFlush], $listener);

        app(ITokenService::class)->revokeUsersToken($this->user->getId());

        // the read ran in the middle of the revocation, with the row still committed
        $this->assertArrayHasKey('status', $read, 'the read in the middle of the revocation did not run');

        $this->assertFalse(
            app(ICacheService::class)->exists($hashed_value),
            'the access token read during the revocation is still on the cache'
        );
        $response = $this->introspect($access_token);
        $this->assertNotEquals(200, $response->getStatusCode(), 'the access token read during the revocation is still valid');
    }

    /**
     * A refill that read the row before the revocation committed can store its entry after the revocation
     * deleted the entries; it finds the revoked mark (set before the delete) and drops its entry.
     */
    public function testRefillOfARevokedAccessTokenLeavesNothingOnTheCache(): void
    {
        [$access_token] = $this->issueTokens();
        $hashed_value = hash('sha256', $access_token);
        $token_service = app(ITokenService::class);

        // the row is still there (the revocation has not committed) and the revocation already marked the token
        app(ICacheService::class)->delete($hashed_value);
        $token_service->markAccessTokenAsRevoked($hashed_value);

        try {
            $token_service->getAccessToken($access_token);
            $this->fail('a token marked as revoked must not be served');
        } catch (RevokedAccessTokenException $ex) {
            $this->assertStringContainsString('is revoked', $ex->getMessage());
        }

        $this->assertFalse(app(ICacheService::class)->exists($hashed_value));
    }

    /**
     * @return HookedCacheService the cache service the token service uses, wrapped so a test can run something
     *                            right before a reader stores the entry it read from the DB
     */
    private function hookTheCacheOfTheTokenService(): HookedCacheService
    {
        $token_service = app(ITokenService::class);
        $property = new ReflectionProperty($token_service, 'cache_service');
        $property->setAccessible(true);
        $hooked = new HookedCacheService($property->getValue($token_service));
        $property->setValue($token_service, $hooked);
        return $hooked;
    }

    private function revokeAllTheTokensOfTheUserFromAnotherProcess(): void
    {
        $process = proc_open(
            [PHP_BINARY, base_path('tests/Concurrency/run_step.php'), 'revoke_all', json_encode(['user_id' => $this->user->getId()])],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            array_merge(getenv(), ['APP_ENV' => 'testing', 'SSL_ENABLED' => 'false', 'XDEBUG_MODE' => 'off'])
        );
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        proc_close($process);
        $this->assertStringContainsString('"status":"done"', $output, sprintf("the revocation failed:\n%s\n%s", $output, $errors));
    }

    /**
     * A reader that read the row before the revocation committed, and was paused before it stored its entry,
     * must not make the token visible on the cache after the revocation returned: neither for good nor for a
     * moment (a second reader that hits the cache does not check the revoked mark).
     */
    public function testReaderPausedBeforeStoringTheEntryCannotPublishARevokedAccessToken(): void
    {
        [$access_token] = $this->issueTokens();
        $hashed_value = hash('sha256', $access_token);
        $token_service = app(ITokenService::class);
        $cache = app(ICacheService::class);

        $cache->delete($hashed_value);
        $hooked = $this->hookTheCacheOfTheTokenService();
        $visible_after_the_revocation = null;
        $hooked->before_conditional_store = function () use ($hashed_value, $cache, &$visible_after_the_revocation) {
            // the reader has read the row; the revocation commits and returns before it stores
            $this->revokeAllTheTokensOfTheUserFromAnotherProcess();
            $visible_after_the_revocation = $cache->exists($hashed_value);
        };

        try {
            $token_service->getAccessToken($access_token);
            $this->fail('the paused reader must not be served a revoked token');
        } catch (RevokedAccessTokenException $ex) {
            $this->assertStringContainsString('is revoked', $ex->getMessage());
        }

        $this->assertNotNull($visible_after_the_revocation, 'the revocation did not run before the store');
        $this->assertFalse($cache->exists($hashed_value), 'the revoked access token was published on the cache');

        // a second reader finds nothing to hit, and the DB has no row
        $response = $this->introspect($access_token);
        $this->assertNotEquals(200, $response->getStatusCode());
    }

    public function testConditionalStoreOfAHashIsRefusedWhileTheBlockingKeyExists(): void
    {
        $cache = app(ICacheService::class);
        $name = 'test.hash.' . uniqid();
        $blocking_key = 'test.blocking.' . uniqid();
        $values = ['user_id' => 7, 'scope' => 'a b', 'refresh_token' => ''];

        $cache->setSingleValue($blocking_key, 1, 60);
        $this->assertFalse($cache->storeHashUnlessKeyExists($name, $values, 60, $blocking_key));
        $this->assertFalse($cache->exists($name));

        $cache->delete($blocking_key);
        $this->assertTrue($cache->storeHashUnlessKeyExists($name, $values, 60, $blocking_key));
        $this->assertEquals(['user_id' => '7', 'scope' => 'a b', 'refresh_token' => ''], $cache->getHash($name, array_keys($values)));
        $this->assertGreaterThan(0, $cache->ttl($name));

        // an existing hash is not overwritten
        $this->assertFalse($cache->storeHashUnlessKeyExists($name, ['user_id' => 8], 60, $blocking_key));
        $cache->delete($name);
    }

    /**
     * The mark of a revoked access token must outlive the reads that were running when it was revoked, whatever
     * the configured lifetime: the server accepts any integer, and a mark that expires in a second would let a
     * reader that is slower than that publish the revoked token (the atomic store only looks at the mark).
     */
    public function testRevokedMarkOutlivesAnyConfiguredLifetimeBelowTheFloor(): void
    {
        $token_service = app(ITokenService::class);
        $cache = app(ICacheService::class);

        foreach ([1, 0, -5] as $configured) {
            $_ENV['access.token.revoked.lifetime'] = $configured;
            try {
                $hashed_value = hash('sha256', uniqid('revoked', true));
                $token_service->markAccessTokenAsRevoked($hashed_value);
                $ttl = $cache->ttl('access.token:revoked:' . $hashed_value);
                // the literal is the minimum the server configuration form promises (min="600"), not the constant
                // under test: a lowered floor must fail here
                $this->assertGreaterThan(
                    590,
                    $ttl,
                    sprintf('configured lifetime %d left a mark that expires in %d seconds', $configured, $ttl)
                );
                $cache->delete('access.token:revoked:' . $hashed_value);
            } finally {
                unset($_ENV['access.token.revoked.lifetime']);
            }
        }

        // a configured lifetime above the floor is honored
        $_ENV['access.token.revoked.lifetime'] = 7200;
        try {
            $hashed_value = hash('sha256', uniqid('revoked', true));
            $token_service->markAccessTokenAsRevoked($hashed_value);
            $this->assertGreaterThan(7000, $cache->ttl('access.token:revoked:' . $hashed_value));
            $cache->delete('access.token:revoked:' . $hashed_value);
        } finally {
            unset($_ENV['access.token.revoked.lifetime']);
        }
    }

    // -------------------------------------------------------------------------
    // The other revocations: a replayed authorization code, the secret of a client regenerated
    // -------------------------------------------------------------------------

    /**
     * An access token without a refresh token: with one, the voided refresh token rejects the access token even
     * when its cache entry survives the revocation.
     * @return array [authorization code, access token]
     */
    private function issueOnlineAccessToken(): array
    {
        $code = $this->issueCode(OAuth2Protocol::OAuth2Protocol_AccessType_Online);
        $content = json_decode($this->exchangeCode($code)->getContent());
        $this->assertResponseStatus(200);
        $this->assertObjectNotHasProperty('refresh_token', $content);
        return [$code, $content->access_token];
    }

    /**
     * As an administrator request does: it starts with an empty entity manager. The client this process loaded
     * to issue the tokens may keep a collection of access tokens without them, and they would not be deleted.
     */
    private function regenerateTheClientSecret(): void
    {
        EntityManager::clear();
        $this->user = EntityManager::find(User::class, $this->user->getId());
        $this->be($this->user, 'web');
        app(ClientService::class)->regenerateClientSecret(
            DB::table('oauth2_client')->where('client_id', self::ClientId)->value('id')
        );
    }

    private function assertRevokedAndNotCached(string $access_token): void
    {
        $hashed_value = hash('sha256', $access_token);
        $this->assertFalse($this->isStoredOnTheDB($hashed_value), 'the revocation did not delete the access token');
        $this->assertFalse(
            app(ICacheService::class)->exists($hashed_value),
            'the access token read during the revocation is still on the cache'
        );
        try {
            app(ITokenService::class)->getAccessToken($access_token);
            $this->fail('the access token read during the revocation is still valid');
        } catch (RevokedAccessTokenException $ex) {
            $this->assertStringContainsString('is revoked', $ex->getMessage());
        }
    }

    /**
     * The access token of a replayed code is read after its cache entry was deleted and before its row is.
     */
    public function testAccessTokenReadWhileItsReplayedCodeIsRevokedDoesNotSurviveOnTheCache(): void
    {
        [$code, $access_token] = $this->issueOnlineAccessToken();

        $read = null;
        $listener = new class(function () use (&$read, $access_token) {
            $read ??= $this->introspectFromAnotherProcess($access_token);
        }) {
            public function __construct(private \Closure $on_delete)
            {
            }

            public function onFlush(OnFlushEventArgs $args): void
            {
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityDeletions() as $entity)
                    if ($entity instanceof AccessTokenDB) ($this->on_delete)();
            }
        };
        EntityManager::getEventManager()->addEventListener([Events::onFlush], $listener);
        try {
            $this->asClientOnly();
            $this->exchangeCode($code);
            $this->assertResponseStatus(400);
        } finally {
            EntityManager::getEventManager()->removeEventListener([Events::onFlush], $listener);
        }

        $this->assertNotNull($read, 'the read in the middle of the revocation did not run');
        $this->assertRevokedAndNotCached($access_token);
    }

    /**
     * The access tokens of a client are read right after their cache entries were deleted, when the secret of the
     * client is regenerated: the rows are deleted later, at commit.
     */
    public function testAccessTokenReadWhileTheClientSecretIsRegeneratedDoesNotSurviveOnTheCache(): void
    {
        [, $access_token] = $this->issueOnlineAccessToken();
        $hashed_value = hash('sha256', $access_token);

        $read = null;
        $this->hookTheCacheOfTheTokenService()->after_delete_array =
            function (array $keys) use (&$read, $hashed_value, $access_token) {
                if (in_array($hashed_value, $keys))
                    $read = $this->introspectFromAnotherProcess($access_token);
            };
        $this->regenerateTheClientSecret();

        $this->assertNotNull($read, 'the read in the middle of the revocation did not run');
        $this->assertRevokedAndNotCached($access_token);
    }

    public static function revocations(): array
    {
        return [
            'tokens of the user'        => ['user'],
            'replayed code'             => ['code'],
            'regenerated client secret' => ['client'],
        ];
    }

    /**
     * The mark must last as long as the access token, also when the configured lifetime of the mark is shorter:
     * the second level cache can still hold the deleted row when the mark expires.
     */
    #[DataProvider('revocations')]
    public function testRevokedMarkLastsAsLongAsTheAccessToken(string $revocation): void
    {
        $_ENV['access.token.lifetime'] = 7200;
        $_ENV['access.token.revoked.lifetime'] = 600;
        try {
            [$code, $access_token] = $this->issueOnlineAccessToken();
            match ($revocation) {
                'user'   => app(ITokenService::class)->revokeUsersToken($this->user->getId()),
                'code'   => app(ITokenService::class)->revokeAuthCodeRelatedTokens($code),
                'client' => $this->regenerateTheClientSecret(),
            };
            $this->assertGreaterThan(
                7000,
                app(ICacheService::class)->ttl('access.token:revoked:' . hash('sha256', $access_token))
            );
        } finally {
            unset($_ENV['access.token.lifetime'], $_ENV['access.token.revoked.lifetime']);
        }
    }
}
