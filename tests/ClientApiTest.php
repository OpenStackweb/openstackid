<?php namespace Tests;
/**
* Copyright 2015 OpenStack Foundation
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
use OAuth2\Models\IClient;
use Auth\User;
use Models\OAuth2\Client;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Config;
use LaravelDoctrine\ORM\Facades\EntityManager;
use App\ModelSerializers\SerializerRegistry;
use Services\OAuth2\ClientService;
use Utils\Services\ILockManagerService;
use Utils\Services\UtilsServiceCatalog;
use App\libs\Auth\Factories\UserFactory;
use Illuminate\Support\Facades\DB;
/**
 * Class ClientApiTest
 */
class ClientApiTest extends BrowserKitTestCase {

    private $current_realm;

    private $current_host;

    public function createApplication()
    {
        $app = parent::createApplication();
        // lets a test set the global OAuth2.RefreshToken.Lifetime through $_ENV
        $app->singleton(UtilsServiceCatalog::ServerConfigurationService, StubServerConfigurationService::class);
        return $app;
    }

    protected function prepareForTests():void
    {
        parent::prepareForTests();
        $this->withoutMiddleware();
        $this->current_realm = Config::get('app.url');
        $parts               = parse_url($this->current_realm);
        $this->current_host  = $parts['host'];

        $user = EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']);

        $this->be($user);
        Session::start();
    }

    protected function tearDown(): void
    {
        unset($_ENV['refresh.token.lifetime']);
        unset($_ENV['access.token.lifetime']);
        parent::tearDown();
    }

    public function testGetById(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_test_app']);

        $response = $this->action("GET", "Api\\ClientApiController@get",
            $parameters = array('id' => $client->id),
            [],
            [],
            []);

        $content         = $response->getContent();
        $response_client = json_decode($content);

        $this->assertResponseStatus(200);
        $this->assertTrue($response_client->id === $client->id);
    }

    public function testGetByPage(){

        $response = $this->action("GET", "Api\\ClientApiController@getAll",
            $parameters = array('page' => 1,'per_page'=>10),
            [],
            [],
            []);

        $content         = $response->getContent();
        $this->assertResponseStatus(200);
        $list            = json_decode($content);
        $this->assertTrue(isset($list->total) && intval($list->total)>0);
    }

    public function testCreate(){

        $user = EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']);

        $data = array(
            'user_id'            => $user->id,
            'app_name'           => 'test_app',
            'app_description'    => 'test app',
            'website'            => 'http://www.test.com',
            'application_type'   => IClient::ApplicationType_Native
        );

        $response = $this->action("POST", "Api\\ClientApiController@create",
            $data,
            [],
            [],
            []);

        $content       = $response->getContent();
        $json_response = json_decode($content);

        $this->assertResponseStatus(201);
        $this->assertTrue(isset($json_response->client_id) && !empty($json_response->client_id));
    }

    private function putRefreshTokenLifetime(Client $client, $value)
    {
        return $this->action("PUT", "Api\\ClientApiController@update",
            [
                'id'                     => $client->id,
                'application_type'       => $client->getApplicationType(),
                'refresh_token_lifetime' => $value,
            ],
            [],
            [],
            []);
    }

    /**
     * Reads the value the way the console edit page does: the admin (private) client serializer,
     * over a refreshed entity.
     */
    private function getRefreshTokenLifetimeFromAdminSerializer(Client $client)
    {
        // refresh (not clear): clear() would detach the authenticated user and break the next PUT
        $fresh = EntityManager::getRepository(Client::class)->find($client->id);
        EntityManager::refresh($fresh);
        $values = SerializerRegistry::getInstance()
            ->getSerializer($fresh, SerializerRegistry::SerializerType_Private)
            ->serialize();
        $this->assertArrayHasKey('refresh_token_lifetime', $values);
        return $values['refresh_token_lifetime'];
    }

    public function testRefreshTokenLifetimeIsWritableAndReadableThroughAdminApi(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

        // unset by default => inherit global
        $this->assertNull($this->getRefreshTokenLifetimeFromAdminSerializer($client));

        $this->putRefreshTokenLifetime($client, 3600);
        $this->assertResponseStatus(201);
        $this->assertSame(3600, $this->getRefreshTokenLifetimeFromAdminSerializer($client));

        // 0 is a real value (never expires), distinct from unset
        $this->putRefreshTokenLifetime($client, 0);
        $this->assertResponseStatus(201);
        $this->assertSame(0, $this->getRefreshTokenLifetimeFromAdminSerializer($client));

        // an empty value clears the override (inherit global). The test harness form-encodes the
        // request, which drops null; JSON null (what the console UI sends) is covered in ClientFactoryTest.
        $this->putRefreshTokenLifetime($client, '');
        $this->assertResponseStatus(201);
        $this->assertNull($this->getRefreshTokenLifetimeFromAdminSerializer($client));
    }

    public function testUpdateResponseEchoesRefreshTokenLifetime(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

        foreach ([3600, 0] as $value) {
            $response = $this->putRefreshTokenLifetime($client, $value);
            $this->assertResponseStatus(201);
            $json = json_decode($response->getContent(), true);
            $this->assertArrayHasKey('refresh_token_lifetime', $json);
            $this->assertSame($value, $json['refresh_token_lifetime']);
        }

        // the explicit unset is echoed as null (inherit the global lifetime), not omitted
        $response = $this->putRefreshTokenLifetime($client, '');
        $this->assertResponseStatus(201);
        $json = json_decode($response->getContent(), true);
        $this->assertArrayHasKey('refresh_token_lifetime', $json);
        $this->assertNull($json['refresh_token_lifetime']);
    }

    public function testCreateResponseEchoesRefreshTokenLifetime(){

        $response = $this->action("POST", "Api\\ClientApiController@create",
            [
                'app_name'               => 'refresh_lifetime_echo_app',
                'app_description'        => 'refresh lifetime echo app',
                'application_type'       => IClient::ApplicationType_Native,
                'refresh_token_lifetime' => 7200,
            ],
            [],
            [],
            []);

        $this->assertResponseStatus(201);
        $json = json_decode($response->getContent(), true);
        $this->assertArrayHasKey('refresh_token_lifetime', $json);
        $this->assertSame(7200, $json['refresh_token_lifetime']);
    }

    public function testGetByIdKeepsThePublicSerializer(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

        $response = $this->action("GET", "Api\\ClientApiController@get",
            ['id' => $client->id],
            [],
            [],
            []);

        $this->assertResponseStatus(200);
        $json = json_decode($response->getContent(), true);
        $this->assertArrayNotHasKey('refresh_token_lifetime', $json);
        $this->assertArrayHasKey('client_id', $json);
    }

    public function testCreateRejectsNonNumericRefreshTokenLifetime(){

        $response = $this->action("POST", "Api\\ClientApiController@create",
            [
                'app_name'               => 'refresh_lifetime_invalid_app',
                'app_description'        => 'refresh lifetime invalid app',
                'application_type'       => IClient::ApplicationType_Native,
                'refresh_token_lifetime' => 'abc',
            ],
            [],
            [],
            []);

        $this->assertResponseStatus(412);
        $this->assertNull(
            EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'refresh_lifetime_invalid_app'])
        );
    }

    public function testRefreshTokenLifetimeRejectsValueAboveSigned32BitMax(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

        $this->putRefreshTokenLifetime($client, 2147483648);
        $this->assertResponseStatus(412);

        $this->putRefreshTokenLifetime($client, 2147483647);
        $this->assertResponseStatus(201);
        $this->assertSame(2147483647, $this->getRefreshTokenLifetimeFromAdminSerializer($client));
    }

    public function testRefreshTokenLifetimeRejectsNegativeValue(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

        $this->putRefreshTokenLifetime($client, -1);
        $this->assertResponseStatus(412);
    }

    private function accessTokenLifetime(): int
    {
        return intval(app(\Utils\Services\UtilsServiceCatalog::ServerConfigurationService)->getConfigValue('OAuth2.AccessToken.Lifetime'));
    }

    public function testRefreshTokenLifetimeRejectsFiniteValueShorterThanAccessTokenLifetime(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $access_token_lifetime = $this->accessTokenLifetime();
        $this->assertGreaterThan(1, $access_token_lifetime);

        $this->putRefreshTokenLifetime($client, $access_token_lifetime);
        $this->assertResponseStatus(201);

        // the existing override is kept when the new one is rejected
        foreach ([1, $access_token_lifetime - 1] as $too_short) {
            $this->putRefreshTokenLifetime($client, $too_short);
            $this->assertResponseStatus(412);
            // read straight from the DB: a rejected request closes the entity manager
            $this->assertSame(
                $access_token_lifetime,
                intval(\Illuminate\Support\Facades\DB::table('oauth2_client')->where('id', $client->id)->value('refresh_token_lifetime'))
            );
        }
    }

    public function testRefreshTokenLifetimeRejectsFiniteValueWhenAccessTokenNeverExpires(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $client_id = $client->id;
        // an access token that never expires would outlive any finite refresh token and then fail introspection
        $_ENV['access.token.lifetime'] = 0;

        foreach ([2, 86400] as $finite) {
            $this->putRefreshTokenLifetime($client, $finite);
            $this->assertResponseStatus(412);
            $this->assertNull(
                \Illuminate\Support\Facades\DB::table('oauth2_client')->where('id', $client_id)->value('refresh_token_lifetime')
            );
        }
    }

    public function testRefreshTokenLifetimeAcceptsZeroAndNullWhenAccessTokenNeverExpires(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $_ENV['access.token.lifetime'] = 0;

        // 0 (never expires) and null (inherit the global) stay allowed
        foreach ([0, null] as $value) {
            $this->putRefreshTokenLifetime($client, $value);
            $this->assertResponseStatus(201);
        }
    }

    public function testCreateRejectsFiniteRefreshTokenLifetimeWhenAccessTokenNeverExpires(){

        $_ENV['access.token.lifetime'] = 0;

        $this->action("POST", "Api\\ClientApiController@create",
            [
                'app_name'               => 'refresh_lifetime_never_expiring_access_app',
                'app_description'        => 'refresh lifetime never expiring access app',
                'application_type'       => IClient::ApplicationType_Native,
                'refresh_token_lifetime' => 2,
            ],
            [],
            [],
            []);

        $this->assertResponseStatus(412);
        $this->assertNull(
            EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'refresh_lifetime_never_expiring_access_app'])
        );
    }

    /**
     * A rejected update must not leave traces: validating the lifetime reads the server configuration, which
     * flushes the UnitOfWork. If the managed client was already populated, that flush stores the rejected
     * state in the second level cache (and queues an audit entry for a change that never happened).
     */
    public function testRejectedRefreshTokenLifetimeUpdateLeavesNoRejectedStateInTheSecondLevelCache(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $client_id = $client->id;
        $old_description = $client->getApplicationDescription();
        $this->assertGreaterThan(1, $this->accessTokenLifetime());

        $this->action("PUT", "Api\\ClientApiController@update",
            [
                'id'                     => $client_id,
                'application_type'       => $client->getApplicationType(),
                'app_description'        => 'rejected description',
                'refresh_token_lifetime' => 1,
            ],
            [],
            [],
            []);
        $this->assertResponseStatus(412);

        $this->assertSame(
            $old_description,
            \Illuminate\Support\Facades\DB::table('oauth2_client')->where('id', $client_id)->value('app_description')
        );

        // what a later process would read: a fresh entity manager, served from the second level cache when it holds the client
        EntityManager::clear();
        $fresh = EntityManager::find(Client::class, $client_id);
        $this->assertSame($old_description, $fresh->getApplicationDescription());
        $this->assertNull($fresh->getRefreshTokenLifetime());
    }

    public function testRefreshTokenLifetimeAcceptsZeroNullAndValuesFromAccessTokenLifetime(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $access_token_lifetime = $this->accessTokenLifetime();

        foreach ([0, $access_token_lifetime, $access_token_lifetime + 1, ''] as $value) {
            $this->putRefreshTokenLifetime($client, $value);
            $this->assertResponseStatus(201);
        }
        $this->assertNull($this->getRefreshTokenLifetimeFromAdminSerializer($client));
    }

    public function testCreateRejectsFiniteRefreshTokenLifetimeShorterThanAccessTokenLifetime(){

        $this->action("POST", "Api\\ClientApiController@create",
            [
                'app_name'               => 'refresh_lifetime_too_short_app',
                'app_description'        => 'refresh lifetime too short app',
                'application_type'       => IClient::ApplicationType_Native,
                'refresh_token_lifetime' => 1,
            ],
            [],
            [],
            []);

        $this->assertResponseStatus(412);
        $this->assertNull(
            EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'refresh_lifetime_too_short_app'])
        );
    }

    /**
     * Signs in a user that belongs to no group (not a server admin).
     */
    private function beNonAdminUser(): User
    {
        $user = UserFactory::build([
            'first_name'     => 'Plain',
            'last_name'      => 'User',
            'email'          => 'plain.user@tipit.net',
            'password'       => '1Qaz2wsx!9',
            'gender'         => 'male',
            'country'        => 'AR',
            'language'       => 'ESP',
            'active'         => true,
            'email_verified' => true,
        ]);
        EntityManager::persist($user);
        EntityManager::flush();
        $this->assertFalse($user->isOpenIdServerAdmin());
        $this->be($user);
        return $user;
    }

    private function storedRefreshTokenLifetime(Client $client): ?int
    {
        $value = DB::table('oauth2_client')->where('id', $client->id)->value('refresh_token_lifetime');
        return is_null($value) ? null : intval($value);
    }

    public function testRefreshTokenLifetimeNonAdminIsCappedAtFiniteGlobalLifetime(){

        $_ENV['refresh.token.lifetime'] = 86400;
        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $this->beNonAdminUser();

        // 0 (never expires) and anything above the global lifetime would opt out of the policy
        foreach ([0, 86401] as $above_policy) {
            $this->putRefreshTokenLifetime($client, $above_policy);
            $this->assertResponseStatus(412);
            $this->assertNull($this->storedRefreshTokenLifetime($client));
        }
    }

    public function testRefreshTokenLifetimeNonAdminCanChooseWithinPolicyAndClearIt(){

        $_ENV['refresh.token.lifetime'] = 86400;
        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $this->beNonAdminUser();

        foreach ([3600, 86400] as $within_policy) {
            $this->putRefreshTokenLifetime($client, $within_policy);
            $this->assertResponseStatus(201);
            $this->assertSame($within_policy, $this->storedRefreshTokenLifetime($client));
        }
        $this->putRefreshTokenLifetime($client, '');
        $this->assertResponseStatus(201);
        $this->assertNull($this->storedRefreshTokenLifetime($client));
    }

    public function testRefreshTokenLifetimeServerAdminCanExceedFiniteGlobalLifetime(){

        $_ENV['refresh.token.lifetime'] = 86400;
        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

        foreach ([0, 172800] as $above_policy) {
            $this->putRefreshTokenLifetime($client, $above_policy);
            $this->assertResponseStatus(201);
            $this->assertSame($above_policy, $this->storedRefreshTokenLifetime($client));
        }
    }

    public function testRefreshTokenLifetimeNonAdminIsNotCappedWhenGlobalIsInfinite(){

        $_ENV['refresh.token.lifetime'] = 0;
        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $this->beNonAdminUser();

        foreach ([0, 172800] as $value) {
            $this->putRefreshTokenLifetime($client, $value);
            $this->assertResponseStatus(201);
            $this->assertSame($value, $this->storedRefreshTokenLifetime($client));
        }
    }

    public function testCreateAppliesTheRefreshTokenLifetimePolicyToNonAdmins(){

        $_ENV['refresh.token.lifetime'] = 86400;
        $this->beNonAdminUser();

        $this->action("POST", "Api\\ClientApiController@create",
            [
                'app_name'               => 'refresh_lifetime_policy_app',
                'app_description'        => 'refresh lifetime policy app',
                'application_type'       => IClient::ApplicationType_Native,
                'refresh_token_lifetime' => 0,
            ],
            [],
            [],
            []);

        $this->assertResponseStatus(412);
        $this->assertNull(
            EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'refresh_lifetime_policy_app'])
        );
    }

    public function testResendingTheStoredRefreshTokenLifetimeDoesNotBlockAnUnrelatedEdit(){

        // the console sends the current value on every save: a value that is outside the rules for the
        // editing user (set by an admin, or stored before the rules existed) must not block other edits
        $_ENV['refresh.token.lifetime'] = 86400;
        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $this->beNonAdminUser();
        foreach ([0, 1] as $stored) {
            // through the entity (not a raw query) so the entity manager holds the stored value too
            $client->setRefreshTokenLifetime($stored);
            EntityManager::persist($client);
            EntityManager::flush();
            $this->action("PUT", "Api\\ClientApiController@update",
                [
                    'id'                     => $client->id,
                    'application_type'       => $client->getApplicationType(),
                    'app_description'        => 'edited with the stored lifetime resent ' . $stored,
                    'refresh_token_lifetime' => $stored,
                ],
                [],
                [],
                []);
            $this->assertResponseStatus(201);
            $this->assertSame($stored, $this->storedRefreshTokenLifetime($client));
        }
    }

    public function testUpdateWithoutRefreshTokenLifetimeKeepsAnOlderShortValueAndDoesNotFail(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        // value stored before the rule existed
        $client->setRefreshTokenLifetime(1);
        EntityManager::persist($client);
        EntityManager::flush();

        $this->action("PUT", "Api\\ClientApiController@update",
            [
                'id'               => $client->id,
                'application_type' => $client->getApplicationType(),
                'app_description'  => 'edited without touching the refresh token lifetime',
            ],
            [],
            [],
            []);
        $this->assertResponseStatus(201);
        $this->assertSame(1, $this->getRefreshTokenLifetimeFromAdminSerializer($client));
    }

    public function testUpdateNativeClientAcceptsCustomSchemePostLogoutUrisAndAllowedOrigins(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

        $data = array(
            'id'                        => $client->id,
            'application_type'          => IClient::ApplicationType_Native,
            'post_logout_redirect_uris' => 'myapp://callback/logout',
            'allowed_origins'           => 'https://web.example.com,myapp://callback',
        );

        $response = $this->action("PUT", "Api\\ClientApiController@update",
            $data,
            [],
            [],
            []);

        $this->assertResponseStatus(201);

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $this->assertTrue(str_contains(implode(',', $client->getPostLogoutUris()), 'myapp://callback/logout'));
        $this->assertTrue(str_contains($client->getRawClientAllowedOrigins(), 'myapp://callback'));
        $this->assertTrue(str_contains($client->getRawClientAllowedOrigins(), 'https://web.example.com'));
    }

    public function testUpdateNativeClientRejectsFtpSchemeOnPostLogoutUris(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

        $data = array(
            'id'                        => $client->id,
            'application_type'          => IClient::ApplicationType_Native,
            'post_logout_redirect_uris' => 'ftp://foo/bar',
        );

        $response = $this->action("PUT", "Api\\ClientApiController@update",
            $data,
            [],
            [],
            []);

        $this->assertResponseStatus(412);
    }

    public function testUpdateNativeClientRejectsDangerousAndHttpSchemes(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

        foreach (['javascript://x%0aalert(1)', 'data://text/html', 'intent://scan/#Intent;end', 'http://insecure.example.com/cb'] as $bad_uri) {
            $data = array(
                'id'                        => $client->id,
                'application_type'          => IClient::ApplicationType_Native,
                'post_logout_redirect_uris' => $bad_uri,
            );

            $response = $this->action("PUT", "Api\\ClientApiController@update",
                $data,
                [],
                [],
                []);

            $this->assertResponseStatus(412);
        }
    }

    public function testUpdateNativeClientRejectsCustomSchemeAlreadyRegisteredByAnotherClient(){

        $client1 = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $client2 = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app2']);

        $response = $this->action("PUT", "Api\\ClientApiController@update",
            array(
                'id'                        => $client1->id,
                'application_type'          => IClient::ApplicationType_Native,
                'post_logout_redirect_uris' => 'sharedscheme://callback/logout',
            ),
            [],
            [],
            []);
        $this->assertResponseStatus(201);

        $response = $this->action("PUT", "Api\\ClientApiController@update",
            array(
                'id'               => $client2->id,
                'application_type' => IClient::ApplicationType_Native,
                'allowed_origins'  => 'sharedscheme://other',
            ),
            [],
            [],
            []);
        $this->assertResponseStatus(412);
    }

    public function testUpdateNativeClientAllowsSchemeThatIsSubstringOfAnotherClientsScheme(){

        // oauth2_native_app is seeded with redirect_uris = androipapp://oidc_endpoint_callback (TestSeeder).
        // 'roipapp' is a literal substring of 'androipapp', but a DIFFERENT scheme - registering it on another
        // client must not be rejected as a collision (a plain '%scheme://%' LIKE would false-positive here).
        $client2 = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app2']);

        $response = $this->action("PUT", "Api\\ClientApiController@update",
            array(
                'id'               => $client2->id,
                'application_type' => IClient::ApplicationType_Native,
                'allowed_origins'  => 'roipapp://cb',
            ),
            [],
            [],
            []);

        $this->assertResponseStatus(201);
    }

    public function testUpdateNativeClientRejectsDangerousSchemeOnRedirectUris(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

        foreach (['javascript://x%0aalert(1)', 'intent://scan/#Intent;end'] as $bad_uri) {
            $data = array(
                'id'                => $client->id,
                'application_type'  => IClient::ApplicationType_Native,
                'redirect_uris'     => $bad_uri,
            );

            $response = $this->action("PUT", "Api\\ClientApiController@update",
                $data,
                [],
                [],
                []);

            $this->assertResponseStatus(412);
        }
    }

    public function testUpdateNativeClientRejectsDangerousAndHttpSchemesOnAllowedOrigins(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

        foreach (['javascript://x%0aalert(1)', 'intent://scan/#Intent;end', 'itms-services://x/?action=download-manifest', 'http://insecure.example.com'] as $bad_uri) {
            $data = array(
                'id'                => $client->id,
                'application_type'  => IClient::ApplicationType_Native,
                'allowed_origins'   => $bad_uri,
            );

            $response = $this->action("PUT", "Api\\ClientApiController@update",
                $data,
                [],
                [],
                []);

            $this->assertResponseStatus(412);
        }
    }

    public function testCreateNativeClientRejectsDangerousSchemeOnPostLogout(){

        $user = EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']);

        $data = array(
            'user_id'                   => $user->id,
            'app_name'                  => 'native_dangerous_scheme_app',
            'app_description'           => 'native app with dangerous scheme',
            'application_type'          => IClient::ApplicationType_Native,
            'post_logout_redirect_uris' => 'javascript://x%0aalert(1)',
        );

        $response = $this->action("POST", "Api\\ClientApiController@create",
            $data,
            [],
            [],
            []);

        $this->assertResponseStatus(412);
    }

    public function testCreateNativeClientRejectsDangerousSchemeOnRedirectUris(){

        // CodeRabbit PR #147 finding: create() validated allowed_origins/post_logout_redirect_uris for
        // dangerous schemes but never redirect_uris - a create payload could register javascript:// etc.
        // there and it would only ever be caught later by the runtime isUriAllowed() gate, not at write time.
        $user = EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']);

        $data = array(
            'user_id'          => $user->id,
            'app_name'         => 'native_dangerous_redirect_uri_app',
            'app_description'  => 'native app with dangerous scheme on redirect_uris',
            'application_type' => IClient::ApplicationType_Native,
            'redirect_uris'    => 'javascript://x%0aalert(1)',
        );

        $response = $this->action("POST", "Api\\ClientApiController@create",
            $data,
            [],
            [],
            []);

        $this->assertResponseStatus(412);
    }

    public function testCreateNativeClientRejectsRedirectUriSchemeAlreadyRegisteredByAnotherClient(){

        // CodeRabbit PR #147 finding, cross-client uniqueness half: create() never checked redirect_uris
        // scheme collisions either (only update() did, via a separate now-removed inline loop).
        $existing = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $response = $this->action("PUT", "Api\\ClientApiController@update",
            array(
                'id'               => $existing->id,
                'application_type' => IClient::ApplicationType_Native,
                'redirect_uris'    => 'createuniqueness://callback',
            ),
            [],
            [],
            []);
        $this->assertResponseStatus(201);

        $user = EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']);
        $response = $this->action("POST", "Api\\ClientApiController@create",
            array(
                'user_id'          => $user->id,
                'app_name'         => 'native_duplicate_redirect_scheme_app',
                'app_description'  => 'native app registering an already-claimed redirect_uris scheme',
                'application_type' => IClient::ApplicationType_Native,
                'redirect_uris'    => 'createuniqueness://other',
            ),
            [],
            [],
            []);

        $this->assertResponseStatus(412);
    }

    public function testUpdateJsClientRejectsCustomSchemeOnPostLogoutUrisAndAllowedOrigins(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_test_app_public_2']);

        $data = array(
            'id'                        => $client->id,
            'application_type'          => IClient::ApplicationType_JS_Client,
            'post_logout_redirect_uris' => 'myapp://callback/logout',
        );

        $response = $this->action("PUT", "Api\\ClientApiController@update",
            $data,
            [],
            [],
            []);

        $this->assertResponseStatus(412);

        $data = array(
            'id'               => $client->id,
            'application_type' => IClient::ApplicationType_JS_Client,
            'allowed_origins'  => 'myapp://callback',
        );

        $response = $this->action("PUT", "Api\\ClientApiController@update",
            $data,
            [],
            [],
            []);

        $this->assertResponseStatus(412);
    }

    public function testCreateNativeClientRejectsCustomSchemeWithLeadingSpaceInList(){

        // Regression: hasCustomSchemeRegisteredOnAnotherClientThan() anchors matches to "starts the
        // field" or "immediately follows a comma" with no tolerance for whitespace, and (before this
        // fix) create() applied zero request-level validation to redirect_uris/allowed_origins/
        // post_logout_redirect_uris (absent from getCreatePayloadValidationRules()), so a list with a
        // space after the comma reached storage verbatim - silently defeating the cross-client scheme
        // uniqueness check for that entry. Now that create() validates these fields with the same
        // custom_url_set rule update() already used, the malformed list is rejected outright before it
        // can ever reach storage.
        $user = EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']);

        $response = $this->action("POST", "Api\\ClientApiController@create",
            array(
                'user_id'                   => $user->id,
                'app_name'                  => 'native_wspacebypass_app',
                'app_description'           => 'native app sending a list with a space after the comma',
                'application_type'          => IClient::ApplicationType_Native,
                'post_logout_redirect_uris' => 'https://web.example.com/logout, wspacebypass://callback/logout',
            ),
            [],
            [],
            []);

        $this->assertResponseStatus(412);
    }

    public function testCreateNativeClientRejectsArrayValueForRedirectUrisCleanly(){

        // Regression: getCreatePayloadValidationRules() does not declare redirect_uris/allowed_origins/
        // post_logout_redirect_uris at all, so create() applies zero request-level validation to them -
        // any value, of any PHP type, reaches ClientService::create() untouched. There,
        // assertNativeCustomSchemesAllowed() calls explode(',', $payload[$field]); explode() requires a
        // string and throws a TypeError (not an Exception) on an array, which escapes every catch block in
        // APICRUDController::create() and surfaces as a generic 500 instead of the intended 412.
        $user = EntityManager::getRepository(User::class)->findOneBy(['identifier' => 'sebastian.marcet']);

        $response = $this->action("POST", "Api\\ClientApiController@create",
            array(
                'user_id'           => $user->id,
                'app_name'          => 'native_array_redirect_uri_app',
                'app_description'   => 'native app sending a non-string redirect_uris value',
                'application_type'  => IClient::ApplicationType_Native,
                'redirect_uris'     => ['myapp://callback', 'otherapp://callback'],
            ),
            [],
            [],
            []);

        $this->assertResponseStatus(412);
    }

    public function testUpdateNativeClientRejectsSchemeAlreadyRegisteredInLegacySpaceSeparatedList(){

        // Legacy rows: before the create()-validation hardening in this branch, POST create persisted
        // URI lists verbatim (zero request-level validation), so a stored value can still contain
        // ", scheme://" (comma + single space - the JSON/forms list artifact). The anchored uniqueness
        // LIKE must tolerate exactly that artifact, or a second client can silently claim a scheme a
        // legacy row already holds - defeating the OS-level interception protection for those rows.
        // Simulate the legacy row via a direct entity write, bypassing service validation just like
        // the pre-hardening create() did.
        $client1 = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);
        $client1->setPostLogoutRedirectUris('https://web.example.com/logout, legacyspaced://cb');
        EntityManager::persist($client1);
        EntityManager::flush();

        $client2 = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app2']);

        $response = $this->action("PUT", "Api\\ClientApiController@update",
            array(
                'id'               => $client2->id,
                'application_type' => IClient::ApplicationType_Native,
                'redirect_uris'    => 'legacyspaced://other',
            ),
            [],
            [],
            []);

        $this->assertResponseStatus(412);
    }

    public function testUpdateNativeClientRejectsCustomSchemeRegistrationWhenAnotherIsInProgress(){

        // Closes the TOCTOU race in hasCustomSchemeRegisteredOnAnotherClientThan(): without a lock,
        // two concurrent create()/update() calls can both pass the "is this scheme already registered"
        // uniqueness check before either transaction commits, letting two different clients claim the
        // same custom scheme. create()/update() now serialize behind a single Redis-backed lock
        // (ILockManagerService). Simulate contention directly by pre-acquiring that same lock.
        $lock_manager = App::make(ILockManagerService::class);
        $lock_manager->acquireLock(ClientService::NATIVE_CUSTOM_SCHEME_REGISTRATION_LOCK, 5);

        try {
            $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

            $response = $this->action("PUT", "Api\\ClientApiController@update",
                array(
                    'id'                => $client->id,
                    'application_type'  => IClient::ApplicationType_Native,
                    'redirect_uris'     => 'lockcontention://callback',
                ),
                [],
                [],
                []);

            $this->assertResponseStatus(412);
        } finally {
            $lock_manager->releaseLock(ClientService::NATIVE_CUSTOM_SCHEME_REGISTRATION_LOCK);
        }
    }

    public function testUpdateNativeClientNotTouchingUriFieldsIgnoresLockContention(){

        // The TOCTOU lock only protects hasCustomSchemeRegisteredOnAnotherClientThan(), which only runs
        // when the payload touches redirect_uris/allowed_origins/post_logout_redirect_uris. A Native
        // client update that doesn't touch any of those (e.g. renaming app_name) must not contend with
        // an unrelated tenant's in-progress scheme registration - unlike the sibling test above, this
        // must succeed even while the lock is held.
        $lock_manager = App::make(ILockManagerService::class);
        $lock_manager->acquireLock(ClientService::NATIVE_CUSTOM_SCHEME_REGISTRATION_LOCK, 5);

        try {
            $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

            $response = $this->action("PUT", "Api\\ClientApiController@update",
                array(
                    'id'                => $client->id,
                    'application_type'  => IClient::ApplicationType_Native,
                    'app_description'   => 'updated description while another registration is in progress',
                ),
                [],
                [],
                []);

            $this->assertResponseStatus(201);
        } finally {
            $lock_manager->releaseLock(ClientService::NATIVE_CUSTOM_SCHEME_REGISTRATION_LOCK);
        }
    }

    public function testUpdateNativeClientRejectsOpaqueUriThatRuntimeCanNeverMatch(){

        // "com.example.app:oauth2redirect" (opaque - no authority AND no rooted path, the one-character
        // typo of the RFC 8252 SS7.1 form) used to pass every write-time check (scheme present, not
        // deny-listed, invisible to the ":/"-anchored uniqueness LIKE) and get stored - but
        // URLUtils::canonicalizeForMatch() returns null for it, so every runtime gate rejects it
        // forever: a silently dead registration. Write-time now applies the SAME canonicalizable rule
        // as the runtime matcher, turning the dead registration into a clean 412.
        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

        $response = $this->action("PUT", "Api\\ClientApiController@update",
            array(
                'id'               => $client->id,
                'application_type' => IClient::ApplicationType_Native,
                'redirect_uris'    => 'com.example.app:oauth2redirect',
            ),
            [],
            [],
            []);

        $this->assertResponseStatus(412);
    }

    public function testUpdateNativeClientRejectsSchemeAlreadyRegisteredInAuthorityLessForm(){

        // RFC 8252 SS7.1 authority-less registrations (com.example.app:/oauth2redirect) store the scheme
        // followed by ":/" instead of "://". The cross-client scheme-uniqueness LIKE must see that shape
        // too: the OS-level interception risk is about the SCHEME, regardless of which URI form either
        // client registered it in - so claiming "authlessscheme" via the authority-less form must block
        // another client from claiming it via the authority form (and vice versa).
        $client1 = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app']);

        $response = $this->action("PUT", "Api\\ClientApiController@update",
            array(
                'id'               => $client1->id,
                'application_type' => IClient::ApplicationType_Native,
                'redirect_uris'    => 'authlessscheme:/callback',
            ),
            [],
            [],
            []);
        $this->assertResponseStatus(201);

        $client2 = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_native_app2']);

        $response = $this->action("PUT", "Api\\ClientApiController@update",
            array(
                'id'               => $client2->id,
                'application_type' => IClient::ApplicationType_Native,
                'redirect_uris'    => 'authlessscheme://other',
            ),
            [],
            [],
            []);
        $this->assertResponseStatus(412);
    }

    public function testUpdateIgnoresCredentialsAndOwner(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_test_app']);
        $id         = $client->id;
        $client_id  = $client->getClientId();
        $secret     = $client->getClientSecret();
        $expires_at = $client->getClientSecretExpiration();
        $owner_id   = $client->getOwner()->getId();

        $this->action("PUT", "Api\\ClientApiController@update",
            [
                'id'                       => $id,
                'app_name'                 => 'oauth2_test_app',
                'application_type'         => $client->getApplicationType(),
                'client_id'                => 'hijacked.client.id',
                'client_secret'            => 'short',
                'client_secret_expires_at' => time() + 31536000,
                'owner'                    => '123',
            ],
            [], [], []);

        $this->assertResponseStatus(201);

        EntityManager::clear();
        $client = EntityManager::getRepository(Client::class)->find($id);
        $this->assertEquals($client_id, $client->getClientId());
        $this->assertEquals($secret, $client->getClientSecret());
        $this->assertEquals($expires_at, $client->getClientSecretExpiration());
        $this->assertEquals($owner_id, $client->getOwner()->getId());
    }

    public function testUpdateCannotUnlockClient(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_test_app']);
        $id = $client->id;

        App::make(ClientService::class)->lockClient($id);
        $this->assertTrue($client->isLocked());

        $this->action("PUT", "Api\\ClientApiController@update",
            [
                'id'               => $id,
                'application_type' => $client->getApplicationType(),
                'locked'           => 0,
            ],
            [], [], []);

        $this->assertResponseStatus(201);

        EntityManager::clear();
        $this->assertTrue(EntityManager::getRepository(Client::class)->find($id)->isLocked());
    }

    public function testUpdateCannotDeactivateClient(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_test_app']);
        $id = $client->id;
        $this->assertTrue($client->isActive());

        $this->action("PUT", "Api\\ClientApiController@update",
            [
                'id'               => $id,
                'application_type' => $client->getApplicationType(),
                'active'           => 0,
            ],
            [], [], []);

        $this->assertResponseStatus(201);

        EntityManager::clear();
        $this->assertTrue(EntityManager::getRepository(Client::class)->find($id)->isActive());
    }

    private function putClientJson(int $id, array $payload): void
    {
        $this->call('PUT', sprintf('/admin/api/v1/clients/%s', $id), [], [], [],
            ['CONTENT_TYPE' => 'application/json'], json_encode($payload));
    }

    public function testUpdateAdminUsersIgnoredForNonOwner(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_test_app']);
        $id       = $client->id;
        $owner_id = $client->getOwner()->getId();

        $others = array_values(array_filter(
            EntityManager::getRepository(User::class)->findAll(),
            fn($u) => $u->getId() !== $owner_id
        ));
        $this->assertGreaterThanOrEqual(2, count($others));
        $delegated = $others[0];
        $target    = $others[1];

        // the owner delegates edition to $delegated
        $this->putClientJson($id, [
            'application_type' => $client->getApplicationType(),
            'admin_users'      => [$delegated->getId()],
        ]);
        $this->assertResponseStatus(201);

        // the delegated admin tries to add another user
        EntityManager::clear();
        $this->be(EntityManager::getRepository(User::class)->find($delegated->getId()));
        $client = EntityManager::getRepository(Client::class)->find($id);

        $this->putClientJson($id, [
            'application_type' => $client->getApplicationType(),
            'admin_users'      => [$delegated->getId(), $target->getId()],
        ]);
        $this->assertResponseStatus(201);

        EntityManager::clear();
        $admin_ids = array_map(
            fn($u) => $u->getId(),
            EntityManager::getRepository(Client::class)->find($id)->getAdminUsers()->toArray()
        );
        $this->assertEquals([$delegated->getId()], $admin_ids);
    }

    public function testRegenerateClientSecretStillRotatesAndDispatchesEvent(){

        $client = EntityManager::getRepository(Client::class)->findOneBy(['app_name' => 'oauth2_test_app']);
        $id        = $client->id;
        $client_id = $client->getClientId();
        $old       = $client->getClientSecret();

        $dispatched = [];
        \Illuminate\Support\Facades\Event::listen('oauth2.client.regenerate.secret', function ($cid) use (&$dispatched) {
            $dispatched[] = $cid;
        });

        $new_client = App::make(ClientService::class)->regenerateClientSecret($id);

        $this->assertNotEquals($old, $new_client->getClientSecret());
        $this->assertEquals(64, strlen($new_client->getClientSecret()));
        $this->assertEquals([$client_id], $dispatched);
    }

}
