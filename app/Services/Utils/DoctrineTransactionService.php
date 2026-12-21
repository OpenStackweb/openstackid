<?php namespace App\Services\Utils;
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
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\TransactionIsolationLevel;
use Illuminate\Support\Facades\Log;
use Closure;
use LaravelDoctrine\ORM\Facades\Registry;
use Doctrine\DBAL\Exception\RetryableException;
use Exception;
use Throwable;
use ErrorException;
use Utils\Db\ITransactionService;
/**
 * Class DoctrineTransactionService
 * @package App\Services\Utils
 */
final class DoctrineTransactionService implements ITransactionService
{
    /**
     * @var string
     */
    private $manager_name;

    const MaxRetries = 10;

    /**
     * Closures registered through afterCommit while a transaction is active,
     * they run once the outermost transaction is committed.
     * @var Closure[]
     */
    private $after_commit_callbacks = [];

    /**
     * DoctrineTransactionService constructor.
     * @param string $manager_name
     */
    public function __construct($manager_name)
    {
        $this->manager_name = $manager_name;
    }

    /**
     * @param Exception $e
     * @return bool
     */
    public function shouldReconnect(\Exception $e):bool
    {
        Log::debug
        (
            sprintf
            (
                "DoctrineTransactionService::shouldReconnect %s code %s message %s",
                get_class($e),
                $e->getCode(),
                $e->getMessage()
            )
        );
        if($e instanceof ErrorException && str_contains($e->getMessage(), "Packets out of order")){
            Log::debug
            (
                sprintf
                (
                    "DoctrineTransactionService::shouldReconnect %s Packets out of order true",
                    get_class($e),
                )
            );
            return true;
        }
        if($e instanceof RetryableException) {
            Log::debug
            (
                sprintf
                (
                    "DoctrineTransactionService::shouldReconnect %s true",
                    get_class($e),
                )
            );
            return true;
        }
        if($e instanceof ConnectionLost) {
            Log::debug
            (
                sprintf
                (
                    "DoctrineTransactionService::shouldReconnect %s true",
                    get_class($e),
                )
            );
            return true;
        }
        if($e instanceof ConnectionException) {
            Log::debug
            (
                sprintf
                (
                    "DoctrineTransactionService::shouldReconnect %s true",
                    get_class($e),
                )
            );
            return true;
        }
        if($e instanceof \PDOException){
            switch(intval($e->getCode())){
                case 2006:
                    Log::warning("DoctrineTransactionService::shouldReconnect: MySQL server has gone away true");
                    return true;
                case 2002:
                    Log::warning("DoctrineTransactionService::shouldReconnect: php_network_getaddresses: getaddrinfo failed: nodename nor servname provided, or not known true");
                    return true;
            }
        }
        Log::debug
        (
            sprintf
            (
                "DoctrineTransactionService::shouldReconnect %s false",
                get_class($e),
            )
        );
        return false;
    }

    /**
     * @param Closure $callback
     * @param int $isolationLevel
     * @return mixed|null
     * @throws Exception
     */
    public function transaction(Closure $callback,  int $isolationLevel = TransactionIsolationLevel::READ_COMMITTED)
    {
        $retry  = 0;
        $done   = false;
        $result = null;

        // a nested call joins the transaction already open: it neither commits nor retries on its own.
        // A failure goes up to the outermost call, which rolls back and retries the whole unit of work;
        // retrying only the inner part would run it on a new connection, outside the outer transaction,
        // and commit it alone while the outer work is lost.
        // A caller in between can catch the failure: the transaction is marked rollback only, so the outermost
        // commit fails (and the unit of work is rolled back) instead of committing the part that ran.
        $em = Registry::getManager($this->manager_name);
        if ($em->isOpen() && $em->getConnection()->isTransactionActive()) {
            try {
                $result = $callback($this);
                $em->flush();
                return $result;
            } catch (Throwable $ex) {
                Log::warning(sprintf("DoctrineTransactionService::transaction nested transaction failed, marking the outer one rollback only: %s", $ex->getMessage()));
                $em->getConnection()->setRollbackOnly();
                throw $ex;
            }
        }

        while (!$done and $retry < self::MaxRetries) {
            try {
                $em  = Registry::getManager($this->manager_name);
                if (!$em->isOpen()) {
                    Log::warning("DoctrineTransactionService::transaction: entity manager is closed!, trying to re open...");
                    $em = Registry::resetManager($this->manager_name);
                }
                $em->getConnection()->setTransactionIsolation($isolationLevel);
                $em->getConnection()->beginTransaction(); // suspend auto-commit
                $result = $callback($this);
                $em->flush();
                $em->getConnection()->commit();
                $done = true;
            }
            catch (Exception $ex) {
                // the work of this attempt is discarded, so are its post commit actions
                $this->after_commit_callbacks = [];
                $retry++;
                $em->getConnection()->close();
                $em->close();
                if($em->getConnection()->isTransactionActive())
                    $em->getConnection()->rollBack();
                Registry::resetManager($this->manager_name);

                if($this->shouldReconnect($ex)){
                    Log::warning
                    (
                        sprintf
                        (
                            "DoctrineTransactionService::transaction should reconnect %s retry %s",
                            $ex->getMessage(),
                            $retry
                        )
                    );
                    if ($retry === self::MaxRetries) {
                        Log::warning(sprintf("DoctrineTransactionService::transaction Max Retry Reached %s", $retry));
                        Log::error($ex);
                        throw $ex;
                    }
                    continue;
                }
                Log::warning("DoctrineTransactionService::transaction rolling back TX");
                Log::warning($ex);
                throw $ex;
            }
        }

        $this->runAfterCommitCallbacks();

        return $result;
    }

    /**
     * @inheritDoc
     */
    public function afterCommit(Closure $callback): void
    {
        $em = Registry::getManager($this->manager_name);
        if ($em->isOpen() && $em->getConnection()->isTransactionActive()) {
            $this->after_commit_callbacks[] = $callback;
            return;
        }
        $callback();
    }

    /**
     * Runs the pending post commit actions, only when the outermost transaction is over.
     * The data is already committed at this point, so a failure here is logged and does not
     * fail (nor retry) the transaction that produced it.
     */
    private function runAfterCommitCallbacks(): void
    {
        $em = Registry::getManager($this->manager_name);
        if ($em->isOpen() && $em->getConnection()->isTransactionActive()) return;

        while (count($this->after_commit_callbacks) > 0) {
            // detach the committed batch first: a callback that runs a transaction of its own and fails
            // clears the shared queue, that must not discard the callbacks of this batch that are still pending
            $batch = $this->after_commit_callbacks;
            $this->after_commit_callbacks = [];
            foreach ($batch as $callback) {
                try {
                    $callback();
                } catch (\Throwable $ex) {
                    Log::error($ex);
                }
            }
        }
    }
}