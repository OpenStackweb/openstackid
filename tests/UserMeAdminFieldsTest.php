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

use App\libs\Auth\Factories\UserFactory;
use Auth\Group;
use Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use LaravelDoctrine\ORM\Facades\EntityManager;

/**
 * Class UserMeAdminFieldsTest
 *
 * PUT admin/api/v1/users/me is the endpoint of the owner of the account: it must not set active,
 * email_verified or groups, which only a server admin sets through PUT admin/api/v1/users/{id}.
 * Otherwise a user could claim as verified an email it does not own (the IdP tells every application),
 * join a group, or reactivate its own account after a lock.
 *
 * The tests run with the whole middleware stack and read the database directly, not the entity manager.
 *
 * @package Tests
 */
final class UserMeAdminFieldsTest extends OpenStackIDBaseTestCase
{
    /**
     * Secure requests, so the ssl middleware does not redirect when server.ssl_enabled is on.
     * @var string
     */
    protected $baseUrl = 'https://local.idp.com';

    /**
     * @param array $groups
     * @return User an active user with a verified email, in the given groups
     */
    private function buildUser(array $groups = []): User
    {
        $suffix = strtolower(str_random(12));

        $user = UserFactory::build([
            'first_name'     => 'Plain',
            'last_name'      => 'User',
            'email'          => sprintf('plain.%s@test.com', $suffix),
            'password'       => '1Qaz2wsx!9',
            'active'         => true,
            'email_verified' => true,
            'identifier'     => 'plain.' . $suffix,
        ]);

        foreach ($groups as $group)
            $user->addToGroup($group);

        EntityManager::persist($user);
        EntityManager::flush();
        // from here on the requests must read the user from the database, like a real request does
        EntityManager::clear();

        return EntityManager::getRepository(User::class)->find($user->getId());
    }

    private function getUserRow(int $id): \stdClass
    {
        $row = DB::table('users')->where('id', $id)->first();
        $this->assertNotNull($row);
        return $row;
    }

    /**
     * @param int $id
     * @return int[] ids of the groups the user belongs to, sorted
     */
    private function getGroupIds(int $id): array
    {
        $ids = DB::table('user_groups')->where('user_id', $id)->pluck('group_id')->map(fn($i) => intval($i))->all();
        sort($ids);
        return $ids;
    }

    /**
     * A user in no group changes its email to one it does not own and then asks for it to be verified:
     * the first call clears the verification, the second must not set it again.
     */
    public function testUserWithNoGroupsCannotVerifyAnEmailItDoesNotOwn(): void
    {
        Mail::fake();
        $user      = $this->buildUser();
        $new_email = sprintf('not.mine.%s@test.com', strtolower(str_random(12)));
        $this->be($user, 'web');

        $this->put('/admin/api/v1/users/me', ['email' => $new_email])->assertResponseStatus(201);

        $row = $this->getUserRow($user->getId());
        $this->assertEquals($new_email, $row->email);
        $this->assertEquals(0, $row->email_verified, 'a new email is not verified until its owner confirms it');

        EntityManager::clear();
        $this->be(EntityManager::getRepository(User::class)->find($user->getId()), 'web');

        $this->put('/admin/api/v1/users/me', ['email_verified' => 1])->assertResponseStatus(201);

        $row = $this->getUserRow($user->getId());
        $this->assertEquals($new_email, $row->email);
        $this->assertEquals(0, $row->email_verified, 'the user cannot mark its own email as verified');
    }

    /**
     * /users/me updates the profile but ignores active, email_verified and groups.
     */
    public function testUserCannotChangeItsAdminFieldsThroughMe(): void
    {
        $groups = EntityManager::getRepository(Group::class)->findAll();
        $this->assertGreaterThanOrEqual(2, count($groups), 'the seeder must provide at least two groups');
        $own_group   = $groups[0];
        $other_group = $groups[1];

        $user = $this->buildUser([$own_group]);
        $this->be($user, 'web');
        $current_groups = $this->getGroupIds($user->getId());
        $this->assertEquals([$own_group->getId()], $current_groups);

        $this->put('/admin/api/v1/users/me', [
            'active'         => 0,
            'email_verified' => 0,
            'groups'         => [$own_group->getId(), $other_group->getId()],
            'first_name'     => 'Renamed',
        ])->assertResponseStatus(201);

        $row = $this->getUserRow($user->getId());
        $this->assertEquals('Renamed', $row->first_name, 'the profile fields are still updated');
        $this->assertEquals(1, $row->active);
        $this->assertEquals(1, $row->email_verified);
        $this->assertEquals($current_groups, $this->getGroupIds($user->getId()));
    }

    /**
     * The ignored fields are not validated: a malformed value does not reject the rest of the update.
     */
    public function testMalformedAdminFieldsAreIgnoredThroughMe(): void
    {
        $user = $this->buildUser();
        $this->be($user, 'web');

        $this->put('/admin/api/v1/users/me', [
            'active'         => 'abc',
            'email_verified' => 'abc',
            'groups'         => 'abc',
            'first_name'     => 'Renamed',
        ])->assertResponseStatus(201);

        $row = $this->getUserRow($user->getId());
        $this->assertEquals('Renamed', $row->first_name);
        $this->assertEquals(1, $row->active);
        $this->assertEquals(1, $row->email_verified);
        $this->assertEquals([], $this->getGroupIds($user->getId()));
    }
}
