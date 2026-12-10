<?php namespace Tests\unit;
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

use App\Mail\UserEmailVerificationRequest;
use App\Mail\WelcomeNewUserEmail;
use Auth\User;
use Illuminate\Support\Facades\Session;
use LaravelDoctrine\ORM\Facades\EntityManager;
use Tests\BrowserKitTestCase;

/**
 * Class ProfileLinkBioLinkAliasTest
 *
 * $bio_link was renamed to $profile_link. Templates from other branches (the
 * redesigned FNTECH welcome email) still read $bio_link; an undefined variable
 * makes Laravel throw, so the mailables keep it as an alias of the signed link.
 */
final class ProfileLinkBioLinkAliasTest extends BrowserKitTestCase
{
    private User $user;

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        Session::start();
        config(['mail.from' => ['address' => 'noreply@example.com', 'name' => 'noreply']]);
        $this->user = EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']);
    }

    public function testWelcomeEmailBioLinkIsAliasOfProfileLink(): void
    {
        $mail = new WelcomeNewUserEmail($this->user, null);

        $this->assertNotEmpty($mail->profile_link);
        $this->assertSame($mail->profile_link, $mail->bio_link);
        $this->assertStringContainsString('signature=', $mail->bio_link);
    }

    public function testVerificationRequestEmailBioLinkIsAliasOfProfileLink(): void
    {
        $mail = new UserEmailVerificationRequest($this->user, 'https://example.com/verify');

        $this->assertNotEmpty($mail->profile_link);
        $this->assertSame($mail->profile_link, $mail->bio_link);
    }
}
