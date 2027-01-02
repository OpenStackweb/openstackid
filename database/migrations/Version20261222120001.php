<?php namespace Database\Migrations;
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
use Doctrine\Migrations\AbstractMigration;
use Doctrine\DBAL\Schema\Schema as Schema;

/**
 * Class Version20261222120001
 * Backfill of the accounts locked before the columns of Version20261222120000 existed: deActivate() only writes
 * on an active user, so they would keep their remember me token and sessions without epoch, both valid again
 * after an unlock. tokens_revoked_before stays null: the rows do not say whether the lock was the automatic one.
 *
 * A migration of its own, with addSql(): the columns must exist when it runs, and a dry run only prints it.
 * The previous code keeps locking accounts until the new one is live: run the same UPDATE again then (it only
 * touches the accounts it has not covered).
 * @package Database\Migrations
 */
final class Version20261222120001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        if (!$schema->hasTable("users")) {
            return;
        }

        $this->addSql(
            "UPDATE users
             SET remember_token = NULL,
                 sessions_invalid_before = CAST(UNIX_TIMESTAMP(NOW(6)) * 1000000 AS UNSIGNED)
             WHERE active = 0 AND sessions_invalid_before IS NULL"
        );
    }

    public function down(Schema $schema): void
    {
        // nothing to undo: the down of Version20261222120000 drops the column
    }
}
