<?php namespace Tests\Concerns;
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
use Auth\AuthHelper;
use Auth\User;
use LaravelDoctrine\ORM\Facades\EntityManager;

/**
 * Trait CreatesPlainUsers
 * Users outside any enforced-2FA group (the seeded admins are in one), so the
 * password alone signs them in.
 * @package Tests\Concerns
 */
trait CreatesPlainUsers
{
    protected static string $plainUserPassword = '1Qaz2wsx!9';

    protected function createPlainUser(string $label): User
    {
        $email = $label . '.' . uniqid() . '@test.invalid';
        $user = UserFactory::build([
            'first_name'     => ucfirst($label),
            'last_name'      => 'Tester',
            'email'          => $email,
            'password'       => self::$plainUserPassword,
            'password_enc'   => AuthHelper::AlgSHA1_V2_4,
            'active'         => true,
            'email_verified' => true,
            'identifier'     => $label . '.' . uniqid(),
        ]);
        EntityManager::persist($user);
        EntityManager::flush();
        return $user;
    }
}
