<?php
/**
 * Contact Form Submission Handler
 * Handles contact form submissions with Cloudflare Turnstile verification
 */

require_once __DIR__ . '/../includes/security.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    fas_security_guard('contact', false, false);
    fas_security_body(65536);
}

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST'); http_response_code(405);
    echo json_encode(['success'=>false,'message'=>'POST is required.']); exit;
}

// Load configuration
$configFile = __DIR__ . '/../src/config/config.php';
if (!file_exists($configFile)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server configuration error']);
    exit;
}
$config = require $configFile;

// Get POST data
$name = $_POST['name'] ?? '';
$email = $_POST['email'] ?? '';
$subject = $_POST['subject'] ?? '';
$message = $_POST['message'] ?? '';
$turnstileToken = $_POST['cf-turnstile-response'] ?? '';

// Validate required fields
if (!is_string($name) || !is_string($email) || !is_string($subject) || !is_string($message)
    || empty($name) || empty($email) || empty($subject) || empty($message)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'All fields are required']);
    exit;
}

// Validate email format
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid email address']);
    exit;
}

// Sanitize inputs to prevent header injection
$name = str_replace(["\r", "\n"], '', $name);
$email = str_replace(["\r", "\n"], '', $email);
$subject = str_replace(["\r", "\n"], '', $subject);
// Strip control characters from message except tabs (preserve intentional formatting)
$message = preg_replace('/[\r\n\x00-\x08\x0B-\x1F\x7F]/', ' ', $message);

// Verify a fresh token for this exact form before notifying the merchant.
require_once __DIR__ . '/../includes/contact-turnstile.php';
require_once __DIR__ . '/../includes/contact-spam-signals.php';
$contactProtection = fas_contact_turnstile_settings($config);
$contactStatus = fas_contact_turnstile_status($contactProtection, $turnstileToken);
if ($contactStatus !== 200) {
    if (!empty($contactProtection['enabled']) && in_array($contactStatus, [400, 403], true)) {
        fas_contact_spam_record(fas_contact_spam_directory(), $_SERVER, 'verification_rejected');
    }
    http_response_code($contactStatus);
    echo json_encode(['success'=>false,'message'=>$contactStatus === 503
        ? 'Security verification is temporarily unavailable. Please try again or use Direct Support.'
        : 'Please complete the security verification and try again.']);
    exit;
}

// Store submission in database or send email
// Current implementation: Send email notification to site admin

$contactRecipient = fas_contact_recipient();
$siteEmail = $contactRecipient ?? ($config['site']['email'] ?? 'info@flipandstrip.com');
$siteUrl = $config['site']['url'] ?? 'https://flipandstrip.com';
$siteName = str_replace(["\r", "\n"], '', $config['site']['name'] ?? 'Flip and Strip');
$siteHost = parse_url($siteUrl, PHP_URL_HOST) ?: 'flipandstrip.com';
$siteHost = preg_replace('/^www\./', '', strtolower($siteHost));
$mailFrom = str_replace(["\r", "\n"], '', $config['site']['from_email'] ?? ('no-reply@' . $siteHost));
if ($contactRecipient !== null) $mailFrom = 'no-reply@flipandstrip.com';

if (!filter_var($mailFrom, FILTER_VALIDATE_EMAIL)) {
    $mailFrom = 'no-reply@flipandstrip.com';
}

// Simple email sending (if mail() is configured on server)
$to = $siteEmail;
// Use sanitized and encoded subject for proper email handling
// Note: For PHP 8.2+, consider using dedicated email library
$emailSubject = "Contact Form: " . (function_exists('mb_encode_mimeheader') ? mb_encode_mimeheader($subject, 'UTF-8') : $subject);
$emailBody = "Name: $name\n";
$emailBody .= "Email: $email\n";
$emailBody .= "Subject: $subject\n\n";
$emailBody .= "Message:\n$message\n";
// Use a domain-aligned sender; contact form replies go directly to the submitter.
$headers = "From: $siteName <$mailFrom>\r\n";
$headers .= "Reply-To: $email\r\n";
$headers .= "X-Mailer: PHP/" . phpversion();

// Only acknowledge a message after the local mail transport accepts it.
try {
    $mailSent = mail($to, $emailSubject, $emailBody, $headers, "-f$mailFrom");
} catch (Throwable $e) {
    $mailSent = false;
}

if (!empty($contactProtection['enabled'])) {
    fas_contact_spam_record(fas_contact_spam_directory(), $_SERVER, $mailSent ? 'accepted' : 'mail_unavailable');
}

// Log email failures to help diagnose delivery issues
if (!$mailSent) {
    error_log("Contact form: Local mail transport did not accept the notification.");
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Your message could not be sent. Please try again.']);
    exit;
}

// Mail acceptance is not a guarantee of recipient delivery.
echo json_encode([
    'success' => true,
    'message' => 'Thank you for your message! We will get back to you soon.'
]);
