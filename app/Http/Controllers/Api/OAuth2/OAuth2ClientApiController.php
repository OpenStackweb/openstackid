<?php namespace App\Http\Controllers\Api\OAuth2;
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

use App\Http\Controllers\Traits\RequestProcessor;
use App\libs\OAuth2\IClientScopes;
use App\ModelSerializers\SerializerRegistry;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Validator;
use models\exceptions\ValidationException;
use OAuth2\IResourceServerContext;
use OAuth2\OAuth2Protocol;
use OAuth2\Services\IServiceClientRegistrationService;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Utils\Services\ILogService;

/**
 * Class OAuth2ClientApiController
 * Lets an approved service create and revoke the service clients it owns. The calling service is
 * always the client of the access token, never a field of the request.
 * @package App\Http\Controllers\Api\OAuth2
 */
final class OAuth2ClientApiController extends OAuth2ProtectedController
{
    use RequestProcessor;

    public function __construct
    (
        private readonly IServiceClientRegistrationService $registration_service,
        IResourceServerContext $resource_server_context,
        ILogService $log_service
    )
    {
        parent::__construct($resource_server_context, $log_service);
    }

    #[OA\Post(
        path: '/api/v1/clients',
        operationId: 'createServiceClient',
        summary: 'Create a service client',
        description: 'Creates a SERVICE client that authenticates with private_key_jwt using the given public key, with the given scopes, owned by the owner of the calling client. The scopes must be in the list configured for the calling client. Sending a key that the calling client already registered answers 200 with that client and changes nothing. The response never carries a client secret.',
        tags: ['Clients'],
        security: [['OAuth2ClientsSecurity' => [IClientScopes::Write]]],
        x: ['x-required-client-type' => 'SERVICE'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/CreateServiceClientRequest')
        ),
        responses: [
            new OA\Response(
                response: HttpResponse::HTTP_CREATED,
                description: 'Created',
                content: new OA\JsonContent(ref: '#/components/schemas/ServiceClient')
            ),
            new OA\Response(
                response: HttpResponse::HTTP_OK,
                description: 'The calling client already created a client with this key; that client is returned unchanged',
                content: new OA\JsonContent(ref: '#/components/schemas/ServiceClient')
            ),
            new OA\Response(response: HttpResponse::HTTP_BAD_REQUEST, description: 'The content type is not JSON'),
            new OA\Response(response: HttpResponse::HTTP_UNAUTHORIZED, description: 'Unauthorized'),
            new OA\Response(response: HttpResponse::HTTP_FORBIDDEN, description: 'Forbidden - only service accounts holding oauth2-clients/write are allowed'),
            new OA\Response(response: HttpResponse::HTTP_PRECONDITION_FAILED, description: 'Validation failed: missing field, scope not allowed for the calling client, invalid or weak key, key already in use, or app name taken'),
            new OA\Response(response: HttpResponse::HTTP_INTERNAL_SERVER_ERROR, description: 'Server error'),
        ]
    )]
    public function create(): mixed
    {
        return $this->processRequest(function () {
            if (!Request::isJson())
                return $this->error400();

            $payload = Request::json()->all();
            $validation = Validator::make($payload, [
                // freetext, as the console: administrators' pages show the name unescaped
                'app_name'       => 'bail|required|string|freetext|max:255',
                // bail: the key rules expect a string, and a value of another type would reach them
                'public_key_pem' => 'bail|required|string|public_key_pem|public_key_pem_length',
                'alg'            => 'sometimes|string|in:' . implode(',', OAuth2Protocol::$supported_signing_algorithms_rsa),
                // text, as the console: the client editor shows the key id unescaped
                'kid'            => 'bail|sometimes|string|text|max:255',
                'scopes'         => 'required|array|min:1',
                'scopes.*'       => 'required|string',
            ]);
            if ($validation->fails()) {
                $ex = new ValidationException();
                throw $ex->setMessages($validation->messages()->toArray());
            }

            $result = $this->registration_service->register(
                (string)$this->resource_server_context->getCurrentClientId(),
                $payload
            );

            $body = SerializerRegistry::getInstance()
                ->getSerializer($result->getClient(), SerializerRegistry::SerializerType_Service)
                ->serialize();

            return $result->wasCreated() ? $this->created($body) : $this->ok($body);
        });
    }

    #[OA\Delete(
        path: '/api/v1/clients/{client_id}',
        operationId: 'revokeServiceClient',
        summary: 'Revoke a service client',
        description: 'Deletes a client that the calling client created, with its keys, and revokes its tokens. A client id that does not exist answers 404; a client that the calling client did not create answers 412 and is kept.',
        tags: ['Clients'],
        security: [['OAuth2ClientsSecurity' => [IClientScopes::Write]]],
        x: ['x-required-client-type' => 'SERVICE'],
        parameters: [
            new OA\Parameter(
                name: 'client_id',
                description: 'OAuth2 client id returned when the client was created',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string')
            ),
        ],
        responses: [
            new OA\Response(response: HttpResponse::HTTP_NO_CONTENT, description: 'Deleted'),
            new OA\Response(response: HttpResponse::HTTP_UNAUTHORIZED, description: 'Unauthorized'),
            new OA\Response(response: HttpResponse::HTTP_FORBIDDEN, description: 'Forbidden - only service accounts holding oauth2-clients/write are allowed'),
            new OA\Response(response: HttpResponse::HTTP_NOT_FOUND, description: 'No client with that id exists'),
            new OA\Response(response: HttpResponse::HTTP_PRECONDITION_FAILED, description: 'The client exists but was not created by the calling client, or the calling client is inactive or locked; it is kept'),
            new OA\Response(response: HttpResponse::HTTP_INTERNAL_SERVER_ERROR, description: 'Server error'),
        ]
    )]
    public function delete(string $client_id): mixed
    {
        return $this->processRequest(function () use ($client_id) {
            $this->registration_service->revoke(
                (string)$this->resource_server_context->getCurrentClientId(),
                $client_id
            );
            return $this->deleted();
        });
    }
}
