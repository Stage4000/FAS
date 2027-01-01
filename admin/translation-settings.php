<?php
declare(strict_types=1);
require_once __DIR__.'/auth.php';
require_once __DIR__.'/../src/utils/CSRF.php';
require_once __DIR__.'/../src/translation/TranslationSettings.php';

use FAS\Utils\CSRF;
use FAS\Translation\TranslationSettings;

$auth=new AdminAuth();
$admin=$auth->requireActiveAdmin();
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

function translationAdminHtml($value): string {return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
$error='';
$notice=$_SESSION['translation_settings_notice'] ?? '';
unset($_SESSION['translation_settings_notice']);
$settings=null;
try { $settings=TranslationSettings::read(); }
catch (Throwable $e) { $error='Private translation settings could not be read. Ask your site administrator to check permissions.'; }

if (($_SERVER['REQUEST_METHOD'] ?? '')==='POST') {
    fas_security_body();
    try {
        if (!CSRF::validateToken($_POST['csrf_token'] ?? null)) {
            http_response_code(403);
            throw new InvalidArgumentException('Refresh this page and try again.');
        }
        if ($settings===null) throw new RuntimeException('Private settings unavailable.');
        if (!$auth->allowSettingsChange((int)$admin['id'])) {
            throw new InvalidArgumentException($auth->lastError ?: 'Wait before saving settings again.');
        }
        if (!$auth->verifyCurrentPassword((int)$admin['id'],$_POST['password'] ?? null)) {
            throw new InvalidArgumentException($auth->lastError ?: 'Current password could not be verified.');
        }
        $action=$_POST['action'] ?? '';
        if (!is_string($action) || !in_array($action,['save','clear'],true)) {
            throw new InvalidArgumentException('Choose a valid translation settings action.');
        }
        if ($action==='clear' && ($_POST['confirm_clear'] ?? null)!=='1') {
            throw new InvalidArgumentException('Confirm removal of the translation key first.');
        }
        TranslationSettings::save($_POST,$action==='clear');
        fas_security_event('settings_account','translation_settings_changed',(int)$admin['id']);
        $_SESSION['translation_settings_notice']=$action==='clear'
            ? 'Translation key removed. The public translation controls are disabled.'
            : 'Translation settings saved. No provider request was made by saving these settings.';
        header('Location: /admin/translation-settings.php',true,303);
        exit;
    } catch (InvalidArgumentException $e) {
        $error=$e->getMessage();
    } catch (Throwable $e) {
        http_response_code(503);
        $error='Translation settings could not be saved. Check the private storage permissions.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Translation Settings - Admin Panel</title>
    <link rel="shortcut icon" href="../gallery/favicons/favicon.png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="css/admin-style.css">
</head>
<body class="bg-light">
<?php include __DIR__.'/includes/nav.php'; ?>
<div class="admin-hero">
    <p class="mb-2"><a class="text-white" href="/admin/settings.php">Settings</a> / Translation</p>
    <h1 class="display-6 fw-bold"><i class="fas fa-language me-2" aria-hidden="true"></i>Storefront translation</h1>
</div>
<div class="container-fluid px-0 py-3">
    <?php if ($notice!==''): ?><div class="alert alert-success" role="status"><?= translationAdminHtml($notice) ?></div><?php endif; ?>
    <?php if ($error!==''): ?><div class="alert alert-danger" role="alert"><?= translationAdminHtml($error) ?></div><?php endif; ?>
    <?php if ($settings!==null): ?>
    <section class="card border-0 shadow-sm mb-4" aria-labelledby="translation-status">
        <div class="card-body">
            <div class="d-flex align-items-start justify-content-between flex-wrap gap-3">
                <div>
                    <h2 id="translation-status" class="h4 mb-2">Translation provider</h2>
                    <?php if ($settings['enabled']): ?>
                        <span class="badge bg-success">Enabled for eligible eBay listings</span>
                        <p class="text-muted mt-2 mb-0">The configured provider has not been verified by a live request. Customers must explicitly choose Spanish.</p>
                    <?php elseif ($settings['api_key']!==''): ?>
                        <span class="badge bg-secondary">Credentials saved; disabled</span>
                        <p class="text-muted mt-2 mb-0">The storefront remains English until you explicitly enable translation.</p>
                    <?php else: ?>
                        <span class="badge bg-secondary">Not configured</span>
                        <p class="text-muted mt-2 mb-0">No provider is selected by default. Wait for provider and billing approval before configuring it.</p>
                    <?php endif; ?>
                </div>
                <div class="d-flex flex-wrap gap-2"><a href="https://developers.cloudflare.com/workers-ai/get-started/rest-api/" target="_blank" rel="noopener noreferrer" class="btn btn-outline-secondary">Cloudflare setup</a> <a href="https://docs.cloud.google.com/translate/docs/setup" target="_blank" rel="noopener noreferrer" class="btn btn-outline-secondary">Google setup</a></div>
            </div>
            <hr>
            <p>Spanish is the first supported language. Only current public eBay-owned titles and source notes qualify; website-owned or editorial content is never sent. Product identifiers, price, stock, checkout, account information and static site text remain unchanged. Translations are cached by exact text, language and provider.</p>
            <form method="post" autocomplete="off">
                <?= CSRF::tokenField() ?>
                <input type="hidden" name="action" value="save">
                <div class="mb-3">
                    <label for="translation-provider" class="form-label fw-semibold">Provider (choose only after approval)</label>
                    <select id="translation-provider" name="provider" class="form-select">
                        <option value="" <?= $settings['provider']===''?'selected':'' ?>>None — disabled</option>
                        <option value="cloudflare" <?= $settings['provider']==='cloudflare'?'selected':'' ?>>Cloudflare Workers AI</option>
                        <option value="google" <?= $settings['provider']==='google'?'selected':'' ?>>Google Cloud Translation</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label for="translation-account" class="form-label fw-semibold">Cloudflare account ID (Cloudflare only)</label>
                    <input id="translation-account" name="account_id" class="form-control" autocomplete="off" maxlength="32" value="<?= translationAdminHtml($settings['account_id']) ?>" aria-describedby="translation-account-help">
                    <div id="translation-account-help" class="form-text">Leave blank if using Google. Use the verified Workers AI account ID.</div>
                </div>
                <div class="mb-3">
                    <label for="translation-key" class="form-label fw-semibold">Provider API token or key</label>
                    <input id="translation-key" type="password" class="form-control" name="api_key" maxlength="200" autocomplete="new-password"
                           placeholder="<?= $settings['api_key']!==''?'Leave blank to retain the saved key':'Paste your API key here' ?>" aria-describedby="translation-key-help">
                    <div id="translation-key-help" class="form-text">Use a minimum-scope server credential: Workers AI access on the chosen Cloudflare account, or Cloud Translation Basic v2 on Google with restrictions. Changing providers requires entering a new credential. The saved token is never displayed.</div>
                </div>
                <div class="form-check form-switch mb-3">
                    <input type="checkbox" class="form-check-input" name="enabled" value="1" id="translation-enabled" <?= $settings['enabled']?'checked':'' ?>>
                    <label class="form-check-label" for="translation-enabled">Enable paid provider translation after billing approval</label>
                    <div class="form-text">Saving credentials alone never enables this feature or makes a provider request.</div>
                </div>
                <div class="form-check form-switch mb-4">
                    <input type="checkbox" class="form-check-input" name="auto_detect" value="1" id="translation-auto" <?= $settings['auto_detect']?'checked':'' ?>>
                    <label class="form-check-label" for="translation-auto">Preselect the visitor's supported browser language</label>
                    <div class="form-text">Optional. The browser language may preselect the language menu; a provider request still requires the visitor to choose Translate. English selection always takes priority. No tracking cookie is used.</div>
                </div>
                <h3 class="h5">Usage limits</h3>
                <p class="text-muted small">Uncached characters are counted in UTC before requests are made. Requests that might have been billed are counted even if the response fails. These local input-character limits are not a monetary cap and do not replace provider quotas or billing alerts. Cloudflare charges input and output tokens.</p>
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label for="translation-daily" class="form-label">Daily character limit</label>
                        <input type="number" id="translation-daily" name="daily_limit" class="form-control" min="10000" max="500000" step="1" required value="<?= translationAdminHtml($settings['daily_limit']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label for="translation-monthly" class="form-label">Monthly character limit</label>
                        <input type="number" id="translation-monthly" name="monthly_limit" class="form-control" min="100000" max="10000000" step="1" required value="<?= translationAdminHtml($settings['monthly_limit']) ?>">
                    </div>
                </div>
                <p class="small"><a href="https://developers.cloudflare.com/workers-ai/platform/pricing/" target="_blank" rel="noopener noreferrer">Cloudflare pricing</a> · <a href="https://cloud.google.com/translate/pricing" target="_blank" rel="noopener noreferrer">Google pricing</a>. No payment or subscription is initiated here.</p>
                <div class="mb-3">
                    <label class="form-label" for="translation-password">Confirm your current administrator password</label>
                    <input id="translation-password" type="password" required name="password" class="form-control" autocomplete="current-password">
                </div>
                <button class="btn btn-danger" type="submit">Save translation settings</button>
            </form>
        </div>
    </section>
    <?php if ($settings['api_key']!==''): ?>
    <section class="card border-0 shadow-sm mb-4" aria-labelledby="translation-disable">
        <div class="card-body">
            <h2 id="translation-disable" class="h5">Disable storefront translation</h2>
            <p class="text-muted">Remove the saved API key and hide the public controls immediately on subsequent requests. This does not revoke the credential with its provider; revoke it there if necessary.</p>
            <form method="post">
                <?= CSRF::tokenField() ?>
                <input type="hidden" name="action" value="clear">
                <div class="form-check mb-3">
                    <input type="checkbox" required id="translation-confirm-clear" name="confirm_clear" value="1" class="form-check-input">
                    <label class="form-check-label" for="translation-confirm-clear">Remove the saved API key</label>
                </div>
                <label for="translation-clear-password" class="form-label">Current administrator password</label>
                <input id="translation-clear-password" type="password" name="password" class="form-control mb-3" required autocomplete="current-password">
                <button type="submit" class="btn btn-outline-danger">Remove key and disable</button>
            </form>
        </div>
    </section>
    <?php endif; ?>
    <?php endif; ?>
</div>
<?php include __DIR__.'/includes/footer.php'; ?>
</body>
</html>
