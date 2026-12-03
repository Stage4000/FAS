<?php
declare(strict_types=1);

use FAS\Showcase\ShowcasePrivateStorage;
use FAS\Showcase\ShowcaseRewardCode;
use FAS\Showcase\ShowcaseRewardOutbox;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$command = $argv[1] ?? '';
$outboxPath = $argv[2] ?? '';
$validCommand = match ($command) {
    'init', 'check' => count($argv) === 3,
    'send' => count($argv) === 4 && $argv[3] === '--deliver',
    default => false,
};
if (!$validCommand) {
    fwrite(STDERR, "Usage: showcase-reward-mail.php init|check PRIVATE_DB or send PRIVATE_DB --deliver\n");
    exit(1);
}

require_once __DIR__ . '/../src/showcase/ShowcasePrivateStorage.php';
require_once __DIR__ . '/../src/showcase/ShowcaseRewardCode.php';
require_once __DIR__ . '/../src/showcase/ShowcaseRewardOutbox.php';

$validEmail = static fn(string $email): bool =>
    preg_match('/[\x00-\x1f\x7f]/', $email) === 0 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;

try {
    $db = ShowcasePrivateStorage::openRewardOutboxDatabase($outboxPath, [dirname(__DIR__)], $command === 'init');
    if ($command === 'init') {
        ShowcaseRewardOutbox::initialize($db);
        echo "{\"outbox_initialized\":true}\n";
        exit;
    }

    $outbox = new ShowcaseRewardOutbox($db);
    $from = (string)getenv('FAS_SHOWCASE_MAIL_FROM');
    $replyTo = (string)getenv('FAS_SHOWCASE_MAIL_REPLY_TO');
    $senderReady = $validEmail($from) && $validEmail($replyTo);
    if ($command === 'check') {
        echo json_encode(['outbox_ready' => true, 'sender_configured' => $senderReady], JSON_THROW_ON_ERROR) . "\n";
        exit;
    }
    if (!$senderReady) {
        fwrite(STDERR, "Configure valid FAS_SHOWCASE_MAIL_FROM and FAS_SHOWCASE_MAIL_REPLY_TO addresses before delivery.\n");
        exit(1);
    }

    $result = $outbox->sendBatch(static function (
        string $id, string $kind, string $email, array $payload
    ) use ($from, $replyTo, $validEmail): bool {
        $expires = $payload['expires_at_utc'] ?? null;
        if (!$validEmail($email) || !preg_match('/\A[0-9a-f]{64}\z/D', $id)
            || !is_string($expires) || !preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/D', $expires)) {
            throw new UnexpectedValueException('Invalid Showcase outbox record.');
        }
        if ($kind === 'verification') {
            $proof = $payload['proof'] ?? null;
            if (!is_string($proof) || !preg_match('/\A[0-9a-f]{40}\z/D', $proof)) {
                throw new UnexpectedValueException('Invalid Showcase verification payload.');
            }
            $subject = 'Verify your email for the Flip and Strip Customer Showcase';
            $body = "Open https://flipandstrip.com/showcase.php?verify=1 and enter the email address you used for the Showcase.\n\n"
                . "Your verification code: {$proof}\n\n"
                . "The code expires {$expires} UTC. If you did not request this email, you can ignore it.";
        } elseif ($kind === 'reward') {
            $code = $payload['code'] ?? null;
            if (!is_string($code) || !ShowcaseRewardCode::matches($code)) {
                throw new UnexpectedValueException('Invalid Showcase reward payload.');
            }
            $subject = 'Your Flip and Strip Customer Showcase reward';
            $body = "Thanks for sharing your photo with the Customer Showcase.\n\n"
                . "Apply this code at checkout for 5% off regular-price merchandise: {$code}\n\n"
                . "The code is valid for one order, cannot be combined with another coupon, and expires {$expires} UTC.";
        } else {
            throw new UnexpectedValueException('Unknown Showcase message type.');
        }

        $headers = [
            'From: Flip and Strip <' . $from . '>',
            'Reply-To: ' . $replyTo,
            'Message-ID: <showcase-' . $id . '@flipandstrip.com>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ];
        return mail($email, $subject, $body, implode("\r\n", $headers));
    });
    echo json_encode($result, JSON_THROW_ON_ERROR) . "\n";
    exit(($result['failed'] ?? 0) > 0 || ($result['uncertain'] ?? 0) > 0 ? 1 : 0);
} catch (Throwable) {
    fwrite(STDERR, "Showcase reward mail could not run. Check the private outbox path, permissions, and queue schema.\n");
    exit(1);
}
