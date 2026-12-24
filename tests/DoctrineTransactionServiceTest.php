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

use Doctrine\DBAL\ConnectionException as DBALConnectionException;
use Doctrine\DBAL\Driver\PDO\Exception as PDODriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use LaravelDoctrine\ORM\Facades\Registry;
use App\Models\Utils\BaseEntity;
use RuntimeException;
use Utils\Db\ITransactionService;

/**
 * Class DoctrineTransactionServiceTest
 * A nested transaction joins the outer one: a failure inside it rolls back and retries the whole unit of work,
 * never the inner part alone.
 * @package Tests
 */
final class DoctrineTransactionServiceTest extends TestCase
{
    private const Table = 'tx_service_test';

    private ITransactionService $tx_service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tx_service = app(ITransactionService::class);
        $this->connection()->executeStatement(
            sprintf('CREATE TABLE IF NOT EXISTS %s (id INT AUTO_INCREMENT PRIMARY KEY, label VARCHAR(64) NOT NULL)', self::Table)
        );
        $this->connection()->executeStatement(sprintf('DELETE FROM %s', self::Table));
    }

    protected function tearDown(): void
    {
        $this->connection()->executeStatement(sprintf('DROP TABLE IF EXISTS %s', self::Table));
        parent::tearDown();
    }

    private function connection()
    {
        return Registry::getManager(BaseEntity::EntityManager)->getConnection();
    }

    private function insert(string $label): void
    {
        $this->connection()->insert(self::Table, ['label' => $label]);
    }

    private function labels(): array
    {
        return $this->connection()->fetchFirstColumn(sprintf('SELECT label FROM %s ORDER BY id', self::Table));
    }

    private function deadlock(): DeadlockException
    {
        return new DeadlockException(PDODriverException::new(new \PDOException('Deadlock found when trying to get lock')), null);
    }

    public function testNestedTransactionIsRolledBackWithTheOuterOne(): void
    {
        try {
            $this->tx_service->transaction(function () {
                $this->tx_service->transaction(function () {
                    $this->insert('inner');
                });
                throw new RuntimeException('outer fails after the inner transaction returned');
            });
            $this->fail('the outer transaction should have thrown');
        } catch (RuntimeException $ex) {
            $this->assertEquals('outer fails after the inner transaction returned', $ex->getMessage());
        }

        // the inner work was not committed on its own
        $this->assertEquals([], $this->labels());
    }

    public function testRetryableFailureInsideANestedTransactionRetriesTheWholeUnitOfWork(): void
    {
        $outer_runs = 0;
        $inner_runs = 0;

        $this->tx_service->transaction(function () use (&$outer_runs, &$inner_runs) {
            $outer_runs++;
            $this->insert(sprintf('outer %d', $outer_runs));
            $this->tx_service->transaction(function () use (&$inner_runs) {
                $inner_runs++;
                $this->insert(sprintf('inner %d', $inner_runs));
                if ($inner_runs === 1)
                    throw $this->deadlock();
            });
        });

        // the outer closure ran again together with the inner one
        $this->assertEquals(2, $outer_runs);
        $this->assertEquals(2, $inner_runs);
        // only the second attempt was committed, as one unit
        $this->assertEquals(['outer 2', 'inner 2'], $this->labels());
    }

    public function testNonRetryableFailureInsideANestedTransactionReachesTheCaller(): void
    {
        $outer_runs = 0;

        try {
            $this->tx_service->transaction(function () use (&$outer_runs) {
                $outer_runs++;
                $this->insert('outer');
                $this->tx_service->transaction(function () {
                    throw new RuntimeException('inner fails');
                });
            });
            $this->fail('the transaction should have thrown');
        } catch (RuntimeException $ex) {
            $this->assertEquals('inner fails', $ex->getMessage());
        }

        $this->assertEquals(1, $outer_runs);
        $this->assertEquals([], $this->labels());
    }

    public function testNestedFailureSwallowedByTheCallerDoesNotCommitPartOfTheUnitOfWork(): void
    {
        $outer_runs = 0;

        try {
            $this->tx_service->transaction(function () use (&$outer_runs) {
                $outer_runs++;
                $this->insert('outer');
                try {
                    $this->tx_service->transaction(function () {
                        $this->insert('inner half');
                        throw $this->deadlock();
                    });
                } catch (DeadlockException $ex) {
                    // a caller in between that catches the failure, like a security policy does
                }
                $this->insert('outer after');
            });
            $this->fail('the outermost commit should have failed');
        } catch (DBALConnectionException $ex) {
            $this->assertStringContainsString('rollback only', $ex->getMessage());
        }

        // nothing of the unit of work was committed, and it was not run again
        $this->assertEquals(1, $outer_runs);
        $this->assertEquals([], $this->labels());

        // the connection is usable and no transaction is left open
        $this->tx_service->transaction(function () {
            $this->insert('after');
        });
        $this->assertEquals(['after'], $this->labels());
    }
}
