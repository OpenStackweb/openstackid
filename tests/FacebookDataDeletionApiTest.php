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
use App\Jobs\PublishUserUpdated;
use Auth\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use LaravelDoctrine\ORM\Facades\EntityManager;

/**
 * Class FacebookDataDeletionApiTest
 * @package Tests
 */
final class FacebookDataDeletionApiTest extends BrowserKitTestCase
{
    const CallbackUri = '/api/public/v1/facebook/data-deletion';

    protected function prepareForTests(): void
    {
        parent::prepareForTests();
        DB::table('facebook_deletion_requests')->delete();
    }

    private function buildSignedRequest(string $user_id): string
    {
        $secret = Config::get('services.facebook.client_secret');
        $payload = ['algorithm' => 'HMAC-SHA256', 'user_id' => $user_id];
        $encoded_payload = $this->base64UrlEncode(json_encode($payload));
        $sig = hash_hmac('sha256', $encoded_payload, $secret, true);
        $encoded_sig = $this->base64UrlEncode($sig);
        return $encoded_sig . '.' . $encoded_payload;
    }

    private function base64UrlEncode(string $input): string
    {
        return rtrim(strtr(base64_encode($input), '+/', '-_'), '=');
    }

    private function linkSeededUserToFacebook(string $asid, string $identifier = 'sebastian.marcet'): User
    {
        $user_repository = EntityManager::getRepository(User::class);
        $user = $user_repository->findOneBy(["identifier" => $identifier]);
        $user->setExternalId($asid);
        $user->setExternalProvider('facebook');
        $user->setExternalPic('https://graph.facebook.com/pic.jpg');
        EntityManager::persist($user);
        EntityManager::flush();
        return $user;
    }

    public function testMatchedUserIsUnlinkedAndReturnsConfirmation(): void
    {
        $asid = '218471001';
        $user = $this->linkSeededUserToFacebook($asid);
        $email = $user->getEmail();
        $identifier = $user->getIdentifier();
        $sr = $this->buildSignedRequest($asid);

        $response = $this->post(self::CallbackUri, ['signed_request' => $sr]);

        $this->assertResponseStatus(200);
        $json = json_decode($response->response->getContent(), true);
        $this->assertNotEmpty($json['confirmation_code']);
        $this->assertNotEmpty($json['url']);

        $this->assertUnlinked($user);
        // only the Facebook link is removed; the account itself survives
        $account = DB::table('users')->where('id', $user->getId())->first(['email', 'identifier']);
        $this->assertSame($email, $account->email);
        $this->assertSame($identifier, $account->identifier);

        $row = DB::table('facebook_deletion_requests')->where('external_id', $asid)->first();
        $this->assertNotNull($row);
        $this->assertSame('completed', $row->status);
        $this->assertSame($user->getId(), $row->user_id);
    }

    public function testUnmatchedAsidReturns200AndPersistsNotFoundRow(): void
    {
        $asid = 'no-such-user-999999';
        $sr = $this->buildSignedRequest($asid);

        $response = $this->post(self::CallbackUri, ['signed_request' => $sr]);

        $this->assertResponseStatus(200);
        $json = json_decode($response->response->getContent(), true);
        $this->assertNotEmpty($json['confirmation_code']);

        $row = DB::table('facebook_deletion_requests')->where('external_id', $asid)->first();
        $this->assertNotNull($row);
        $this->assertSame('not_found', $row->status);
        $this->assertNull($row->user_id);
    }

    public function testTamperedSignatureReturns400(): void
    {
        $sr = $this->buildSignedRequest('218471001');
        [, $payload] = explode('.', $sr, 2);
        $tampered = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA.' . $payload;

        $response = $this->post(self::CallbackUri, ['signed_request' => $tampered]);

        $this->assertResponseStatus(400);
    }

    public function testStatusPageForRealConfirmationCodeReturns200(): void
    {
        $asid = '218471002';
        $sr = $this->buildSignedRequest($asid);
        $response = $this->post(self::CallbackUri, ['signed_request' => $sr]);
        $json = json_decode($response->response->getContent(), true);
        $confirmation_code = $json['confirmation_code'];

        $status_response = $this->get(self::CallbackUri . '/status/' . $confirmation_code);

        $this->assertResponseStatus(200);
        $status_response->see($confirmation_code);
    }

    public function testArraySignedRequestReturns400InsteadOf500(): void
    {
        $this->post(self::CallbackUri, ['signed_request' => ['a', 'b']]);

        $this->assertResponseStatus(400);
    }

    public function testNonStringAlgorithmInUnsignedPayloadReturns400InsteadOf500(): void
    {
        $payload = $this->base64UrlEncode(json_encode(['algorithm' => ['HMAC-SHA256'], 'user_id' => '218471']));

        $this->post(self::CallbackUri, ['signed_request' => 'AAAA.' . $payload]);

        $this->assertResponseStatus(400);
    }

    public function testMissingAppSecretReturns500AndProcessesNothing(): void
    {
        $asid = '218471004';
        $sr = $this->buildSignedRequest($asid);
        Config::set('services.facebook.client_secret', null);

        $response = $this->post(self::CallbackUri, ['signed_request' => $sr]);

        $this->assertResponseStatus(500);
        $json = json_decode($response->response->getContent(), true);
        $this->assertSame('server_error', $json['error']['code']);
        $this->assertSame(0, DB::table('facebook_deletion_requests')->where('external_id', $asid)->count());
    }

    public function testStatusPageForUnknownCodeReturns404(): void
    {
        $this->get(self::CallbackUri . '/status/does-not-exist');

        $this->assertResponseStatus(404);
    }

    /**
     * Reads the columns through Laravel's own connection, not through Doctrine:
     * a user the service changed in memory but never committed must not pass.
     */
    private function assertUnlinked(User $user): void
    {
        $row = DB::table('users')->where('id', $user->getId())->first(['external_id', 'external_provider', 'external_pic']);
        $this->assertNull($row->external_id);
        $this->assertNull($row->external_provider);
        $this->assertNull($row->external_pic);
    }

    public function testTwoAccountsWithTheSameFacebookIdAreBothUnlinked(): void
    {
        // social login finds accounts by email only, so a Facebook user whose
        // email changed (here or on Facebook) gets a second account with the
        // same app-scoped id
        $asid = '218471005';
        $first = $this->linkSeededUserToFacebook($asid);
        $second = $this->linkSeededUserToFacebook($asid, '2');

        $this->post(self::CallbackUri, ['signed_request' => $this->buildSignedRequest($asid)]);

        $this->assertResponseStatus(200);
        $this->assertUnlinked($first);
        $this->assertUnlinked($second);

        $rows = DB::table('facebook_deletion_requests')->where('external_id', $asid)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('completed', $rows[0]->status);
        $this->assertContains($rows[0]->user_id, [$first->getId(), $second->getId()]);
    }

    public function testRepeatUnlinksAnAccountLinkedAgainAfterTheFirstRequest(): void
    {
        $asid = '218471006';
        $sr = $this->buildSignedRequest($asid);
        $this->linkSeededUserToFacebook($asid);
        $first = $this->post(self::CallbackUri, ['signed_request' => $sr]);
        $first_json = json_decode($first->response->getContent(), true);

        $relinked = $this->linkSeededUserToFacebook($asid, '2');
        $second = $this->post(self::CallbackUri, ['signed_request' => $sr]);
        $second_json = json_decode($second->response->getContent(), true);

        $this->assertResponseStatus(200);
        $this->assertSame($first_json['confirmation_code'], $second_json['confirmation_code']);
        $this->assertUnlinked($relinked);
        $this->assertSame(1, DB::table('facebook_deletion_requests')->where('external_id', $asid)->count());
    }

    public function testRepeatAfterNotFoundUnlinksAndMarksTheRequestCompleted(): void
    {
        $asid = '218471007';
        $sr = $this->buildSignedRequest($asid);
        $this->post(self::CallbackUri, ['signed_request' => $sr]);
        $this->assertSame('not_found', DB::table('facebook_deletion_requests')->where('external_id', $asid)->first()->status);

        $user = $this->linkSeededUserToFacebook($asid);
        $this->post(self::CallbackUri, ['signed_request' => $sr]);

        $this->assertResponseStatus(200);
        $this->assertUnlinked($user);
        $row = DB::table('facebook_deletion_requests')->where('external_id', $asid)->first();
        $this->assertSame('completed', $row->status);
        $this->assertSame($user->getId(), $row->user_id);
    }

    public function testUnlinkPublishesTheUserUpdateToTheMessageBroker(): void
    {
        Config::set('queue.enable_message_broker', true);
        $asid = '218471008';
        $user = $this->linkSeededUserToFacebook($asid);

        $this->post(self::CallbackUri, ['signed_request' => $this->buildSignedRequest($asid)]);

        $this->assertResponseStatus(200);
        Queue::assertPushed(PublishUserUpdated::class, function (PublishUserUpdated $job) use ($user) {
            return $job->user_id === $user->getId() && $job->connection === 'message_broker';
        });
    }

    public function testFailedPublishIsLoggedAsAnErrorWithTheUserAndTheCallbackStillSucceeds(): void
    {
        Config::set('queue.enable_message_broker', true);
        $asid = '218471010';
        $user = $this->linkSeededUserToFacebook($asid);
        // the broker refuses the message before it is enqueued
        Bus::shouldReceive('dispatch')->andReturnUsing(function ($job) {
            if ($job instanceof PublishUserUpdated) {
                throw new \RuntimeException('broker unavailable');
            }
            return null;
        });
        $log = Log::spy();

        $this->post(self::CallbackUri, ['signed_request' => $this->buildSignedRequest($asid)]);

        // the unlink is committed, so the request is answered; the lost update
        // has to be visible in the logs to be published again by hand
        $this->assertResponseStatus(200);
        $this->assertUnlinked($user);
        $log->shouldHaveReceived('error', function (string $message) use ($user) {
            return str_contains($message, sprintf('user %s', $user->getId()))
                && str_contains($message, 'broker unavailable');
        });
    }

    public function testNotFoundPublishesNothing(): void
    {
        Config::set('queue.enable_message_broker', true);

        $this->post(self::CallbackUri, ['signed_request' => $this->buildSignedRequest('no-such-user-888888')]);

        $this->assertResponseStatus(200);
        Queue::assertNotPushed(PublishUserUpdated::class);
    }

    public function testStatusPageSaysWhatWasRemovedAndWhatWasKept(): void
    {
        $asid = '218471009';
        $this->linkSeededUserToFacebook($asid);
        $response = $this->post(self::CallbackUri, ['signed_request' => $this->buildSignedRequest($asid)]);
        $code = json_decode($response->response->getContent(), true)['confirmation_code'];

        $page = $this->get(self::CallbackUri . '/status/' . $code);

        $this->assertResponseStatus(200);
        $page->see('profile picture we received from Facebook have been removed');
        $page->see('Your account itself was not deleted');
    }

    public function testStatusPageForNotFoundSaysThereWasNothingToRemove(): void
    {
        $response = $this->post(self::CallbackUri, ['signed_request' => $this->buildSignedRequest('no-such-user-777777')]);
        $code = json_decode($response->response->getContent(), true)['confirmation_code'];

        $page = $this->get(self::CallbackUri . '/status/' . $code);

        $this->assertResponseStatus(200);
        $page->see('No account linked to this Facebook identifier was found');
    }

    public function testDuplicateSubmissionIsIdempotent(): void
    {
        $asid = '218471003';
        $user = $this->linkSeededUserToFacebook($asid);
        $sr = $this->buildSignedRequest($asid);

        $first = $this->post(self::CallbackUri, ['signed_request' => $sr]);
        $first_json = json_decode($first->response->getContent(), true);

        $second = $this->post(self::CallbackUri, ['signed_request' => $sr]);
        $second_json = json_decode($second->response->getContent(), true);

        $this->assertResponseStatus(200);
        $this->assertSame($first_json['confirmation_code'], $second_json['confirmation_code']);

        $rows = DB::table('facebook_deletion_requests')->where('external_id', $asid)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('completed', $rows[0]->status);
        $this->assertSame($user->getId(), $rows[0]->user_id);

        $this->assertUnlinked($user);
    }
}
