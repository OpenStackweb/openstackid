<?php
namespace App\Http\Controllers\Api\OAuth2;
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

use App\Http\Controllers\GetAllTrait;
use App\Http\Controllers\Traits\RequestProcessor;
use App\Http\Controllers\UserGroupsValidationRulesFactory;
use App\Http\Controllers\UserValidationRulesFactory;
use App\Http\Exceptions\HTTP403ForbiddenException;
use libs\utils\HTMLCleaner;
use App\ModelSerializers\SerializerRegistry;
use Libs\ModelSerializers\SerializerUtils;
use Auth\Exceptions\TwoFactorRateLimitedException;
use Auth\Repositories\IUserRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as LaravelRequest;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Validator;
use models\exceptions\EntityNotFoundException;
use models\exceptions\ValidationException;
use OAuth2\Builders\IdTokenBuilder;
use OAuth2\IResourceServerContext;
use OAuth2\Models\IClient;
use OAuth2\Repositories\IClientRepository;
use OAuth2\ResourceServer\IUserService;
use Utils\Http\HttpContentType;
use Utils\Services\ILogService;
use App\libs\OAuth2\IUserScopes;
use Exception;
use OpenApi\Attributes as OA;
use OpenId\Services\IUserService as IOpenIdUserService;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
/**
 * Class OAuth2UserApiController
 * @package App\Http\Controllers\Api\OAuth2
 */
final class OAuth2UserApiController extends OAuth2ProtectedController
{
    use GetAllTrait;

    use RequestProcessor;

    #[OA\Get(
        path: '/api/v1/users',
        summary: 'Get all users',
        operationId: 'getUsers',
        tags: ['Users'],
        security: [
            [
                'OAuth2UserSecurity' => [
                    IUserScopes::ReadAll,
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(
                name: 'page',
                description: 'Page number',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'per_page',
                description: 'Items per page (5-100)',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'filter',
                description: 'Filter (first_name, last_name, email, primary_email)',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'order',
                description: 'Order',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'expand',
                description: 'Expand relations: groups',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: HttpResponse::HTTP_OK,
                description: 'OK',
                content: new OA\JsonContent(ref: '#/components/schemas/PaginatedUserResponse')
            ),
            new OA\Response(
                response: HttpResponse::HTTP_NOT_FOUND,
                description: 'Not Found'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_PRECONDITION_FAILED,
                description: 'Validation Failed'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_INTERNAL_SERVER_ERROR,
                description: 'Server Error'
            ),
        ]
    )]
    protected function getAllSerializerType(): string
    {
        return SerializerRegistry::SerializerType_Private;
    }

    /**
     * @return array
     */
    protected function getFilterRules(): array
    {
        return [
            'first_name' => ['=@', '=='],
            'last_name' => ['=@', '=='],
            'email' => ['=@', '=='],
            'primary_email' => ['=@', '=='],
        ];
    }

    public function getOrderRules(): array
    {
        return [];
    }

    /**
     * @return array
     */
    protected function getFilterValidatorRules(): array
    {
        return [
            'first_name' => 'sometimes|required|string',
            'last_name' => 'sometimes|required|string',
            'email' => 'sometimes|required|string',
            'primary_email' => 'sometimes|required|string',
        ];
    }

    /**
     * @var IUserService
     */
    private $user_service;

    /**
     * @var IClientRepository
     */
    private $client_repository;

    /**
     * @var IdTokenBuilder
     */
    private $id_token_builder;

    /**
     * @var IOpenIdUserService
     */
    private $openid_user_service;


    /**
     * OAuth2UserApiController constructor.
     * @param IUserRepository $repository
     * @param IUserService $user_service
     * @param IResourceServerContext $resource_server_context
     * @param ILogService $log_service
     * @param IOpenIdUserService $openid_user_service
     * @param IClientRepository $client_repository
     * @param IdTokenBuilder $id_token_builder
     */
    public function __construct
    (
        IUserRepository $repository,
        IUserService $user_service,
        IResourceServerContext $resource_server_context,
        ILogService $log_service,
        IOpenIdUserService $openid_user_service,
        IClientRepository $client_repository,
        IdTokenBuilder $id_token_builder
    ) {
        parent::__construct($resource_server_context, $log_service);
        $this->repository = $repository;
        $this->user_service = $user_service;
        $this->client_repository = $client_repository;
        $this->id_token_builder = $id_token_builder;
        $this->openid_user_service = $openid_user_service;
    }

    /**
     * Gets User Basic Info
     * @return mixed
     */
    #[OA\Get(
        path: '/api/v1/users/me',
        summary: 'Get current user basic info',
        operationId: 'getCurrentUser',
        tags: ['Users'],
        security: [
            ['OAuth2UserSecurity' => [IUserScopes::Profile]],
            ['OAuth2UserSecurity' => [IUserScopes::Email]],
            ['OAuth2UserSecurity' => [IUserScopes::Address]],
        ],
        responses: [
            new OA\Response(
                response: HttpResponse::HTTP_OK,
                description: 'OK',
                content: new OA\JsonContent(ref: '#/components/schemas/User')
            ),
            new OA\Response(
                response: HttpResponse::HTTP_INTERNAL_SERVER_ERROR,
                description: 'Server Error'
            ),
        ]
    )]
    public function me()
    {
        try {
            $data = $this->user_service->getCurrentUserInfo();
            return $this->ok($data);
        } catch (Exception $ex) {
            $this->log_service->error($ex);
            return $this->error500($ex);
        }
    }

    protected function curateUpdatePayload(array $payload): array
    {
        // remove possible fields that an user can not update
        // from this endpoint
        if (isset($payload['groups']))
            unset($payload['groups']);

        if (isset($payload['email_verified']))
            unset($payload['email_verified']);

        if (isset($payload['active']))
            unset($payload['active']);

        // 2FA is managed only from the admin user CRUD (server admin session) or the
        // owner's profile, never by an OAuth2 client acting with the token owner's rights
        if (array_key_exists('two_factor_enabled', $payload))
            unset($payload['two_factor_enabled']);

        return HTMLCleaner::cleanData($payload, [
            'bio',
            'statement_of_interest'
        ]);
    }

    private function _create()
    {
        try {

            if (!Request::isJson())
                return $this->error400();

            $payload = Request::json()->all();
            // Creates a Validator instance and validates the data.
            $validation = Validator::make($payload, UserValidationRulesFactory::build($payload));
            if ($validation->fails()) {
                $ex = new ValidationException();
                throw $ex->setMessages($validation->messages()->toArray());
            }

            $user = $this->openid_user_service->create($payload);

            return $this->created(SerializerRegistry::getInstance()->getSerializer($user, SerializerRegistry::SerializerType_Private)->serialize());
        } catch (ValidationException $ex1) {
            Log::warning($ex1);
            return $this->error412($ex1->getMessages());
        } catch (EntityNotFoundException $ex2) {
            Log::warning($ex2);
            return $this->error404(['message' => $ex2->getMessage()]);
        } catch (Exception $ex) {
            Log::error($ex);
            return $this->error500($ex);
        }
    }

    private function _update($id)
    {
        try {

            if (!Request::isJson())
                return $this->error400();

            $payload = Request::json()->all();
            // Creates a Validator instance and validates the data.
            $validation = Validator::make($payload, UserValidationRulesFactory::build($payload, true, Auth::user()));
            if ($validation->fails()) {
                $ex = new ValidationException();
                throw $ex->setMessages($validation->messages()->toArray());
            }

            $user = $this->openid_user_service->update($id, $this->curateUpdatePayload($payload));

            return $this->updated(SerializerRegistry::getInstance()->getSerializer($user, SerializerRegistry::SerializerType_Private)->serialize());
        } catch (TwoFactorRateLimitedException $ex0) {
            Log::warning($ex0);
            return $this->error429($ex0->getRetryAfterSeconds(), $ex0->getLimit());
        } catch (ValidationException $ex1) {
            Log::warning($ex1);
            return $this->error412($ex1->getMessages());
        } catch (EntityNotFoundException $ex2) {
            Log::warning($ex2);
            return $this->error404(['message' => $ex2->getMessage()]);
        } catch (Exception $ex) {
            Log::error($ex);
            return $this->error500($ex);
        }
    }

    #[OA\Post(
        path: '/api/v1/users',
        summary: 'Create a new user',
        operationId: 'createUser',
        tags: ['Users'],
        security: [
            [
                'OAuth2UserSecurity' => [
                    IUserScopes::Write,
                ]
            ],
        ],
        requestBody: new OA\RequestBody(
            description: 'User data',
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/CreateUserRequest')
        ),
        responses: [
            new OA\Response(
                response: HttpResponse::HTTP_CREATED,
                description: 'Created',
                content: new OA\JsonContent(ref: '#/components/schemas/User')
            ),
            new OA\Response(
                response: HttpResponse::HTTP_BAD_REQUEST,
                description: 'Bad Request'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_NOT_FOUND,
                description: 'Not Found'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_PRECONDITION_FAILED,
                description: 'Validation Failed'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_INTERNAL_SERVER_ERROR,
                description: 'Server Error'
            ),
        ]
    )]
    public function create()
    {
        return $this->_create();
    }

    #[OA\Put(
        path: '/api/v1/users/me',
        summary: 'Update current user',
        operationId: 'updateCurrentUser',
        tags: ['Users'],
        security: [
            [
                'OAuth2UserSecurity' => [
                    IUserScopes::MeWrite,
                ]
            ],
        ],
        requestBody: new OA\RequestBody(
            description: 'User data to update',
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/UpdateUserRequest')
        ),
        responses: [
            new OA\Response(
                response: HttpResponse::HTTP_CREATED,
                description: 'Updated',
                content: new OA\JsonContent(ref: '#/components/schemas/User')
            ),
            new OA\Response(
                response: HttpResponse::HTTP_BAD_REQUEST,
                description: 'Bad Request'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_NOT_FOUND,
                description: 'Not Found'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_PRECONDITION_FAILED,
                description: 'Validation Failed'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_TOO_MANY_REQUESTS,
                description: 'Too many failed current_password confirmations (password_confirm limit); see Retry-After',
                headers: [
                    new OA\Header(
                        header: 'Retry-After',
                        description: 'Seconds until the lockout ends',
                        schema: new OA\Schema(type: 'integer')
                    ),
                    new OA\Header(
                        header: 'X-RateLimit-Limit',
                        description: 'Failed attempts allowed per window',
                        schema: new OA\Schema(type: 'integer')
                    ),
                    new OA\Header(
                        header: 'X-RateLimit-Remaining',
                        description: 'Always 0 when throttled',
                        schema: new OA\Schema(type: 'integer')
                    ),
                ],
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'error_code', type: 'string'),
                        new OA\Property(property: 'error_message', type: 'string'),
                    ]
                )
            ),
            new OA\Response(
                response: HttpResponse::HTTP_INTERNAL_SERVER_ERROR,
                description: 'Server Error'
            ),
        ]
    )]
    public function updateMe()
    {
        return $this->_update($this->resource_server_context->getCurrentUserId());
    }

    #[OA\Put(
        path: '/api/v1/users/{id}',
        summary: 'Update a user by ID',
        operationId: 'updateUser',
        tags: ['Users'],
        security: [
            [
                'OAuth2UserSecurity' => [
                    IUserScopes::Write,
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'User ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            description: 'User data to update',
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/UpdateUserRequest')
        ),
        responses: [
            new OA\Response(
                response: HttpResponse::HTTP_CREATED,
                description: 'Updated',
                content: new OA\JsonContent(ref: '#/components/schemas/User')
            ),
            new OA\Response(
                response: HttpResponse::HTTP_BAD_REQUEST,
                description: 'Bad Request'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_NOT_FOUND,
                description: 'Not Found'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_PRECONDITION_FAILED,
                description: 'Validation Failed'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_TOO_MANY_REQUESTS,
                description: 'Too many failed current_password confirmations (password_confirm limit); see Retry-After',
                headers: [
                    new OA\Header(
                        header: 'Retry-After',
                        description: 'Seconds until the lockout ends',
                        schema: new OA\Schema(type: 'integer')
                    ),
                    new OA\Header(
                        header: 'X-RateLimit-Limit',
                        description: 'Failed attempts allowed per window',
                        schema: new OA\Schema(type: 'integer')
                    ),
                    new OA\Header(
                        header: 'X-RateLimit-Remaining',
                        description: 'Always 0 when throttled',
                        schema: new OA\Schema(type: 'integer')
                    ),
                ],
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(property: 'error_code', type: 'string'),
                        new OA\Property(property: 'error_message', type: 'string'),
                    ]
                )
            ),
            new OA\Response(
                response: HttpResponse::HTTP_INTERNAL_SERVER_ERROR,
                description: 'Server Error'
            ),
        ]
    )]
    public function update($id)
    {
        return $this->_update($id);
    }

    #[OA\Put(
        path: '/api/v1/users/me/pic',
        summary: 'Update current user profile picture',
        operationId: 'updateCurrentUserProfilePicture',
        tags: ['Users'],
        security: [
            [
                'OAuth2UserSecurity' => [
                    IUserScopes::MeWrite,
                ]
            ],
        ],
        requestBody: new OA\RequestBody(
            description: 'Profile picture file',
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(ref: '#/components/schemas/UpdateUserPicRequest')
            )
        ),
        responses: [
            new OA\Response(
                response: HttpResponse::HTTP_CREATED,
                description: 'Updated',
                content: new OA\JsonContent(ref: '#/components/schemas/User')
            ),
            new OA\Response(
                response: HttpResponse::HTTP_FORBIDDEN,
                description: 'Forbidden'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_NOT_FOUND,
                description: 'Not Found'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_PRECONDITION_FAILED,
                description: 'Validation Failed'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_INTERNAL_SERVER_ERROR,
                description: 'Server Error'
            ),
        ]
    )]
    public function updateMyPic(LaravelRequest $request)
    {
        try {
            if (!$this->resource_server_context->getCurrentUserId()) {
                return $this->error403();
            }

            $file = $request->hasFile('file') ? $request->file('file') : null;
            if (is_null($file)) {
                throw new ValidationException('file is not present');
            }
            $user = $this->openid_user_service->updateProfilePhoto($this->resource_server_context->getCurrentUserId(), $file);

            return $this->updated(SerializerRegistry::getInstance()->getSerializer($user, SerializerRegistry::SerializerType_Private)->serialize());
        } catch (ValidationException $ex1) {
            Log::warning($ex1);
            return $this->error412($ex1->getMessages());
        } catch (EntityNotFoundException $ex2) {
            Log::warning($ex2);
            return $this->error404(['message' => $ex2->getMessage()]);
        } catch (Exception $ex) {
            Log::error($ex);
            return $this->error500($ex);
        }
    }

    #[OA\Get(
        path: '/api/v1/users/info',
        summary: 'Get current user info (OpenID Connect UserInfo)',
        operationId: 'getUserInfo',
        tags: ['Users'],
        security: [
            ['OAuth2UserSecurity' => [IUserScopes::Profile]],
            ['OAuth2UserSecurity' => [IUserScopes::Email]],
            ['OAuth2UserSecurity' => [IUserScopes::Address]],
        ],
        responses: [
            new OA\Response(
                response: HttpResponse::HTTP_OK,
                description: 'OK',
                content: new OA\JsonContent(ref: '#/components/schemas/UserInfoResponse')
            ),
            new OA\Response(
                response: HttpResponse::HTTP_INTERNAL_SERVER_ERROR,
                description: 'Server Error'
            ),
        ]
    )]
    #[OA\Post(
        path: '/api/v1/users/info',
        summary: 'Get current user info (OpenID Connect UserInfo)',
        operationId: 'getUserInfoPost',
        tags: ['Users'],
        security: [
            ['OAuth2UserSecurity' => [IUserScopes::Profile]],
            ['OAuth2UserSecurity' => [IUserScopes::Email]],
            ['OAuth2UserSecurity' => [IUserScopes::Address]],
        ],
        responses: [
            new OA\Response(
                response: HttpResponse::HTTP_OK,
                description: 'OK',
                content: new OA\JsonContent(ref: '#/components/schemas/UserInfoResponse')
            ),
            new OA\Response(
                response: HttpResponse::HTTP_INTERNAL_SERVER_ERROR,
                description: 'Server Error'
            ),
        ]
    )]
    public function userInfo()
    {
        try {
            $claims = $this->user_service->getCurrentUserInfoClaims();
            $client_id = $this->resource_server_context->getCurrentClientId();
            $client = $this->client_repository->getClientById($client_id);

            // The UserInfo Claims MUST be returned as the members of a JSON object unless a signed or encrypted response
            // was requested during Client Registration.
            $user_info_response_info = $client->getUserInfoResponseInfo();

            $sig_alg = $user_info_response_info->getSigningAlgorithm();
            $enc_alg = $user_info_response_info->getEncryptionKeyAlgorithm();
            $enc = $user_info_response_info->getEncryptionContentAlgorithm();

            if ($sig_alg || ($enc_alg && $enc)) {
                $jwt = $this->id_token_builder->buildJWT($claims, $user_info_response_info, $client);
                $http_response = Response::make($jwt->toCompactSerialization(), 200);
                $http_response->header('Content-Type', HttpContentType::JWT);
                $http_response->header('Cache-Control', 'no-cache, no-store, max-age=0, must-revalidate');
                $http_response->header('Pragma', 'no-cache');
                return $http_response;
            } else {
                // return plain json
                return $this->ok($claims->toArray());
            }
        } catch (Exception $ex) {
            $this->log_service->error($ex);
            return $this->error500($ex);
        }
    }

    /**
     * @param $id
     * @return \Illuminate\Http\JsonResponse|mixed
     */
    #[OA\Get(
        path: '/api/v1/users/{id}',
        summary: 'Get a user by ID',
        operationId: 'getUserById',
        tags: ['Users'],
        security: [
            [
                'OAuth2UserSecurity' => [
                    IUserScopes::ReadAll,
                ]
            ],
        ],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'User ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'expand',
                description: 'Expand relations: groups',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'fields',
                description: 'Comma-separated list of scalar fields to return, e.g. first_name,last_name,pic,public_profile_allow_chat_with_me',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'relations',
                description: 'Comma-separated list of relations to include (supported: groups)',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: HttpResponse::HTTP_OK,
                description: 'OK',
                content: new OA\JsonContent(ref: '#/components/schemas/User')
            ),
            new OA\Response(
                response: HttpResponse::HTTP_NOT_FOUND,
                description: 'Not Found'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_PRECONDITION_FAILED,
                description: 'Validation Failed'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_INTERNAL_SERVER_ERROR,
                description: 'Server Error'
            ),
        ]
    )]
    public function get($id)
    {
        return $this->processRequest(function () use ($id) {
            $user = $this->repository->getById(intval($id));
            if (is_null($user)) {
                throw new EntityNotFoundException();
            }
            return $this->ok(SerializerRegistry::getInstance()
                ->getSerializer($user, SerializerRegistry::SerializerType_Private)
                ->serialize(
                    SerializerUtils::getExpand(),
                    SerializerUtils::getFields(),
                    SerializerUtils::getRelations()
                ));
        });
    }

    /**
     * @param $id
     * @return \Illuminate\Http\JsonResponse|mixed
     */
    #[OA\Get(
        path: '/api/v2/users/{id}',
        summary: 'Get a user by ID',
        description: 'Retrieves user details by their numeric ID.',
        operationId: 'getUserByIdV2',
        tags: ['Users', 'V2'],
        security: [
            [
                'OAuth2UserSecurity' => [
                    IUserScopes::ReadAll,
                ]
            ],
        ],
        x: [
            'x-required-client-type' => 'SERVICE',
        ],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'User ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
            new OA\Parameter(
                name: 'expand',
                description: 'Expand relations: groups',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'fields',
                description: 'Comma-separated list of scalar fields to return, e.g. first_name,last_name,pic,public_profile_allow_chat_with_me',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
            new OA\Parameter(
                name: 'relations',
                description: 'Comma-separated list of relations to include (supported: groups)',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(
                response: HttpResponse::HTTP_OK,
                description: 'OK',
                content: new OA\JsonContent(ref: '#/components/schemas/User')
            ),
            new OA\Response(
                response: HttpResponse::HTTP_NOT_FOUND,
                description: 'Not Found'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_INTERNAL_SERVER_ERROR,
                description: 'Server Error'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_FORBIDDEN,
                description: 'Forbidden - Only service accounts are allowed'
            ),
        ]
    )]
    public function getV2($id)
    {
        return $this->processRequest(function () use ($id) {
            $user = $this->repository->getById(intval($id));
            if (is_null($user)) {
                throw new EntityNotFoundException();
            }
            return $this->ok(SerializerRegistry::getInstance()
                ->getSerializer($user, SerializerRegistry::SerializerType_Private)
                ->serialize(
                    SerializerUtils::getExpand(),
                    SerializerUtils::getFields(),
                    SerializerUtils::getRelations()
                ));
        });
    }

    /**
     * @param $user_id
     * @return JsonResponse|mixed
     */
    #[OA\Put(
        path: '/api/v1/users/{id}/groups',
        summary: 'Update user group assignments',
        operationId: 'updateUserGroups',
        tags: ['Users'],
        security: [
            [
                'OAuth2UserSecurity' => [
                    IUserScopes::UserGroupWrite,
                ]
            ],
        ],
        x: [
            'x-required-client-type' => 'SERVICE',
        ],
        parameters: [
            new OA\Parameter(
                name: 'id',
                description: 'User ID',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer')
            ),
        ],
        requestBody: new OA\RequestBody(
            description: 'Group IDs to assign',
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/UpdateUserGroupsRequest')
        ),
        responses: [
            new OA\Response(
                response: HttpResponse::HTTP_CREATED,
                description: 'Updated'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_BAD_REQUEST,
                description: 'Bad Request'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_NOT_FOUND,
                description: 'Not Found'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_PRECONDITION_FAILED,
                description: 'Validation Failed'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_INTERNAL_SERVER_ERROR,
                description: 'Server Error'
            ),
            new OA\Response(
                response: HttpResponse::HTTP_FORBIDDEN,
                description: 'Forbidden - Only service accounts are allowed'
            ),
        ]
    )]
    public function updateUserGroups($user_id): mixed
    {
        return $this->processRequest(function () use ($user_id) {
            if (!Request::isJson())
                return $this->error400();

            $payload = Request::json()->all();
            // Creates a Validator instance and validates the data.
            $validation = Validator::make($payload, UserGroupsValidationRulesFactory::build($payload));
            if ($validation->fails()) {
                $ex = new ValidationException();
                throw $ex->setMessages($validation->messages()->toArray());
            }
            $user_groups_payload = [
                "groups" => $payload["groups"],
            ];
            $this->openid_user_service->update(intval($user_id), $user_groups_payload);
            return $this->updated();
        });
    }

}