<?php namespace Tests;
/**
 * Copyright 2025 OpenStack Foundation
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
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use LaravelDoctrine\ORM\Facades\EntityManager;
use OAuth2\Repositories\IClientRepository;
use OAuth2\Services\IClientService;
/**
 * Class OAuth2ClientCacheTest
 */
final class OAuth2ClientCacheTest extends BrowserKitTestCase
{
    /**
     * @var IClientRepository
     */
    private IClientRepository $repo;

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        $this->repo = App::make(IClientRepository::class);
    }

    /**
     * A client ID containing '/' must be retrievable without throwing
     * InvalidArgumentException due to PSR-6 reserved characters in the
     * cache key. A second call must also succeed, confirming the cached
     * entry is readable.
     */
    public function testGetClientByIdCacheableWithReservedCharactersIsRetrievable(): void
    {
        $client_id = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';

        // First call: fetches from DB and writes the hashed cache key.
        $client = $this->repo->getClientByIdCacheable($client_id);
        $this->assertNotNull($client);
        $this->assertEquals($client_id, $client->getClientId());

        // Second call: reads from result cache — must not throw on the hashed key.
        $client_cached = $this->repo->getClientByIdCacheable($client_id);
        $this->assertNotNull($client_cached);
        $this->assertEquals($client_id, $client_cached->getClientId());
    }

    /**
     * Two distinct client IDs that both contain '/' must hash to different
     * cache keys, so that each call returns the correct client and the
     * md5 hashing does not accidentally collapse them to the same entry.
     */
    public function testGetClientByIdCacheableDistinctReservedCharacterIdsReturnDifferentClients(): void
    {
        $client_id_a = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';
        $client_id_b = 'Jiz87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x2.openstack.client';

        $client_a = $this->repo->getClientByIdCacheable($client_id_a);
        $client_b = $this->repo->getClientByIdCacheable($client_id_b);

        $this->assertNotNull($client_a);
        $this->assertNotNull($client_b);
        $this->assertEquals($client_id_a, $client_a->getClientId());
        $this->assertEquals($client_id_b, $client_b->getClientId());
        $this->assertNotEquals($client_a->getClientId(), $client_b->getClientId());
    }

    /**
     * getClientByIdCacheable() serves the client from a 10 min result cache, so a change made to the
     * client in the DB is invisible until evictClientByIdCache() drops the entry.
     */
    public function testEvictClientByIdCacheMakesTheNextCacheableReadSeeTheStoredValue(): void
    {
        $client_id = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';

        // start from a known state, then populate the cache
        $this->repo->evictClientByIdCache($client_id);
        EntityManager::clear();
        $this->assertNull($this->repo->getClientByIdCacheable($client_id)->getRefreshTokenLifetime());

        DB::table('oauth2_client')->where('client_id', $client_id)->update(['refresh_token_lifetime' => 1]);

        // a new request (empty identity map) still reads the cached row
        EntityManager::clear();
        $this->assertNull($this->repo->getClientByIdCacheable($client_id)->getRefreshTokenLifetime());

        $this->repo->evictClientByIdCache($client_id);
        EntityManager::clear();
        $this->assertSame(1, $this->repo->getClientByIdCacheable($client_id)->getRefreshTokenLifetime());

        // leave no stale entry behind for other tests
        DB::table('oauth2_client')->where('client_id', $client_id)->update(['refresh_token_lifetime' => null]);
        $this->repo->evictClientByIdCache($client_id);
    }

    /**
     * A deleted client must stop being served by getClientByIdCacheable() at once: introspection reads it
     * through that cache, so a cached entry would let the revoked client's tokens pass for up to 10 min.
     */
    public function testDeleteEvictsTheCachedClient(): void
    {
        $client_id = '.-_~87D8/Vcvr6fvQbH4HyNgwTlfSyQ3x.openstack.client';

        // populate the cache with the stored row
        $this->repo->evictClientByIdCache($client_id);
        EntityManager::clear();
        $client = $this->repo->getClientByIdCacheable($client_id);
        $this->assertNotNull($client);

        App::make(IClientService::class)->delete(intval($client->getId()));

        // a new request (empty identity map) must not get the deleted client from the cache
        EntityManager::clear();
        $this->assertNull($this->repo->getClientByIdCacheable($client_id));
    }
}
