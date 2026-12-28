<?php namespace App\Services\Auth;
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
use App\Jobs\PublishUserUpdated;
use App\libs\Auth\SocialLoginProviders;
use App\Models\Utils\BaseEntity;
use App\Services\AbstractService;
use Auth\Repositories\IUserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use LaravelDoctrine\ORM\Facades\Registry;
use models\utils\RandomGenerator;
use libs\utils\ITransactionService;

/**
 * Class FacebookDataDeletionService
 * @package App\Services\Auth
 */
final class FacebookDataDeletionService extends AbstractService implements IFacebookDataDeletionService
{
    const Table = 'facebook_deletion_requests';

    /**
     * @var IUserRepository
     */
    private $user_repository;

    /**
     * FacebookDataDeletionService constructor.
     * @param IUserRepository $user_repository
     * @param ITransactionService $tx_service
     */
    public function __construct(IUserRepository $user_repository, ITransactionService $tx_service)
    {
        parent::__construct($tx_service);
        $this->user_repository = $user_repository;
    }

    /**
     * Resolved fresh on every call (never cached on the instance), matching
     * DoctrineRepository::getEntityManager() - DoctrineTransactionService::transaction()
     * can swap in a new EntityManager mid-request on a retryable connection error
     * (Registry::resetManager()), and a cached reference would then point at a
     * closed connection.
     * @return EntityManagerInterface
     */
    private function getEntityManager(): EntityManagerInterface
    {
        return Registry::getManager(BaseEntity::EntityManager);
    }

    /**
     * @inheritDoc
     */
    public function processDeletionRequest(string $external_id, string $provider = SocialLoginProviders::Facebook): array
    {
        [$result, $unlinked_users] = $this->tx_service->transaction(function () use ($external_id, $provider) {

            // always unlink, even on a repeat: the same external identity can be
            // on more than one account, or be linked again to a new account after
            // an earlier request was handled (social login finds accounts by
            // email only). Unlinking is idempotent; only the audit row and its
            // confirmation code are de-duplicated.
            $users = $this->user_repository->getAllByExternalId($provider, $external_id);
            foreach ($users as $user) {
                $user->setExternalId(null);
                $user->setExternalProvider(null);
                $user->setExternalPic(null);
            }

            if (count($users) > 1) {
                Log::warning(sprintf("FacebookDataDeletionService::processDeletionRequest unlinked %s accounts sharing one external id (user ids %s)", count($users), implode(',', array_map(fn($u) => $u->getId(), $users))));
            }

            $user_id = count($users) > 0 ? $users[0]->getId() : null;

            $existing = $this->findRequest($provider, $external_id);
            if (!is_null($existing)) {
                return [$this->toResult($this->markCompletedIfUnlinked($existing, $user_id)), $users];
            }

            $status = is_null($user_id) ? self::StatusNotFound : self::StatusCompleted;

            $confirmation_code = (new RandomGenerator())->randomToken('sha256');

            // Inserted through the same Doctrine DBAL connection the user-entity
            // flush below uses (via $this->tx_service->transaction()), so both
            // writes commit or roll back together - using Laravel's separately
            // autocommitting `DB` facade connection here would let this row
            // persist even if the flush that actually nulls the user's fields
            // fails afterward.
            try {
                $this->getEntityManager()->getConnection()->insert(self::Table, [
                    'provider' => $provider,
                    'external_id' => $external_id,
                    'confirmation_code' => $confirmation_code,
                    'status' => $status,
                    'user_id' => $user_id,
                    'created_at' => now()->format('Y-m-d H:i:s'),
                    'updated_at' => now()->format('Y-m-d H:i:s'),
                ]);
            } catch (UniqueConstraintViolationException $ex) {
                // a concurrent request already inserted the row for this
                // (provider, external_id) pair before this one committed -
                // two independent statements racing the same unique index.
                // Treat this as the idempotent path instead of failing the request.
                $existing = $this->findRequest($provider, $external_id);
                if (!is_null($existing)) {
                    return [$this->toResult($this->markCompletedIfUnlinked($existing, $user_id)), $users];
                }
                throw $ex;
            }

            return [$this->toResult((object)[
                'confirmation_code' => $confirmation_code,
                'status' => $status,
            ]), $users];
        });

        // after the commit: the consumers (summit-api) read the user back from
        // the IDP when they handle the message, so it has to see the unlink
        foreach ($unlinked_users as $user) {
            try {
                if (Config::get("queue.enable_message_broker", false) == true)
                    PublishUserUpdated::dispatch($user)->onConnection('message_broker');
            } catch (\Exception $ex) {
                // the unlink is already committed and a repeat finds no linked
                // account to publish again: log enough to publish it by hand
                Log::error(sprintf("FacebookDataDeletionService::processDeletionRequest could not publish the update of user %s: %s", $user->getId(), $ex->getMessage()));
            }
        }

        return $result;
    }

    /**
     * @inheritDoc
     */
    public function purgeExpiredRequests(): int
    {
        $cutoff = now()->subDays(self::RetentionDays)->format('Y-m-d H:i:s');

        return (int)$this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM ' . self::Table . ' WHERE created_at < ?',
            [$cutoff]
        );
    }

    /**
     * A request recorded as not_found that unlinks an account on a repeat
     * (the identity was linked after the first request) becomes completed.
     * @param object $row
     * @param int|null $user_id
     * @return object
     */
    private function markCompletedIfUnlinked(object $row, ?int $user_id): object
    {
        if (is_null($user_id) || $row->status === self::StatusCompleted) {
            return $row;
        }

        $this->getEntityManager()->getConnection()->update(self::Table, [
            'status' => self::StatusCompleted,
            'user_id' => $user_id,
            'updated_at' => now()->format('Y-m-d H:i:s'),
        ], ['id' => $row->id]);

        $row->status = self::StatusCompleted;
        $row->user_id = $user_id;
        return $row;
    }

    /**
     * @inheritDoc
     */
    public function getStatus(string $confirmation_code): ?array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT * FROM ' . self::Table . ' WHERE confirmation_code = ?',
            [$confirmation_code]
        );
        return $row === false ? null : $row;
    }

    /**
     * @param string $provider
     * @param string $external_id
     * @return object|null
     */
    private function findRequest(string $provider, string $external_id)
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT * FROM ' . self::Table . ' WHERE provider = ? AND external_id = ?',
            [$provider, $external_id]
        );
        return $row === false ? null : (object)$row;
    }

    /**
     * @param object $row
     * @return array
     */
    private function toResult(object $row): array
    {
        return [
            'confirmation_code' => $row->confirmation_code,
            'status' => $row->status,
            'url' => URL::route('facebook_data_deletion_status', ['confirmation_code' => $row->confirmation_code]),
        ];
    }
}
