<?php namespace Tests\Traits;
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
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Models\OAuth2\AccessToken as AccessTokenDB;

/**
 * Makes a flush fail, to exercise the rollback and the retry of a transaction.
 */
trait FailsFlush
{
    /**
     * Makes the next flush that inserts an entity of the given class fail, once.
     * @param string $entity_class
     * @param \Throwable $failure
     * @return object with the public bool $thrown
     */
    private function failNextInsertOf(string $entity_class, \Throwable $failure): object
    {
        $listener = new class($entity_class, $failure) {
            public bool $thrown = false;

            public function __construct(private string $entity_class, private \Throwable $failure)
            {
            }

            public function onFlush(OnFlushEventArgs $args): void
            {
                if ($this->thrown) return;
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
                    if ($entity instanceof $this->entity_class) {
                        $this->thrown = true;
                        throw $this->failure;
                    }
                }
            }
        };
        EntityManager::getEventManager()->addEventListener([Events::onFlush], $listener);
        return $listener;
    }

    /**
     * Records the (hashed) value of every access token persisted from now on, the ones of attempts that are rolled
     * back included. A rolled back attempt resets the entity manager and with it this listener, so what an attempt
     * persisted before the failure is what is recorded.
     * @return object with the public array $hashes
     */
    private function recordPersistedAccessTokens(): object
    {
        $recorder = new class {
            public array $hashes = [];

            public function prePersist(PrePersistEventArgs $args): void
            {
                $entity = $args->getObject();
                if ($entity instanceof AccessTokenDB)
                    $this->hashes[] = $entity->getValue();
            }
        };
        EntityManager::getEventManager()->addEventListener([Events::prePersist], $recorder);
        return $recorder;
    }

    /**
     * Makes the next flush that inserts an access token fail with a deadlock, once, as a concurrent
     * transaction would (the transaction service rolls back and retries the whole issuance).
     * @return object with the public bool $thrown
     */
    private function failNextAccessTokenInsertWithADeadlock(): object
    {
        return $this->failNextInsertOf(
            AccessTokenDB::class,
            new DeadlockException(PDODriverException::new(new \PDOException('Deadlock found when trying to get lock')), null)
        );
    }
}
