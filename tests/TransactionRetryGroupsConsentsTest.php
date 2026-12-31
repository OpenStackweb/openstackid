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

use App\libs\Auth\Repositories\IGroupRepository;
use App\Services\Auth\IGroupService;
use Auth\Group;
use Auth\User;
use Doctrine\ORM\UnitOfWork;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Models\OAuth2\Client;
use Models\OAuth2\UserConsent;
use Models\OpenId\OpenIdTrustedSite;
use OAuth2\Services\IUserConsentService;
use OpenId\Services\ITrustedSitesService;
use OpenId\Services\IUserService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesPlainUsers;
use Tests\Concerns\InjectsDeadlock;
use Utils\Services\IAuthService;

/**
 * Consents, trusted sites, groups and profile photos when their transaction is retried: the
 * entities the caller holds are unknown to the EntityManager of the retry.
 */
final class TransactionRetryGroupsConsentsTest extends OpenStackIDBaseTestCase
{
    use InjectsDeadlock;
    use CreatesPlainUsers;

    public function testAConsentIsStoredByARetriedTransaction(): void
    {
        $user = $this->createPlainUser('consenting');
        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_test_app']);
        $clients = DB::table('oauth2_client')->count();
        $state = $this->deadlockOnceOnInsertOf(UserConsent::class);

        App::make(IUserConsentService::class)->addUserConsent($user, $client, 'profile email');

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, DB::table('oauth2_user_consents')->where(['user_id' => $user->getId(), 'client_id' => $client->getId()])->count());
        $this->assertSame($clients, DB::table('oauth2_client')->count(), 'the client was inserted again');
    }

    public function testATrustedSiteIsStoredByARetriedTransaction(): void
    {
        $user = $this->createPlainUser('trusting');
        $state = $this->deadlockOnceOnInsertOf(OpenIdTrustedSite::class);

        App::make(ITrustedSitesService::class)->addTrustedSite($user, 'https://rp.example.com/', IAuthService::AuthorizationResponse_AllowForever);

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame(1, DB::table('openid_trusted_sites')->where('user_id', $user->getId())->count());
    }

    public static function memberships(): array
    {
        return ['add' => [true], 'remove' => [false]];
    }

    #[DataProvider('memberships')]
    public function testAGroupMembershipChangeIsStoredByARetriedTransaction(bool $add): void
    {
        $user = $this->createPlainUser('member');
        $group_id = (int) DB::table('groups')->value('id');
        DB::table('user_groups')->where('user_id', $user->getId())->delete();
        if (!$add) DB::table('user_groups')->insert(['user_id' => $user->getId(), 'group_id' => $group_id]);
        EntityManager::clear();
        // as the controller does, outside the transaction
        $group = App::make(IGroupRepository::class)->getById($group_id);
        $this->assertInstanceOf(Group::class, $group);
        $groups = DB::table('groups')->count();
        $state = $this->deadlockOnceOnFlush(fn(UnitOfWork $uow) => !empty($uow->getScheduledCollectionUpdates()));
        $service = App::make(IGroupService::class);

        $add ? $service->addUser2Group($group, $user->getId()) : $service->removeUserFromGroup($group, $user->getId());

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertSame((int) $add, DB::table('user_groups')->where(['user_id' => $user->getId(), 'group_id' => $group_id])->count());
        $this->assertSame($groups, DB::table('groups')->count(), 'the group was inserted again');
    }

    public function testAProfilePhotoIsUploadedOnceByARetriedTransaction(): void
    {
        $disk = Config::get('filesystems.cloud');
        Storage::fake($disk);
        $user = $this->createPlainUser('photo');
        $state = $this->deadlockOnceOnUpdateOf(User::class);

        App::make(IUserService::class)->updateProfilePhoto($user->getId(), UploadedFile::fake()->create('me.png', 10, 'image/png'));

        $this->assertTrue($state->raised, 'the deadlock was not injected');
        $this->assertCount(1, Storage::disk($disk)->allFiles(), 'the photo was uploaded again');
        $this->assertSame('me.png', DB::table('users')->where('id', $user->getId())->value('pic'));
    }
}
