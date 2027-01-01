<?php namespace Tests\Concurrency;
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

use Closure;
use Utils\Services\ICacheService;

/**
 * Class HookedCacheService
 * Forwards everything to the cache service it wraps, and runs a callback at the points where a scenario needs
 * another actor to run: right before the conditional store of a hash (a reader that already read the DB is paused
 * there) and right after several keys are deleted at once (a revocation dropped the cache entries).
 * @package Tests\Concurrency
 */
final class HookedCacheService implements ICacheService
{
    /**
     * @var Closure|null called with the name of the hash, once, before the next conditional store
     */
    public ?Closure $before_conditional_store = null;

    /**
     * @var Closure|null called with the deleted keys, after each delete of several keys
     */
    public ?Closure $after_delete_array = null;

    public function __construct(private ICacheService $cache)
    {
    }

    public function exists($key)
    {
        return $this->cache->exists($key);
    }

    public function delete($key)
    {
        return $this->cache->delete($key);
    }

    public function deleteArray(array $keys)
    {
        $res = $this->cache->deleteArray($keys);
        if (!is_null($this->after_delete_array))
            ($this->after_delete_array)($keys);
        return $res;
    }

    public function getHash($name, array $values)
    {
        return $this->cache->getHash($name, $values);
    }

    public function storeHash($name, array $values, $ttl = 0)
    {
        return $this->cache->storeHash($name, $values, $ttl);
    }

    public function storeHashUnlessKeyExists(string $name, array $values, int $ttl, string $blocking_key): bool
    {
        if (!is_null($this->before_conditional_store)) {
            $hook = $this->before_conditional_store;
            $this->before_conditional_store = null;
            $hook($name);
        }
        return $this->cache->storeHashUnlessKeyExists($name, $values, $ttl, $blocking_key);
    }

    public function incCounter($counter_name, $ttl = 0)
    {
        return $this->cache->incCounter($counter_name, $ttl);
    }

    public function incCounterIfExists($counter_name)
    {
        return $this->cache->incCounterIfExists($counter_name);
    }

    public function addMemberSet($set_name, $member)
    {
        return $this->cache->addMemberSet($set_name, $member);
    }

    public function deleteMemberSet($set_name, $member)
    {
        return $this->cache->deleteMemberSet($set_name, $member);
    }

    public function getSet($set_name)
    {
        return $this->cache->getSet($set_name);
    }

    public function getSingleValue($key)
    {
        return $this->cache->getSingleValue($key);
    }

    public function setSingleValue($key, $value, $ttl = 0)
    {
        return $this->cache->setSingleValue($key, $value, $ttl);
    }

    public function addSingleValue($key, $value, $ttl = 0)
    {
        return $this->cache->addSingleValue($key, $value, $ttl);
    }

    public function setKeyExpiration($key, $ttl)
    {
        return $this->cache->setKeyExpiration($key, $ttl);
    }

    public function boot()
    {
        return $this->cache->boot();
    }

    public function ttl($key)
    {
        return $this->cache->ttl($key);
    }
}
