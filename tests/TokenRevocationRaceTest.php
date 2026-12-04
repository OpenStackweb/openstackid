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

use Doctrine\DBAL\Driver\PDO\Exception as PDODriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Illuminate\Support\Facades\DB;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Models\OAuth2\AccessToken as AccessTokenDB;
use Services\OAuth2\TokenService;
use Tests\Traits\OAuth2CodeFlow;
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

    /**
     * Makes the next flush that inserts an access token fail with a deadlock, once, as a concurrent
     * transaction would (the transaction service rolls back and retries the whole issuance).
     */
    private function failNextAccessTokenInsertWithADeadlock(): void
    {
        $listener = new class {
            public bool $thrown = false;

            public function onFlush(OnFlushEventArgs $args): void
            {
                if ($this->thrown) return;
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
                    if ($entity instanceof AccessTokenDB) {
                        $this->thrown = true;
                        throw new DeadlockException(
                            PDODriverException::new(new \PDOException('Deadlock found when trying to get lock')),
                            null
                        );
                    }
                }
            }
        };
        EntityManager::getEventManager()->addEventListener([Events::onFlush], $listener);
    }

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

        $this->failNextAccessTokenInsertWithADeadlock();
        $response = $this->refresh($refresh_token);

        // the retry issued the tokens
        $this->assertResponseStatus(200);
        $access_token = json_decode($response->getContent())->access_token;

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
}
