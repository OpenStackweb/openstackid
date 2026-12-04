<?php namespace Services\Utils;
/**
 * Copyright 2016 OpenStack Foundation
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
use Utils\Services\ICacheService;
use Illuminate\Support\Facades\Redis;
/**
 * Class RedisCacheService
 * Cache Service Implementation Based on REDIS
 * http://redis.io
 * @package Services\Utils
 */
final class RedisCacheService implements ICacheService {

    //services
    private $redis = null;

    public function __construct()
    {
        $this->redis  = Redis::connection();
    }

    public function boot()
    {
        if (is_null($this->redis))
        {
            $this->redis = Redis::connection();
        }
    }

    /**
     * @param $key
     * @return mixed
     */
    public function delete($key)
    {
        $res = 0;
        if ($this->redis->exists($key)) {
            $res = $this->redis->del($key);
        }
        return $res;
    }

    public function deleteArray(array $keys){
        if(count($keys)>0)
            $this->redis->del($keys);
    }

    /**
     * @param $key
     * @return bool
     */
    public function exists($key){
        $res = $this->redis->exists($key);
        return $res>0;
    }

    /**
     * @param $name
     * @param array $values
     * @return mixed
     */
    public function getHash($name, array $values)
    {
        $res = [];
        if($this->redis->exists($name)){
            $cache_values = $this->redis->hmget($name,$values);
            for($i=0;$i<count($cache_values);$i++)
                $res[$values[$i]] = $cache_values[$i];
        }
        return $res;
    }

    public function storeHash($name,array $values, $ttl=0){
        $res = false;
        //stores in REDIS
        if(!$this->redis->exists($name)){
            $this->redis->hmset($name, $values);
            $res = true;
            //sets expiration time
            if($ttl>0) $this->redis->expire($name, $ttl);
        }
        return $res;
    }

    /**
     * EXISTS, HMSET and EXPIRE run in one script: Redis executes it without interleaving other commands.
     */
    private const StoreHashUnlessKeyExistsScript = <<<'LUA'
if redis.call('EXISTS', KEYS[1]) == 1 or redis.call('EXISTS', KEYS[2]) == 1 then
    return 0
end
redis.call('HMSET', KEYS[1], unpack(ARGV, 2))
if tonumber(ARGV[1]) > 0 then
    redis.call('EXPIRE', KEYS[1], ARGV[1])
end
return 1
LUA;

    public function storeHashUnlessKeyExists(string $name, array $values, int $ttl, string $blocking_key): bool
    {
        $arguments = [max($ttl, 0)];
        foreach ($values as $field => $value) {
            $arguments[] = (string)$field;
            $arguments[] = (string)$value;
        }
        return intval($this->redis->eval(self::StoreHashUnlessKeyExistsScript, 2, $name, $blocking_key, ...$arguments)) === 1;
    }

    public function incCounter($counter_name, $ttl = 0)
    {
        if($this->redis->setnx($counter_name,1)) {
            $this->redis->expire($counter_name, $ttl);
            return 1;
        }
        else
           return (int)$this->redis->incr($counter_name);
    }

    public function incCounterIfExists($counter_name){
        $res = false;
        if ($this->redis->exists($counter_name)) {
            $this->redis->incr($counter_name);
            $res = true;
        }
        return $res;
    }

    public function addMemberSet($set_name, $member){
        return $this->redis->sadd($set_name, $member);
    }

    public function deleteMemberSet($set_name,$member){
        return $this->redis->srem($set_name,$member);
    }

    public function getSet($set_name){
        return $this->redis->smembers($set_name);
    }

    public function getSingleValue($key){
        return $this->redis->get($key);
    }

    public function setSingleValue($key,$value,$ttl = 0){
        if($ttl>0)
            return $this->redis->setex($key , $ttl, $value);
        else
            return $this->redis->set($key ,$value);
    }

    public function addSingleValue($key, $value, $ttl = 0){
        // in a single command, so the key can not be left without its expiration
        if($ttl>0)
            return $this->redis->set($key, $value, 'EX', intval($ttl), 'NX') ? 1 : 0;
        //http://redis.io/commands/setnx
        return $this->redis->setnx($key , $value);
    }

    public function setKeyExpiration($key, $ttl){
        $this->redis->expire($key, intval($ttl));
    }

    /**Returns the remaining time to live of a key that has a timeout.
     * @param string $key
     * @return int
     */
    public function ttl($key)
    {
        return (int)$this->redis->ttl($key);
    }
}