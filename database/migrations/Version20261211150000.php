<?php
namespace Database\Migrations;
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
 * Class Version20261211150000
 * @package Database\Migrations
 *
 * Tells a single-use code that signs in on its own (passwordless) apart from the
 * second factor of a password or social sign-in (mfa). Codes pending at deploy
 * time would default to passwordless and a pending 2FA code would sign in on
 * its own, so every pending code except the reusable inline ones is used up
 * here (attempts at the cap): the user has to ask for a new one.
 */
final class Version20261211150000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $builder = new Builder($schema);

        if ($schema->hasTable("oauth2_otp") && !$builder->hasColumn("oauth2_otp", "purpose")) {
            $builder->table('oauth2_otp', function (Table $table) {
                $table->string('purpose')->setNotnull(true)->setDefault('passwordless');
            });
        }
    }

    public function postUp(Schema $schema): void
    {
        if (!$schema->hasTable("oauth2_otp")) {
            return;
        }

        // attempts at the cap make isValid() false whatever the age of the code,
        // which a lifetime does not: a code created a moment ago would stay alive
        $this->connection->executeStatement(
            "UPDATE oauth2_otp SET redeemed_attempts = 3
             WHERE redeemed_at IS NULL AND connection <> 'inline'"
        );
    }

    public function down(Schema $schema): void
    {
        $builder = new Builder($schema);

        if ($schema->hasTable("oauth2_otp") && $builder->hasColumn("oauth2_otp", "purpose")) {
            $builder->table('oauth2_otp', function (Table $table) {
                $table->dropColumn('purpose');
            });
        }
    }
}
