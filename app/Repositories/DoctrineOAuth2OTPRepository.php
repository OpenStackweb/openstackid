<?php namespace App\Repositories;
/**
 * Copyright 2019 OpenStack Foundation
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
use App\libs\OAuth2\Repositories\IOAuth2OTPRepository;
use App\libs\Utils\PunnyCodeHelper;
use Models\OAuth2\Client;
use Models\OAuth2\OAuth2OTP;
/**
 * Class DoctrineOAuth2OTPRepository
 * @package App\Repositories
 */
class DoctrineOAuth2OTPRepository
    extends ModelDoctrineRepository
    implements IOAuth2OTPRepository
{

    protected function getBaseEntity(): string
    {
       return OAuth2OTP::class;
    }

    public function getByValue(string $value): ?OAuth2OTP
    {
        return $this->findOneBy(['value' => trim($value)]);
    }

    /**
     * @param string $connection
     * @param string $user_name
     * @param Client|null $client
     * @return OAuth2OTP|null
     */
    public function getLatestByConnectionAndUserNameNotRedeemed
    (
        string $connection,
        string $user_name,
        ?Client $client
    ):?OAuth2OTP
    {
        $user_name = PunnyCodeHelper::encodeEmail($user_name);

        $query = $this->getEntityManager()
            ->createQueryBuilder()
            ->select("e")
            ->from($this->getBaseEntity(), "e")
            ->where("e.connection = (:connection)")
            ->andWhere("(e.email = (:user_name) or e.phone_number = (:user_name))")
            ->andWhere("e.redeemed_at is null")
            ->setParameter("connection", $connection)
            ->setParameter("user_name", $user_name);
        // add client id condition
        if(!is_null($client)){
            $query->join("e.client", "c")->andWhere("c.id = :client_id")
                ->setParameter("client_id", $client->getId());
        }
        // try to get the latest one
        $query->addOrderBy("e.id", "DESC");
        return $query->getQuery()
            ->setMaxResults(1)
            ->getOneOrNullResult();
    }

    /**
     * @param string $user_name
     * @param Client|null $client
     * @return OAuth2OTP[]
     */
    public function getByUserNameNotRedeemed
    (
        string $user_name,
        ?Client $client = null,
        ?string $purpose = null
    )
    {
        $user_name = PunnyCodeHelper::encodeEmail($user_name);

        $query = $this->getEntityManager()
            ->createQueryBuilder()
            ->select("e")
            ->from($this->getBaseEntity(), "e")
            ->andWhere("(e.email = (:user_name) or e.phone_number = (:user_name))")
            ->andWhere("e.redeemed_at is null")
            ->setParameter("user_name", $user_name);
        if(!is_null($purpose)){
            $query->andWhere("e.purpose = (:purpose)")->setParameter("purpose", $purpose);
        }
        // add client id condition
        if(!is_null($client)){
            $query->join("e.client", "c")->andWhere("c.id = :client_id")
                ->setParameter("client_id", $client->getId());
        }
        $query->addOrderBy("e.id", "DESC");
        return $query->getQuery()->getResult();
    }

    /**
     * @inheritDoc
     */
    public function getPendingByUserNameConnectionAndPurpose
    (
        string $user_name,
        string $connection,
        string $purpose,
        ?Client $client
    ): array
    {
        $user_name = PunnyCodeHelper::encodeEmail($user_name);

        $query = $this->getEntityManager()
            ->createQueryBuilder()
            ->select("e")
            ->from($this->getBaseEntity(), "e")
            ->where("e.connection = (:connection)")
            ->andWhere("e.purpose = (:purpose)")
            ->andWhere("(e.email = (:user_name) or e.phone_number = (:user_name))")
            ->andWhere("e.redeemed_at is null")
            ->andWhere("e.redeemed_attempts < :max_attempts")
            ->setParameter("connection", $connection)
            ->setParameter("purpose", $purpose)
            ->setParameter("user_name", $user_name)
            ->setParameter("max_attempts", OAuth2OTP::MaxRedeemAttempts);

        $this->scopeToClient($query, $client);

        return $query->addOrderBy("e.id", "ASC")->getQuery()->getResult();
    }

    /**
     * The code a submission can hit: not redeemed, with that value, connection and
     * purpose, issued to that client (or to no client). It is the same set that
     * getPendingByUserNameConnectionAndPurpose() counts against, minus the codes
     * already at the cap, which are returned so the caller can tell they are spent.
     *
     * @inheritDoc
     */
    public function getNotRedeemedByValueUserNameConnectionAndPurpose
    (
        string $value,
        string $user_name,
        string $connection,
        string $purpose,
        ?Client $client
    ): ?OAuth2OTP
    {
        $user_name = PunnyCodeHelper::encodeEmail($user_name);

        $query = $this->getEntityManager()
            ->createQueryBuilder()
            ->select("e")
            ->from($this->getBaseEntity(), "e")
            ->where("e.connection = (:connection) and e.value = (:value)")
            ->andWhere("e.purpose = (:purpose)")
            ->andWhere("(e.email = (:user_name) or e.phone_number = (:user_name))")
            ->andWhere("e.redeemed_at is null")
            ->setParameter("connection", $connection)
            ->setParameter("purpose", $purpose)
            ->setParameter("user_name", $user_name)
            ->setParameter("value", trim($value));

        $this->scopeToClient($query, $client);

        return $query->addOrderBy("e.id", "DESC")
            ->getQuery()
            ->setMaxResults(1)
            ->getOneOrNullResult();
    }

    /**
     * A submission that names no client can only reach the codes issued to no
     * client, and one that names a client only that client's: the lookup and the
     * attempt counting must agree on this, or a guess can hit a code it never spends.
     */
    private function scopeToClient(\Doctrine\ORM\QueryBuilder $query, ?Client $client): void
    {
        if (is_null($client)) {
            $query->andWhere("e.client is null");
            return;
        }
        $query->join("e.client", "c")->andWhere("c.id = :client_id")
            ->setParameter("client_id", $client->getId());
    }

    /**
     * Lenient on the client: with no client it matches a code issued to any client.
     * That is what the 2FA verification needs, because the challenge is already bound
     * to the session and the client of the pending request may be gone by then.
     * A submission that has to be limited to one set of codes uses
     * getNotRedeemedByValueUserNameConnectionAndPurpose() instead.
     *
     * @param string $value
     * @param string $connection
     * @param string $user_name
     * @param Client|null $client
     * @param string $purpose
     * @return OAuth2OTP|null
     * @throws \Doctrine\ORM\NonUniqueResultException
     */
    public function getByValueConnectionAndUserName
    (
        string $value,
        string $connection,
        string $user_name,
        ?Client $client,
        string $purpose
    ): ?OAuth2OTP
    {
        $user_name = PunnyCodeHelper::encodeEmail($user_name);

        $query = $this->getEntityManager()
            ->createQueryBuilder()
            ->select("e")
            ->from($this->getBaseEntity(), "e")
            ->where("e.connection = (:connection) and e.value = (:value)")
            ->andWhere("(e.email = (:user_name) or e.phone_number = (:user_name))")
            ->andWhere("e.redeemed_at is null")
            ->andWhere("e.purpose = (:purpose)")
            ->setParameter("purpose", $purpose)
            ->setParameter("connection", $connection)
            ->setParameter("user_name", $user_name)
            ->setParameter("value", trim($value));
        // add client id condition
        if(!is_null($client)){
            $query->join("e.client", "c")->andWhere("c.id = :client_id")
                ->setParameter("client_id", $client->getId());
        }
        // try to get the latest one
        $query->addOrderBy("e.id", "DESC");
        return $query->getQuery()
            ->setMaxResults(1)
            ->getOneOrNullResult();
    }

    public function refreshExclusiveLock(OAuth2OTP $otp): void
    {
        // Single round-trip: SELECT ... FOR UPDATE that also re-hydrates the entity.
        $this->getEntityManager()->refresh($otp, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
    }
}