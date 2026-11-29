<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../src/utils/CSRF.php';
require_once __DIR__ . '/../src/utils/Timezone.php';

use FAS\Utils\CSRF;
use FAS\Utils\Timezone;

$auth = new AdminAuth();
$auth->requireLogin();

$success = '';
$error   = '';

$configFile = __DIR__ . '/../src/config/config.php';
$config = [];
if (is_file($configFile)) {
    // Read the current file before applying edits from an older form.
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($configFile, true);
    }
    $config = require $configFile;
}
$sale       = $config['sale'] ?? [
    'enabled'   => false,
    'type'      => 'percentage',
    'value'     => 0,
    'label'     => 'SALE',
    'starts_at' => '',
    'ends_at'   => '',
];

$scheduleTimezone = Timezone::userTimezone();

function saleScheduleTimezoneValid($timezone): bool
{
    // Browser Intl may report an IANA alias (for example Asia/Calcutta).
    return Timezone::isValidTimezone($timezone) || (is_string($timezone) && str_contains($timezone, '/')
        && in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true));
}

/** Resolve one administrator wall time to exactly one instant, or reject it. */
function saleScheduleTimestamp(string $input, string $timezone): ?int
{
    if (substr($input, 0, 4) === '0000' || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?\z/D', $input)) {
        return null;
    }
    $format = strlen($input) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
    $wall = DateTimeImmutable::createFromFormat('!' . $format, $input, new DateTimeZone('UTC'));
    if (!$wall || $wall->format($format) !== $input) {
        return null;
    }
    $zone = new DateTimeZone($timezone);
    $wallSeconds = $wall->getTimestamp();
    $offsets = $zone->getTransitions($wallSeconds - 172800, $wallSeconds + 172800);
    if ($offsets === false) {
        $offsets = [['offset' => $zone->getOffset($wall)]];
    }
    $matches = [];
    foreach ($offsets as $transition) {
        $ts = $wallSeconds - $transition['offset'];
        if ((new DateTimeImmutable('@' . $ts))->setTimezone($zone)->format($format) === $input) {
            $matches[$ts] = $ts;
        }
    }
    // A spring gap has no candidates; a repeated fall hour has two.
    return count($matches) === 1 ? reset($matches) : null;
}

function saleScheduleField(array $fields, string $key, $stored, string $timezone): array
{
    $saved = is_string($stored) && $stored !== '' ? $stored : null;
    if (!array_key_exists($key, $fields)) {
        return [$saved, true];
    }
    $input = $fields[$key];
    if (!is_string($input)) {
        return [null, false];
    }
    // The minute picker cannot distinguish repeated hours or display saved seconds.
    // An unchanged field retains the current stored value, even after another admin's edit.
    $rendered = $fields['original_' . $key] ?? Timezone::toUserInput($saved);
    if ($input === $rendered) {
        return [$saved, true];
    }
    if (trim($input) === '') {
        return [null, true];
    }
    $epoch = saleScheduleTimestamp($input, $timezone);
    // Preserve the existing UTC config format for all storefront readers.
    return $epoch === null ? [null, false] : [gmdate('Y-m-d H:i:s', $epoch), true];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validateToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid security token. Please try again.';
    } elseif (!saleScheduleTimezoneValid($_POST['schedule_timezone'] ?? $scheduleTimezone)) {
        $error = 'Reload the sale form to confirm its time zone.';
    } else {
        $inputTimezone = $_POST['schedule_timezone'] ?? $scheduleTimezone;
        $type  = in_array($_POST['type'] ?? '', ['percentage', 'fixed'], true)
                    ? $_POST['type']
                    : 'percentage';
        $value = max(0, (float) ($_POST['value'] ?? 0));

        // Clamp percentage to 0–99
        if ($type === 'percentage') {
            $value = min(99, $value);
        }

        [$startsAt, $startValid] = saleScheduleField($_POST, 'starts_at', $sale['starts_at'] ?? null, $inputTimezone);
        [$endsAt, $endValid] = saleScheduleField($_POST, 'ends_at', $sale['ends_at'] ?? null, $inputTimezone);

        if (!$startValid) {
            $error = 'Invalid "Starts At" date/time. Choose a time outside a skipped or repeated clock hour.';
        } elseif (!$endValid) {
            $error = 'Invalid "Ends At" date/time. Choose a time outside a skipped or repeated clock hour.';
        } elseif ($startsAt !== null && $endsAt !== null
            && Timezone::toUtcTimestamp($endsAt) < Timezone::toUtcTimestamp($startsAt)) {
            $error = 'End time must not be earlier than start time.';
        } else {

        $sale = [
            'enabled'   => isset($_POST['enabled']),
            'type'      => $type,
            'value'     => $value,
            'label'     => trim($_POST['label'] ?? 'SALE'),
            'starts_at' => $startsAt,
            'ends_at'   => $endsAt,
        ];

        // Read the current full config and replace only the 'sale' key
        $config['sale'] = $sale;

        $configContent = "<?php\n/**\n * Configuration File\n * Generated by Admin Panel\n */\n\nreturn " . var_export($config, true) . ";\n";

        if (file_put_contents($configFile, $configContent)) {
            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($configFile, true);
            }
            $success = 'Sale settings saved successfully!';
        } else {
            $error = 'Failed to save settings. Check file permissions.';
        }
        } // end date validation
    }
}

// Determine whether the sale is currently live
$saleIsLive = false;
if (!empty($sale['enabled'])) {
    $now       = time();
    $startOk   = empty($sale['starts_at']) || (($ts = Timezone::toUtcTimestamp($sale['starts_at'])) !== null && $ts <= $now);
    $endOk     = empty($sale['ends_at'])   || (($ts = Timezone::toUtcTimestamp($sale['ends_at']))   !== null && $ts >= $now);
    $saleIsLive = $startOk && $endOk;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Site-Wide Sale - Admin</title>
    <link rel="shortcut icon" href="../gallery/favicons/favicon.png">
    <link rel="manifest" href="/admin/manifest.json">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://unpkg.com/aos@2.3.1/dist/aos.css" rel="stylesheet">
    <link rel="stylesheet" href="css/admin-style.css">
</head>
<body class="bg-light">
    <?php include __DIR__ . '/includes/nav.php'; ?>

    <div class="admin-hero d-flex flex-column flex-lg-row justify-content-between align-items-start align-items-lg-center gap-3">
        <h1>
            <i class="fas fa-percent me-2"></i>Site-Wide Sale
        </h1>
        <?php if ($saleIsLive): ?>
            <span class="badge bg-success fs-6 px-3 py-2">
                <i class="fas fa-check-circle me-1"></i>Sale is LIVE
            </span>
        <?php elseif (!empty($sale['enabled'])): ?>
            <span class="badge bg-warning text-dark fs-6 px-3 py-2">
                <i class="fas fa-clock me-1"></i>Sale Enabled (outside schedule)
            </span>
        <?php else: ?>
            <span class="badge bg-secondary fs-6 px-3 py-2">
                <i class="fas fa-times-circle me-1"></i>Sale is OFF
            </span>
        <?php endif; ?>
    </div>

    <?php if ($success): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <i class="fas fa-check-circle me-2"></i><?php echo htmlspecialchars($success); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-danger alert-dismissible fade show">
            <i class="fas fa-exclamation-triangle me-2"></i><?php echo htmlspecialchars($error); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row">
        <!-- Settings form -->
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white">
                    <h5 class="mb-0"><i class="fas fa-cog me-2"></i>Sale Configuration</h5>
                </div>
                <div class="card-body">
                    <form id="sale-settings-form" method="POST">
                        <input type="hidden" name="schedule_timezone" value="<?= htmlspecialchars($scheduleTimezone, ENT_QUOTES, 'UTF-8') ?>">
                        <?php foreach (['starts_at', 'ends_at'] as $field): ?>
                            <input type="hidden" name="original_<?= $field ?>" data-schedule-epoch="<?= Timezone::toUtcTimestamp($sale[$field] ?? null) ?? '' ?>" value="<?= htmlspecialchars(Timezone::toUserInput($sale[$field] ?? null), ENT_QUOTES, 'UTF-8') ?>">
                        <?php endforeach; ?>
                        <?php echo CSRF::tokenField(); ?>

                        <div class="mb-3 form-check form-switch">
                            <input type="checkbox" class="form-check-input" name="enabled" id="enabled"
                                   value="1" <?php echo !empty($sale['enabled']) ? 'checked' : ''; ?>>
                            <label class="form-check-label fw-semibold" for="enabled">Enable Site-Wide Sale</label>
                            <div class="form-text">When enabled, all products will display a reduced price.</div>
                        </div>

                        <hr>

                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Discount Type</label>
                                <select name="type" id="type" class="form-select" onchange="updatePreview()">
                                    <option value="percentage" <?php echo ($sale['type'] ?? 'percentage') === 'percentage' ? 'selected' : ''; ?>>
                                        Percentage (%)
                                    </option>
                                    <option value="fixed" <?php echo ($sale['type'] ?? '') === 'fixed' ? 'selected' : ''; ?>>
                                        Fixed Amount ($)
                                    </option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">
                                    Discount Value <span id="typeUnit" class="text-muted">(e.g. 20 for 20%)</span>
                                </label>
                                <input type="number" name="value" id="value" class="form-control"
                                       value="<?php echo htmlspecialchars((string) ($sale['value'] ?? 0)); ?>"
                                       min="0" step="0.01" required oninput="updatePreview()">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-semibold">Badge Label</label>
                            <input type="text" name="label" class="form-control"
                                   value="<?php echo htmlspecialchars($sale['label'] ?? 'SALE'); ?>"
                                   placeholder="e.g. SALE, CLEARANCE, SUMMER SALE" maxlength="30">
                            <div class="form-text">Short text shown on product cards. Leave blank for "Save X%" auto-label.</div>
                        </div>

                        <p class="form-text mb-2">Schedule times are shown in <span id="sale-schedule-zone"><?= htmlspecialchars($scheduleTimezone, ENT_QUOTES, 'UTF-8') ?></span>.</p>
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold" for="sale-starts-at">Starts At <small class="text-muted">(optional)</small></label>
                                <input type="datetime-local" id="sale-starts-at" name="starts_at" class="form-control"
                                       value="<?php echo htmlspecialchars(Timezone::toUserInput($sale['starts_at'] ?? null)); ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold" for="sale-ends-at">Ends At <small class="text-muted">(optional)</small></label>
                                <input type="datetime-local" id="sale-ends-at" name="ends_at" class="form-control"
                                       value="<?php echo htmlspecialchars(Timezone::toUserInput($sale['ends_at'] ?? null)); ?>">
                            </div>
                        </div>
                        <div class="form-text mb-3">Leave both dates blank to run indefinitely while the toggle is on.</div>

                        <button type="submit" class="btn btn-danger">
                            <i class="fas fa-save me-1"></i>Save Sale Settings
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Live preview + info panel -->
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white">
                    <h5 class="mb-0"><i class="fas fa-eye me-2"></i>Price Preview</h5>
                </div>
                <div class="card-body">
                    <p class="text-muted small mb-3">How a $100 product will look with current settings:</p>
                    <div id="preview-card" class="border rounded p-3 bg-light">
                        <div class="mb-1">
                            <span id="preview-price" class="fs-4 fw-bold text-danger">$100.00</span>
                            <span id="preview-original" class="text-muted text-decoration-line-through ms-2" style="display:none;"></span>
                        </div>
                        <div id="preview-badge" style="display:none;">
                            <span class="badge bg-danger" id="preview-badge-text"></span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white">
                    <h5 class="mb-0"><i class="fas fa-info-circle me-2"></i>How It Works</h5>
                </div>
                <div class="card-body small text-muted">
                    <ul class="ps-3 mb-0">
                        <li class="mb-1">All products on the <strong>Products</strong> and <strong>Product Detail</strong> pages display the sale price with the original price crossed out.</li>
                        <li class="mb-1">Products that already have an individual <em>sale_price</em> will show whichever discount is greater.</li>
                        <li class="mb-1">The discounted price is the price added to cart — no coupon code required.</li>
                        <li class="mb-1">Use the optional start/end dates to schedule the sale in advance.</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>

    <script>
    function localizeSaleSchedule() {
        const form = document.getElementById('sale-settings-form');
        const zoneLabel = document.getElementById('sale-schedule-zone');
        if (!form || !zoneLabel) return;

        try {
            const browserZone = Intl.DateTimeFormat().resolvedOptions().timeZone;
            const scheduleZone = form.elements.namedItem('schedule_timezone');
            if (!browserZone || !scheduleZone || browserZone === scheduleZone.value) return;
            const formatter = new Intl.DateTimeFormat('en-GB', {
                timeZone: browserZone, calendar: 'gregory', numberingSystem: 'latn', hourCycle: 'h23',
                year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit'
            });
            const fields = ['starts_at', 'ends_at'].map((key) => {
                const input = form.elements.namedItem(key);
                const original = form.elements.namedItem('original_' + key);
                if (!input || !original || input.value !== original.value) throw new Error('Schedule already edited');
                const raw = original.dataset.scheduleEpoch;
                if (raw === '') return {input, original, local: ''};
                if (!/^-?\d+$/.test(raw)) throw new Error('Invalid schedule instant');
                const parts = Object.fromEntries(formatter.formatToParts(new Date(Number(raw) * 1000))
                    .map(({type, value}) => [type, value]));
                const local = parts.year.padStart(4, '0') + '-' + parts.month + '-' + parts.day
                    + 'T' + parts.hour + ':' + parts.minute;
                if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(local)) throw new Error('Invalid local date');
                return {input, original, local};
            });
            for (const {input, original, local} of fields) {
                input.value = local;
                original.value = local;
            }
            scheduleZone.value = browserZone;
            zoneLabel.textContent = browserZone;
        } catch (_) {
            // Keep the server-rendered values and their named timezone together.
        }
    }
    localizeSaleSchedule();
    document.addEventListener('admin:updated', localizeSaleSchedule);

    function updatePreview() {
        var type  = document.getElementById('type').value;
        var value = parseFloat(document.getElementById('value').value) || 0;
        var base  = 100.00;

        document.getElementById('typeUnit').textContent =
            type === 'percentage' ? '(0–99, e.g. 20 for 20% off)' : '(e.g. 5 for $5 off)';

        var salePrice;
        if (type === 'percentage' && value > 0 && value < 100) {
            salePrice = Math.round(base * (1 - value / 100) * 100) / 100;
        } else if (type === 'fixed' && value > 0) {
            salePrice = Math.max(0.01, Math.round((base - value) * 100) / 100);
        } else {
            salePrice = null;
        }

        var priceEl    = document.getElementById('preview-price');
        var origEl     = document.getElementById('preview-original');
        var badgeEl    = document.getElementById('preview-badge');
        var badgeText  = document.getElementById('preview-badge-text');

        if (salePrice !== null && salePrice < base) {
            priceEl.textContent   = '$' + salePrice.toFixed(2);
            origEl.textContent    = '$' + base.toFixed(2);
            origEl.style.display  = 'inline';
            badgeEl.style.display = 'block';
            var pct = Math.round((base - salePrice) / base * 100);
            badgeText.textContent = 'Save ' + pct + '%';
        } else {
            priceEl.textContent   = '$' + base.toFixed(2);
            origEl.style.display  = 'none';
            badgeEl.style.display = 'none';
        }
    }
    document.addEventListener('DOMContentLoaded', updatePreview);
    document.addEventListener('admin:updated', updatePreview);
    </script>

    <?php include __DIR__ . '/includes/footer.php'; ?>
</body>
</html>
