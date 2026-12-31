<?php namespace App\Services\Auth;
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
use App\Events\UserPasswordResetSuccessful;
use App\Jobs\PublishUserCreated;
use App\Jobs\PublishUserUpdated;
use App\libs\Auth\Factories\UserFactory;
use App\libs\Auth\Factories\UserRegistrationRequestFactory;
use App\libs\Auth\Models\SpamEstimatorFeed;
use App\libs\Auth\Models\UserRegistrationRequest;
use App\libs\Auth\Repositories\IGroupRepository;
use App\libs\Auth\Repositories\ISpamEstimatorFeedRepository;
use App\libs\Auth\Repositories\IUserPasswordResetRequestRepository;
use App\libs\Auth\Repositories\IUserRegistrationRequestRepository;
use App\Mail\UserEmailVerificationRequest;
use App\Mail\UserEmailVerificationSuccess;
use App\Mail\UserPasswordResetRequestMail;
use App\Mail\WelcomeNewUserEmail;
use App\Services\AbstractService;
use Auth\Exceptions\UserPasswordResetRequestVoidException;
use Auth\Repositories\IUserRepository;
use Auth\User;
use Auth\UserPasswordResetRequest;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use models\exceptions\EntityNotFoundException;
use models\exceptions\ValidationException;
use Models\OAuth2\OAuth2OTP;
use models\utils\RandomGenerator;
use OAuth2\Repositories\IClientRepository;
use libs\utils\ITransactionService;

/**
 * Class UserService
 * @package App\Services\Auth
 */
final class UserService extends AbstractService implements IUserService
{
    /**
     * @var IUserRepository
     */
    private $user_repository;

    /**
     * @var IGroupRepository
     */
    private $group_repository;

    /**
     * @var IUserPasswordResetRequestRepository
     */
    private $request_reset_password_repository;

    /**
     * @var IUserRegistrationRequestRepository
     */
    private $user_registration_request_repository;

    /**
     * @var IClientRepository
     */
    private $client_repository;

    /**
     * @var ISpamEstimatorFeedRepository
     */
    private $spam_estimator_feed_repository;

    /**
     * @var IUserIdentifierGeneratorService
     */
    private $identifier_service;

    /**
     * UserService constructor.
     * @param IUserRepository $user_repository
     * @param IGroupRepository $group_repository
     * @param IUserPasswordResetRequestRepository $request_reset_password_repository
     * @param IUserRegistrationRequestRepository $user_registration_request_repository
     * @param IClientRepository $client_repository
     * @param ISpamEstimatorFeedRepository $spam_estimator_feed_repository
     * @param IUserIdentifierGeneratorService $identifier_service
     * @param ITransactionService $tx_service
     */
    public function __construct
    (
        IUserRepository $user_repository,
        IGroupRepository $group_repository,
        IUserPasswordResetRequestRepository $request_reset_password_repository,
        IUserRegistrationRequestRepository $user_registration_request_repository,
        IClientRepository $client_repository,
        ISpamEstimatorFeedRepository $spam_estimator_feed_repository,
        IUserIdentifierGeneratorService $identifier_service,
        ITransactionService $tx_service
    )
    {
        parent::__construct($tx_service);
        $this->user_repository = $user_repository;
        $this->group_repository = $group_repository;
        $this->request_reset_password_repository = $request_reset_password_repository;
        $this->user_registration_request_repository = $user_registration_request_repository;
        $this->spam_estimator_feed_repository = $spam_estimator_feed_repository;
        $this->client_repository = $client_repository;
        $this->identifier_service = $identifier_service;
    }

    /**
     * @param array $payload
     * @param OAuth2OTP|null $otp
     * @throws ValidationException
     * @return User
     */
    public function registerUser(array $payload, ?OAuth2OTP $otp = null):User
    {
        return $this->tx_service->transaction(function () use ($payload, $otp) {

            // the factory and the user read the signed in user from the guard, which keeps the instance
            // of the entity manager a retry discards
            $current_user = Auth::user();
            if ($current_user instanceof User)
                Auth::setUser($this->loadUser($current_user));

            $email = trim($payload['email']);

            // The payload is the raw sign-up form (password, confirmation, captcha and CSRF
            // tokens): log field names only, never values. Field names are client-controlled, so
            // they are JSON-encoded to escape control characters. They stay in the message: with
            // inline line breaks allowed (Laravel's default), Monolog turns an escaped newline in
            // a JSON-encoded context back into a real one.
            Log::debug
            (
                sprintf
                (
                    "UserService::registerUser email %s fields %s",
                    json_encode($email),
                    json_encode(array_keys($payload))
                )
            );
            $former_user = $this->user_repository->getByEmailOrName($email);

            if (!is_null($former_user))
                throw new ValidationException
                (
                    sprintf
                    (
                        "Email %s belongs to another user.",
                        $email
                    )
                );



            $user = UserFactory::build($payload);
            $default_groups = $this->group_repository->getDefaultOnes();
            if (count($default_groups) > 0) {
                foreach ($default_groups as $group) {
                    Log::debug
                    (
                        sprintf
                        (
                            "UserService::registerUser assigning user %s to default groups %s",
                            $user->getEmail(),
                            $group->getSlug()
                        )
                    );
                    $user->addToGroup($group);
                }
            }

            $this->identifier_service->generateIdentifier($user);

            if(!is_null($otp))
                $user->setCreatedByOtp($otp);

            $this->user_repository->add($user);

            $formerRequest = $this->user_registration_request_repository->getByEmail($email);

            if (!is_null($formerRequest)) {
                if (!$formerRequest->isRedeem()) {
                    $formerRequest->redeem();
                    if(!is_null($otp)) {

                        Log::debug
                        (
                            sprintf("UserService::registerUser user %s has been created from OTP %s", $user->getEmail(), $otp->getId())
                        );
                        // first name
                        $first_name = $formerRequest->getFirstName();
                        if(!empty($first_name))
                            $user->setFirstName($first_name);

                        // last name
                        $last_name = $formerRequest->getLastName();
                        if(!empty($last_name))
                            $user->setLastName($last_name);

                        // company
                        $company = $formerRequest->getCompany();
                        if(!empty($company))
                            $user->setCompany($company);

                        Log::debug
                        (
                            sprintf
                            (
                                "UserService::registerUser user %s has been updated from former reg request data fname %s lname %s company %s",
                                $user->getEmail(),
                                $first_name,
                                $last_name,
                                $company
                            )
                        );
                    }
                }
            }

            return $user;
        });
    }

    /**
     * @param string $token
     * @return User
     * @throws EntityNotFoundException
     * @throws ValidationException|\Exception
     */
    public function verifyEmail(string $token): User
    {
        return $this->tx_service->transaction(function () use ($token) {
            $user = $this->user_repository->getByVerificationEmailToken($token);

            if (is_null($user)) {
                Log::warning("UserService::verifyEmail no user found for token");
                throw new EntityNotFoundException();
            }

            if (!$user->isActive()) {
                Log::warning(sprintf("UserService::verifyEmail user with id %s is not active", $user->getId()));
                throw new EntityNotFoundException();
            }

            $user->verifyEmail();

            $this->tx_service->afterCommit(function () use ($user) {
                try {
                    if (Config::get("queue.enable_message_broker", false) == true)
                        PublishUserUpdated::dispatch($user)->onConnection('message_broker');
                } catch (\Exception $ex) {
                    Log::warning($ex);
                }
            });

            return $user;
        });
    }

    /**
     * @param array $payload
     * @return User
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function resendVerificationEmail(array $payload): User
    {
        return $this->tx_service->transaction(function () use ($payload) {
            $email = trim($payload['email']);
            $user = $this->user_repository->getByEmailOrName($email);
            if (is_null($user))
                throw new EntityNotFoundException();
            return $this->sendVerificationEmail($user);
        });
    }

    /**
     * @param User $user
     * @return string
     */
    private function generateVerificationLink(User $user): string
    {

        return $this->tx_service->transaction(function () use ($user) {

            $user = $this->loadUser($user);

            //generate unique token
            do {
                $token = $user->generateEmailVerificationToken();
                $former_user = $this->user_repository->getByVerificationEmailToken($token);
                if (is_null($former_user)) break;
            } while (true);

            return URL::route("verification_verify", ["token" => $token]);
        });
    }

    /**
     * @param User $user
     * @return void
     */
    public function sendWelcomeEmail(User $user): void
    {
        if(Config::get("mail.send_welcome_email")) {
            $this->tx_service->transaction(function () use ($user) {

                $user = $this->loadUser($user);
                $reset_password_link = null;

                if (!$user->hasPasswordSet()) {
                    $request = $this->generatePasswordResetRequest($user->getEmail());
                    $reset_password_link = $request->getResetLink();
                }

                $this->queueMailAfterCommit(new WelcomeNewUserEmail($user, $reset_password_link));
            });
        }
    }

    /**
     * @param User $user
     * @return User
     * @throws \Exception
     */
    public function sendVerificationEmail(User $user): User
    {
        return $this->tx_service->transaction(function () use ($user) {

            $user = $this->loadUser($user);
            $verification_link = $this->generateVerificationLink($user);

            $this->queueMailAfterCommit(new UserEmailVerificationRequest($user, $verification_link));

            return $user;
        });
    }

    /**
     * @param string $email
     * @return UserPasswordResetRequest
     * @throws \Exception
     */
    public function generatePasswordResetRequest(string $email): UserPasswordResetRequest
    {
        return $this->tx_service->transaction(function () use ($email) {

            $user = $this->user_repository->getByEmailOrName(trim($email));
            if (is_null($user) || !$user->isEmailVerified())
                throw new EntityNotFoundException("User not found.");

            $request = new UserPasswordResetRequest();
            $request->setOwner($user);

            do {
                $token = $request->generateToken();
                $former_request = $this->request_reset_password_repository->getByToken($token);
                if (is_null($former_request)) break;
            } while (1);

            $user->addPasswordResetRequest($request);

            $reset_link = URL::route("password.reset", ["token" => $token]);

            $request->setResetLink($reset_link);

            return $request;
        });
    }

    /**
     * @param array $payload
     * @return UserPasswordResetRequest
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function requestPasswordReset(array $payload): UserPasswordResetRequest
    {
        $request = $this->generatePasswordResetRequest(trim($payload['email']));

        return $this->tx_service->transaction(function () use ($payload) {

            $user = $this->user_repository->getByEmailOrName(trim($payload['email']));
            if (is_null($user) || !$user->isEmailVerified())
                throw new EntityNotFoundException("User not found.");

            $request = $this->generatePasswordResetRequest($user->getEmail());

            $this->queueMailAfterCommit(new UserPasswordResetRequestMail($user, $request->getResetLink()));

            return $request;
        });
    }

    /**
     * @param string $token
     * @param string $new_password
     * @return User
     * @throws EntityNotFoundException
     * @throws ValidationException
     */
    public function resetPassword(string $token, string $new_password): User
    {
        return $this->tx_service->transaction(function () use ($token, $new_password) {
            $request = $this->request_reset_password_repository->getByToken($token);

            if (is_null($request))
                throw new EntityNotFoundException("Request not found.");

            if (!$request->isValid())
                throw new UserPasswordResetRequestVoidException("Request is void.");

            if ($request->isRedeem()) {
                throw new ValidationException("Request is already redeem.");
            }

            $user = $request->getOwner();
            $user->setPassword($new_password);
            $request->redeem();
            // its listener queues the notification mail and the grants revocation
            $user_id = $user->getId();
            $this->tx_service->afterCommit(fn() => Event::dispatch(new UserPasswordResetSuccessful($user_id)));
            return $user;
        });
    }

    /**
     * @param string $client_id
     * @param array $payload
     * @return UserRegistrationRequest
     * @throws ValidationException
     * @throws EntityNotFoundException
     */
    public function createRegistrationRequest(string $client_id, array $payload): UserRegistrationRequest
    {
        return $this->tx_service->transaction(function () use ($client_id, $payload) {

            $client = $this->client_repository->getClientById($client_id);
            if (is_null($client))
                throw new EntityNotFoundException("Client not found.");

            $email = $payload['email'];
            $former_user = $this->user_repository->getByEmailOrName($email);

            if (!is_null($former_user))
                throw new ValidationException(sprintf("There is another user already with email %s.", $email));

            $formerRequest = $this->user_registration_request_repository->getByEmail($email);
            if (!is_null($formerRequest)) {
                if (!$formerRequest->isRedeem()) {
                    return UserRegistrationRequestFactory::populate($formerRequest, $payload);
                }
                $this->user_registration_request_repository->delete($formerRequest);
            }

            $request = UserRegistrationRequestFactory::build($payload);
            $generator = new RandomGenerator();

            do {

                $hash = md5(
                    $request->getEmail() .
                    $request->getFirstName() .
                    $request->getLastName() .
                    $request->getCompany().
                    $generator->randomToken());

                $former_registration_request = $this->user_registration_request_repository->getByHash($hash);
                $request->setHash($hash);
                if (is_null($former_registration_request)) break;

            } while (1);

            $request->setClient($client);
            $this->user_registration_request_repository->add($request);
            return $request;
        });
    }

    /**
     * @param int $id
     * @param array $payload
     * @return UserRegistrationRequest
     * @throws \Exception
     */
    public function updateRegistrationRequest(int $id, array $payload):UserRegistrationRequest{
        return $this->tx_service->transaction(function () use ($id, $payload) {

            $formerRequest = $this->user_registration_request_repository->getById($id);
            if (is_null($formerRequest) || !$formerRequest instanceof UserRegistrationRequest) {
                 throw new EntityNotFoundException(sprintf("User Registration Request %s not found.", $id));
            }

            if ($formerRequest->isRedeem()) {
                throw new ValidationException(sprintf("User Registration Request %s is already redeemed.", $id));
            }

            return UserRegistrationRequestFactory::populate($formerRequest, $payload);
        });
    }

    /**
     * @param string $token
     * @param string $new_password
     * @param array $payload
     * @return UserRegistrationRequest
     * @throws \Exception
     */
    public function setPassword(string $token, string $new_password, array $payload = []): UserRegistrationRequest
    {

        return $this->tx_service->transaction(function () use ($token, $new_password, $payload) {

            $request = $this->user_registration_request_repository->getByHash($token);

            if (is_null($request)) {
                Log::warning(sprintf("UserService::setPassword registration request %s not found.", $token));
                throw new EntityNotFoundException("Request not found.");
            }

            if ($request->isRedeem()) {
                Log::warning(sprintf("UserService::setPassword registration request %s already redeem.", $token));
                throw new ValidationException("Request is already redeem.");
            }

            $email = $request->getEmail();

            $former_user = $this->user_repository->getByEmailOrName($email);
            if (!is_null($former_user))
                throw new ValidationException(sprintf("User %s already exists!.", $email));

            $user = UserFactory::build([
                'first_name' => isset($payload['first_name']) && !empty($payload['first_name']) ? trim($payload['first_name']): $request->getFirstName(),
                'last_name' =>  isset($payload['last_name']) &&  !empty($payload['last_name']) ? trim($payload['last_name']) : $request->getLastName(),
                'company' => isset($payload['company']) && !empty($payload['company']) ? trim($payload['company']) : $request->getCompany(),
                'country_iso_code' => isset($payload['country_iso_code']) && !empty($payload['country_iso_code']) ? trim($payload['country_iso_code']) : '',
                'email' => $email,
                'password' => $new_password,
                'email_verified' => true,
            ]);

            $this->identifier_service->generateIdentifier($user);
            $request->setOwner($user);
            $request->redeem();
            $this->user_repository->add($user);
            Event::dispatch(new UserPasswordResetSuccessful($user->getId()));
            return $request;
        });
    }

    /**
     * @inheritDoc
     */
    public function recalculateUserSpamType(User $user): void
    {
        $this->tx_service->transaction(function () use ($user) {
            $this->spam_estimator_feed_repository->deleteByEmail($user->getEmail());
            switch ($user->getSpamType()) {
                case User::SpamTypeSpam:
                    $feed = SpamEstimatorFeed::buildFromUser($user, User::SpamTypeSpam);
                    $this->spam_estimator_feed_repository->add($feed);
                    break;
                case User::SpamTypeHam:
                    $feed = SpamEstimatorFeed::buildFromUser($user, User::SpamTypeHam);
                    $this->spam_estimator_feed_repository->add($feed);
                    break;
            }
        });
    }

    /**
     * @param int $user_id
     * @return User|null
     * @throws \Exception
     */
    public function sendSuccessfulVerificationEmail(int $user_id): ?User
    {
        return $this->tx_service->transaction(function() use($user_id){

            $user = $this->user_repository->getById($user_id);
            if(!$user instanceof User) return null;

            $reset_password_link = null;

            if(!$user->hasPasswordSet()){
                $service = App::make(IUserService::class);
                $request = $service->generatePasswordResetRequest($user->getEmail());
                $reset_password_link = $request->getResetLink();
            }

            $this->queueMailAfterCommit(new UserEmailVerificationSuccess($user, $reset_password_link));

            $this->sendWelcomeEmail($user);

            return $user;
        });
    }

    /**
     * @param int $user_id
     * @return User|null
     * @throws \Exception
     */
    public function initializeUser(int $user_id): ?User
    {
        return $this->tx_service->transaction(function() use($user_id) {
            Log::debug(sprintf("UserService::initializeUser %s", $user_id));
            $user = $this->user_repository->getById($user_id);
            if(!$user instanceof User) return null;

            if(!$user->isEmailVerified()) {
                Log::debug(sprintf("UserService::initializeUser %s email not verified", $user_id));

                $this->sendVerificationEmail($user);
                $this->publishUserCreatedAfterCommit($user);

                return $user;
            }

            // email is already verified

            $this->sendWelcomeEmail($user);
            $this->publishUserCreatedAfterCommit($user);

            return $user;
        });
    }

    /**
     * The entity the current EntityManager manages for a user received from the caller. A transaction
     * that is retried runs on a new EntityManager, which does not know the caller's instance.
     * @param User $user
     * @return User
     * @throws EntityNotFoundException
     */
    private function loadUser(User $user): User
    {
        $managed = $this->user_repository->getById($user->getId());
        if (!$managed instanceof User)
            throw new EntityNotFoundException("User not found.");
        return $managed;
    }

    /**
     * Queued once the data the mail refers to is committed, and only once if the transaction is retried.
     * @param Mailable $mail
     */
    private function queueMailAfterCommit(Mailable $mail): void
    {
        $this->tx_service->afterCommit(fn() => Mail::queue($mail));
    }

    /**
     * @param User $user
     */
    private function publishUserCreatedAfterCommit(User $user): void
    {
        $this->tx_service->afterCommit(function () use ($user) {
            try {
                if (Config::get("queue.enable_message_broker", false) == true)
                    PublishUserCreated::dispatch($user)->onConnection('message_broker');
            } catch (\Exception $ex) {
                Log::warning($ex);
            }
        });
    }
}