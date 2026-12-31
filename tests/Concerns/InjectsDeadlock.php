<?php namespace Tests\Concerns;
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

use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;
use LaravelDoctrine\ORM\Facades\Registry;

/**
 * Forces one retry of a transaction.
 */
trait InjectsDeadlock
{
    /** What MySQL answers to the transaction it picks as the victim. */
    private function deadlock(): DeadlockException
    {
        return new DeadlockException(
            new class('Deadlock found when trying to get lock; try restarting transaction', 1213) extends \Exception implements \Doctrine\DBAL\Driver\Exception {
                public function getSQLState(): ?string
                {
                    return '40001';
                }
            },
            null
        );
    }

    /**
     * A deadlock, once, on the first flush whose unit of work matches: the outermost transaction runs again.
     * @param \Closure(UnitOfWork):bool $matches
     * @return \stdClass "raised" tells whether the deadlock was injected
     */
    private function deadlockOnceOnFlush(\Closure $matches): \stdClass
    {
        $state = new \stdClass();
        $state->raised = false;

        Registry::getManager('model')->getEventManager()->addEventListener(
            Events::onFlush,
            new class($state, $matches, fn() => $this->deadlock()) {
                public function __construct(private object $state, private \Closure $matches, private \Closure $deadlock)
                {
                }

                public function onFlush(OnFlushEventArgs $args): void
                {
                    if ($this->state->raised) return;
                    if (!($this->matches)($args->getObjectManager()->getUnitOfWork())) return;
                    $this->state->raised = true;
                    throw ($this->deadlock)();
                }
            }
        );

        return $state;
    }

    /**
     * A deadlock, once, on the flush that follows the $times-th flush that matches. For what a closure
     * does after a flush of a nested transaction, such as queuing a mail: failing that flush would
     * retry the transaction before it got there.
     * @param \Closure(UnitOfWork):bool $matches
     */
    private function deadlockOnceAfterFlush(\Closure $matches, int $times = 1): \stdClass
    {
        $seen = 0;
        return $this->deadlockOnceOnFlush(function (UnitOfWork $uow) use ($matches, $times, &$seen): bool {
            if ($seen === $times) return true;
            if ($matches($uow)) $seen++;
            return false;
        });
    }

    private function deadlockOnceOnInsertOf(string $class): \stdClass
    {
        return $this->deadlockOnceOnFlush(fn(UnitOfWork $uow) => !empty(array_filter(
            $uow->getScheduledEntityInsertions(),
            fn(object $entity) => $entity instanceof $class
        )));
    }

    private function deadlockOnceOnUpdateOf(string $class): \stdClass
    {
        return $this->deadlockOnceOnFlush(fn(UnitOfWork $uow) => !empty(array_filter(
            $uow->getScheduledEntityUpdates(),
            fn(object $entity) => $entity instanceof $class
        )));
    }
}
