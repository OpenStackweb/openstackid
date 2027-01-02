<?php namespace Auth\Repositories;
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
use Auth\User;
use models\utils\IBaseRepository;
/**
 * Interface IUserRepository
 * @package Auth\Repositories
 */
interface IUserRepository extends IBaseRepository
{

    /**
     * @param string $token
     * @return User
     */
    public function getByToken(string $token):?User;

    /**
     * @param string $term
     * @return User
     */
    public function getByEmailOrName(string $term):?User;

    /**
     * @param string $user_identifier
     * @return User
     */
    public function getByIdentifier($user_identifier):?User;

    /**
     * @param string $token
     * @return User|null
     */
    public function getByVerificationEmailToken(string $token):?User;

    public function getByIdWithGroups(int $id): ?User;

    /**
     * Reads the users row with SELECT ... FOR UPDATE, also when the entity is already managed: its fields are
     * re-hydrated from the row, so the caller works on the stored values. Null when the row is gone.
     * A concurrent deactivation waits for the caller's transaction, or is seen by it.
     * Needs an active transaction.
     * @param int $id
     * @return User|null
     */
    public function getByIdExclusiveLock($id);

    /**
     * Reads what a lock of the account writes, with SELECT ... FOR UPDATE and without touching the managed
     * entity: the caller can compare the stored values with the ones it read before.
     * Needs an active transaction.
     * @param int $id
     * @return array|null [active, sessions_invalid_before] as stored, null when the row is gone
     */
    public function getLockStateForUpdate(int $id): ?array;

    /**
     * Nothing makes (external_provider, external_id) unique: social login
     * finds accounts by email, so one external identity can end up on more
     * than one account.
     * @param string $provider
     * @param string $external_id
     * @return User[]
     */
    public function getAllByExternalId(string $provider, string $external_id): array;
} 