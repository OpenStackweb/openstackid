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
use LaravelDoctrine\Migrations\Schema\Builder;
use LaravelDoctrine\Migrations\Schema\Table;

/**
 * Class Version20261222120000
 * The instants of the last lock of a user, written in the transaction of the lock under the lock of its
 * row (unix time in microseconds, null if it was never locked; Version20261222120001 fills the first one for
 * the accounts already locked):
 *  - sessions_invalid_before: every lock. The web sessions that signed in before it are over for good, and so
 *    is a remember me cookie (the token is voided too).
 *  - tokens_revoked_before: the locks that revoke the tokens (the administrative lock and unchecking Active,
 *    not the one caused by failed sign-ins). The refresh tokens and authorization codes created at or before it
 *    cannot be redeemed, and the revocation job leaves the tokens created after it alone.
 * @package Database\Migrations
 */
final class Version20261222120000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $builder = new Builder($schema);

        if ($schema->hasTable("users")) {
            foreach (['sessions_invalid_before', 'tokens_revoked_before'] as $column) {
                if (!$builder->hasColumn("users", $column)) {
                    $builder->table('users', function (Table $table) use ($column) {
                        $table->bigInteger($column)->setNotnull(false);
                    });
                }
            }
        }
    }

    public function down(Schema $schema): void
    {
        $builder = new Builder($schema);

        if ($schema->hasTable("users")) {
            foreach (['sessions_invalid_before', 'tokens_revoked_before'] as $column) {
                if ($builder->hasColumn("users", $column)) {
                    $builder->table('users', function (Table $table) use ($column) {
                        $table->dropColumn($column);
                    });
                }
            }
        }
    }
}
