<?php
/**
 * Child process used by tests/AuthServiceValidateCredentialsIntegrationTest.php to submit wrong passwords for
 * one user from REAL concurrent connections (the PHPUnit process itself is single-threaded).
 *
 * Usage: php FailedLoginAttemptWorker.php <username>
 *
 * Prints one JSON line: {"error":"<class of what the caller got, or null>","lock_mails":<lock mails queued>}.
 */
use App\Mail\UserLockedEmail;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Utils\Services\UtilsServiceCatalog;

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

Mail::fake();
Queue::fake();
// the lock mail is only sent when a support address is configured
Config::set('mail.support_email', 'support@test.com');

$error = null;
try {
    $app[UtilsServiceCatalog::AuthenticationService]->validateCredentials($argv[1], 'wrong-password');
} catch (\Throwable $ex) {
    $error = get_class($ex);
}

echo json_encode(['error' => $error, 'lock_mails' => Mail::queued(UserLockedEmail::class)->count()]), PHP_EOL;
