<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../src/utils/CSRF.php';
require_once __DIR__ . '/../src/config/Database.php';
require_once __DIR__ . '/../src/utils/Timezone.php';
require_once __DIR__ . '/../src/models/Banner.php';
require_once __DIR__ . '/../includes/banner-html.php';

use FAS\Config\Database;
use FAS\Models\Banner;
use FAS\Utils\Timezone;
use FAS\Utils\CSRF;

$auth = new AdminAuth();
$auth->requireLogin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::validateRequest();
}

$db = Database::getInstance()->getConnection();
$bannerModel = new Banner($db);

$success = '';
$error = '';

// Ensure the banners table exists (auto-migrate)
try {
    $db->query("SELECT 1 FROM banners LIMIT 1");
} catch (Exception $e) {
    try {
        $driver = $db->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $db->exec("CREATE TABLE IF NOT EXISTS banners (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                message TEXT NOT NULL,
                bg_color TEXT NOT NULL DEFAULT 'danger',
                text_color TEXT NOT NULL DEFAULT 'white',
                link_url TEXT,
                link_text TEXT,
                is_dismissible INTEGER NOT NULL DEFAULT 1,
                is_active INTEGER NOT NULL DEFAULT 1,
                sort_order INTEGER NOT NULL DEFAULT 0,
                show_countdown INTEGER NOT NULL DEFAULT 0,
                countdown_end TEXT,
                starts_at TEXT,
                ends_at TEXT,
                created_at TEXT DEFAULT (datetime('now')),
                updated_at TEXT DEFAULT (datetime('now'))
            )");
        } else {
            $db->exec("CREATE TABLE IF NOT EXISTS banners (
                id INT AUTO_INCREMENT PRIMARY KEY,
                message TEXT NOT NULL,
                bg_color VARCHAR(30) NOT NULL DEFAULT 'danger',
                text_color VARCHAR(30) NOT NULL DEFAULT 'white',
                link_url VARCHAR(500),
                link_text VARCHAR(255),
                is_dismissible BOOLEAN NOT NULL DEFAULT TRUE,
                is_active BOOLEAN NOT NULL DEFAULT TRUE,
                sort_order INT NOT NULL DEFAULT 0,
                show_countdown BOOLEAN NOT NULL DEFAULT FALSE,
                countdown_end DATETIME,
                starts_at DATETIME,
                ends_at DATETIME,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_is_active (is_active),
                INDEX idx_sort_order (sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
    } catch (Exception $createEx) {
        $error = 'Database setup error: ' . $createEx->getMessage();
    }
}

function bannerScheduleTimezoneValid($timezone): bool
{
    // Browser Intl may report an IANA alias (for example Asia/Calcutta).
    return Timezone::isValidTimezone($timezone) || (is_string($timezone) && str_contains($timezone, '/')
        && in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true));
}

/** Resolve one administrator wall time to exactly one instant, or reject it. */
function bannerScheduleTimestamp(string $input, string $timezone): ?int
{
    // Preserve existing explicit UTC/offset payloads: they name one instant, not a wall time.
    if (preg_match('/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?)(Z|[+-](?:0\d|1[0-4]):[0-5]\d)\z/D', $input, $absolute)) {
        if (substr($input, 0, 4) === '0000' || (substr($absolute[2], 1, 2) === '14' && substr($absolute[2], -2) !== '00')) return null;
        $format = strlen($absolute[1]) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
        $offset = $absolute[2] === 'Z' ? '+00:00' : $absolute[2];
        $date = DateTimeImmutable::createFromFormat('!' . $format . 'P', $absolute[1] . $offset);
        $errors = DateTimeImmutable::getLastErrors();
        return $date && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            && $date->format($format) === $absolute[1] && $date->getOffset() === (int)substr($offset, 0, 3) * 3600
                + ($offset[0] === '-' ? -1 : 1) * (int)substr($offset, 4, 2) * 60 ? $date->getTimestamp() : null;
    }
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

function bannerScheduleField(array $fields, string $key, $stored, string $timezone): array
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
    $rendered = $fields['original_' . $key] ?? null;
    if ($input === $rendered) {
        return [$saved, true];
    }
    if (trim($input) === '') {
        return [null, true];
    }
    $epoch = bannerScheduleTimestamp($input, $timezone);
    // Preserve the existing UTC database format for all storefront readers.
    return $epoch === null ? [null, false] : [gmdate('Y-m-d H:i:s', $epoch), true];
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($error)) {
    $action = $_POST['action'] ?? '';

    if (in_array($action, ['create', 'update'], true)) {
        $inputZone = $_POST['schedule_timezone'] ?? null;
        if (!bannerScheduleTimezoneValid($inputZone)) {
            $error = 'Reload the banner form to confirm its time zone.';
        }
        $originalBanner = [];
        if ($error === '' && $action === 'update') {
            try {
                $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $originalBanner = $id === false ? false : $bannerModel->getById($id);
                if (!$originalBanner) $error = 'This banner is no longer available. Reload and try again.';
            } catch (Exception $e) {
                $error = 'Could not read the current banner schedule. Reload and try again.';
            }
        }
        if ($error === '') {
            foreach (['starts_at', 'ends_at', 'countdown_end'] as $field) {
                [$stored, $valid] = bannerScheduleField($_POST, $field, $originalBanner[$field] ?? null, $inputZone);
                if (!$valid) {
                    $error = 'Invalid date/time for ' . $field . '. Choose a time outside a skipped or repeated clock hour.';
                    break;
                }
                $_POST[$field] = $stored;
            }
        }
        if ($error === '' && $_POST['starts_at'] !== null && $_POST['ends_at'] !== null
            && Timezone::toUtcTimestamp($_POST['ends_at']) < Timezone::toUtcTimestamp($_POST['starts_at'])) {
            $error = 'End time must not be earlier than start time.';
        }
    }

    if ($error === '') {
    switch ($action) {
        case 'create':
            try {
                $bannerModel->create($_POST);
                $success = 'Banner created successfully!';
            } catch (Exception $e) {
                $error = 'Error creating banner: ' . $e->getMessage();
            }
            break;

        case 'update':
            try {
                $bannerModel->update((int) $_POST['id'], $_POST);
                $success = 'Banner updated successfully!';
            } catch (Exception $e) {
                $error = 'Error updating banner: ' . $e->getMessage();
            }
            break;

        case 'delete':
            try {
                $bannerModel->delete((int) $_POST['id']);
                $success = 'Banner deleted successfully!';
            } catch (Exception $e) {
                $error = 'Error deleting banner: ' . $e->getMessage();
            }
            break;
    }
    } // end validated action
}

$banners = [];
if (empty($error)) {
    try {
        $banners = $bannerModel->getAll();
    } catch (Exception $e) {
        $error = 'Error loading banners: ' . $e->getMessage();
    }
}

$colorOptions = [
    'danger'  => 'Red (Danger)',
    'warning' => 'Yellow (Warning)',
    'success' => 'Green (Success)',
    'info'    => 'Cyan (Info)',
    'primary' => 'Blue (Primary)',
    'dark'    => 'Dark',
    'secondary' => 'Grey (Secondary)',
];

$textColorOptions = [
    'white' => 'White',
    'dark'  => 'Dark',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Banner Management - Admin</title>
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
                <i class="fas fa-bullhorn me-2"></i>Banner Management
            </h1>
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createBannerModal">
                <i class="fas fa-plus-circle me-1"></i>Create New Banner
            </button>
        </div>

        <?php if ($success): ?>
            <div class="alert alert-success alert-dismissible fade show">
                <?php echo htmlspecialchars($success); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible fade show">
                <?php echo htmlspecialchars($error); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <div class="card" id="banner-list">
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-hover align-middle">
                        <thead>
                            <tr>
                                <th>Preview</th>
                                <th>Message</th>
                                <th>Countdown</th>
                                <th>Link</th>
                                <th>Dismissible</th>
                                <th>Schedule</th>
                                <th>Order</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($banners as $banner): ?>
                                <tr>
                                    <td>
                                        <span class="badge bg-<?php echo htmlspecialchars($banner['bg_color']); ?> text-<?php echo htmlspecialchars($banner['text_color']); ?>">
                                            <?php echo htmlspecialchars(mb_strimwidth(fasBannerText($banner['message']), 0, 40, '…')); ?>
                                        </span>
                                    </td>
                                    <td><?php echo fasBannerHtml($banner['message']); ?></td>
                                    <td>
                                        <?php if ($banner['show_countdown'] && $banner['countdown_end']): ?>
                                            <span class="badge bg-info text-dark">
                                                <i class="fas fa-clock me-1"></i><?php echo Timezone::timestampElement($banner['countdown_end']); ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="text-muted">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($banner['link_url']): ?>
                                            <a href="<?php echo htmlspecialchars($banner['link_url']); ?>" target="_blank" rel="noopener noreferrer">
                                                <?php echo htmlspecialchars($banner['link_text'] ?: $banner['link_url']); ?>
                                            </a>
                                        <?php else: ?>
                                            <span class="text-muted">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php echo $banner['is_dismissible'] ? '<i class="fas fa-check text-success"></i>' : '<i class="fas fa-times text-secondary"></i>'; ?>
                                    </td>
                                    <td>
                                        <?php if ($banner['starts_at'] || $banner['ends_at']): ?>
                                            <small>
                                                <?php echo $banner['starts_at'] ? Timezone::timestampElement($banner['starts_at'], 'date') : '?'; ?>
                                                →
                                                <?php echo $banner['ends_at'] ? Timezone::timestampElement($banner['ends_at'], 'date') : '?'; ?>
                                            </small>
                                        <?php else: ?>
                                            <span class="text-muted">Always</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo (int) $banner['sort_order']; ?></td>
                                    <td>
                                        <?php if ($banner['is_active']): ?>
                                            <span class="badge bg-success">Active</span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">Inactive</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <button class="btn btn-sm btn-outline-secondary me-1"
                                                data-bs-toggle="modal"
                                                data-bs-target="#editBannerModal"
                                                data-id="<?php echo (int) $banner['id']; ?>"
                                                data-message="<?php echo htmlspecialchars($banner['message'], ENT_QUOTES); ?>"
                                                data-bg_color="<?php echo htmlspecialchars($banner['bg_color'], ENT_QUOTES); ?>"
                                                data-text_color="<?php echo htmlspecialchars($banner['text_color'], ENT_QUOTES); ?>"
                                                data-link_url="<?php echo htmlspecialchars($banner['link_url'] ?? '', ENT_QUOTES); ?>"
                                                data-link_text="<?php echo htmlspecialchars($banner['link_text'] ?? '', ENT_QUOTES); ?>"
                                                data-is_dismissible="<?php echo (int) $banner['is_dismissible']; ?>"
                                                data-is_active="<?php echo (int) $banner['is_active']; ?>"
                                                data-sort_order="<?php echo (int) $banner['sort_order']; ?>"
                                                data-show_countdown="<?php echo (int) $banner['show_countdown']; ?>"
                                                data-countdown_end="<?php echo htmlspecialchars(Timezone::toUserInput($banner['countdown_end'] ?? null), ENT_QUOTES); ?>"
                                                data-starts_at_epoch="<?= htmlspecialchars((string) (Timezone::toUtcTimestamp($banner['starts_at'] ?? null) ?? ''), ENT_QUOTES) ?>"
                                data-ends_at_epoch="<?= htmlspecialchars((string) (Timezone::toUtcTimestamp($banner['ends_at'] ?? null) ?? ''), ENT_QUOTES) ?>"
                                data-countdown_end_epoch="<?= htmlspecialchars((string) (Timezone::toUtcTimestamp($banner['countdown_end'] ?? null) ?? ''), ENT_QUOTES) ?>"
                                data-starts_at="<?php echo htmlspecialchars(Timezone::toUserInput($banner['starts_at'] ?? null), ENT_QUOTES); ?>"
                                                data-ends_at="<?php echo htmlspecialchars(Timezone::toUserInput($banner['ends_at'] ?? null), ENT_QUOTES); ?>">
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        <form method="POST" class="d-inline" data-admin-fragments="#banner-list" onsubmit="return confirm('Delete this banner?');">
                                            <?= CSRF::tokenField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?php echo (int) $banner['id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-danger">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (empty($banners)): ?>
                                <tr>
                                    <td colspan="9" class="text-center text-muted py-4">No banners created yet</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Create Banner Modal -->
    <div class="modal fade" id="createBannerModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" data-admin-fragments="#banner-list" data-admin-reset-on-success>
                    <?= CSRF::tokenField() ?>
                    <input type="hidden" name="action" value="create">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="fas fa-bullhorn me-2"></i>Create New Banner</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <?php echo renderBannerFormFields($colorOptions, $textColorOptions); ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Create Banner</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Banner Modal -->
    <div class="modal fade" id="editBannerModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" data-admin-fragments="#banner-list">
                    <?= CSRF::tokenField() ?>
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="id" id="edit_id">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="fas fa-edit me-2"></i>Edit Banner</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <?php echo renderBannerFormFields($colorOptions, $textColorOptions, 'edit_'); ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
    // Show/hide the countdown_end input when the toggle checkbox changes
    function toggleCountdownField(prefix) {
        var cb   = document.getElementById(prefix + 'show_countdown');
        var wrap = document.getElementById(prefix + 'countdown_end_wrap');
        if (cb && wrap) {
            wrap.style.display = cb.checked ? 'block' : 'none';
        }
    }

    const bannerScheduleFields = ['starts_at', 'ends_at', 'countdown_end'];

    function initializeBannerSchedule(form, button) {
        if (!form) return;
        const zone = form.elements.namedItem('schedule_timezone');
        if (!zone) return;
        const fallback = zone.dataset.bannerServerZone;
        const label = form.querySelector('[data-banner-schedule-zone]');
        const fields = bannerScheduleFields.map((key) => ({
            key, input: form.elements.namedItem(key), original: form.elements.namedItem('original_' + key),
            local: button ? button.getAttribute('data-' + key) || '' : '',
        }));
        if (fields.some(({input, original}) => !input || !original)) return;
        let selectedZone = fallback;
        let values = fields.map(({local}) => local);
        try {
            const browserZone = Intl.DateTimeFormat().resolvedOptions().timeZone;
            if (browserZone && browserZone !== fallback) {
                const formatter = new Intl.DateTimeFormat('en-GB', {
                    timeZone: browserZone, calendar: 'gregory', numberingSystem: 'latn', hourCycle: 'h23',
                    year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit'
                });
                const resolved = fields.map(({key, local}) => {
                    const raw = button ? button.getAttribute('data-' + key + '_epoch') : null;
                    if ((raw === '' || raw === null) && local === '') return '';
                    if (!/^-?\d+$/.test(raw || '')) throw new Error('Invalid schedule instant');
                    const parts = Object.fromEntries(formatter.formatToParts(new Date(Number(raw) * 1000))
                        .map(({type, value}) => [type, value]));
                    const result = parts.year.padStart(4, '0') + '-' + parts.month + '-' + parts.day
                        + 'T' + parts.hour + ':' + parts.minute;
                    if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(result)) throw new Error('Invalid local date');
                    return result;
                });
                values = resolved;
                selectedZone = browserZone;
            }
        } catch (_) {}
        fields.forEach(({input, original}, index) => { input.value = original.value = values[index]; });
        zone.value = selectedZone;
        if (label) label.textContent = selectedZone;
    }

    const bannerModalBindings = new WeakSet();
    function bindBannerModal(id, prefix, fill) {
        const modal = document.getElementById(id);
        if (!modal || bannerModalBindings.has(modal)) return;
        const form = modal.querySelector('form');
        if (!form) return;
        modal.addEventListener('show.bs.modal', function (event) {
            if (fill) {
                if (!event.relatedTarget) return;
                fill(modal, event.relatedTarget);
            }
            initializeBannerSchedule(form, fill ? event.relatedTarget : null);
            toggleCountdownField(prefix);
        });
        form.addEventListener('submit', function (event) {
            if (!validateCountdownField(prefix)) event.preventDefault();
        });
        bannerModalBindings.add(modal);
    }
    function fillBannerEditModal(modal, trigger) {
        const fields = ['id', 'message', 'bg_color', 'text_color', 'link_url', 'link_text',
            'is_dismissible', 'is_active', 'sort_order', 'show_countdown'];
        const checkboxes = ['is_dismissible', 'is_active', 'show_countdown'];
        for (const field of fields) {
            const selector = field === 'id' ? '#edit_id'
                : (checkboxes.includes(field) ? 'input[type="checkbox"][name="' + field + '"]' : '[name="' + field + '"]');
            const el = modal.querySelector(selector);
            if (!el) continue;
            const value = trigger.getAttribute('data-' + field) || '';
            if (el.type === 'checkbox') el.checked = value === '1';
            else el.value = value;
        }
    }

    // Validate countdown_end is set when show_countdown is checked
    function validateCountdownField(prefix) {
        var cb  = document.getElementById(prefix + 'show_countdown');
        var end = document.getElementById(prefix + 'countdown_end');
        if (cb && cb.checked && end && !end.value) {
            end.focus();
            end.setCustomValidity('Please set a countdown end date/time.');
            end.reportValidity();
            return false;
        }
        if (end) end.setCustomValidity('');
        return true;
    }

    function initBannerForms() {
        bindBannerModal('createBannerModal', '', null);
        bindBannerModal('editBannerModal', 'edit_', fillBannerEditModal);
    }
    initBannerForms();
    // List fragments retain both modals. Full replacements get fresh nodes.
    document.addEventListener('admin:updated', initBannerForms);
    </script>

    <?php include __DIR__ . '/includes/footer.php'; ?>
</body>
</html>
<?php
/**
 * Render shared banner form fields.
 * @param array  $colorOptions     bg_color select options
 * @param array  $textColorOptions text_color select options
 * @param string $prefix           ID/name prefix for the edit modal ('edit_' or '')
 */
function renderBannerFormFields(array $colorOptions, array $textColorOptions, string $prefix = ''): string
{
    ob_start();
    ?>
    <?php $zone = htmlspecialchars(Timezone::userTimezone(), ENT_QUOTES, 'UTF-8'); ?>
    <input type="hidden" name="schedule_timezone" value="<?= $zone ?>" data-banner-server-zone="<?= $zone ?>">
    <?php foreach (['starts_at', 'ends_at', 'countdown_end'] as $scheduleField): ?>
        <input type="hidden" name="original_<?= $scheduleField ?>" value="">
    <?php endforeach; ?>
    <p class="form-text">Schedule times are shown in <span data-banner-schedule-zone><?= $zone ?></span>.</p>

    <div class="mb-3">
        <label class="form-label" for="<?php echo $prefix; ?>message">Message <span class="text-danger">*</span></label>
        <textarea name="message" class="form-control" rows="2" required
                  id="<?php echo $prefix; ?>message" aria-describedby="<?php echo $prefix; ?>message_help" placeholder="e.g., Free shipping on orders over $50!"><?php
            /* value populated via JS for edit modal */
        ?></textarea>
        <small class="text-muted" id="<?php echo $prefix; ?>message_help">Supports links and basic HTML formatting, including &lt;strong&gt;, &lt;em&gt; and &lt;br&gt;. Example: &lt;a href="sms:+14073085294"&gt;Text us&lt;/a&gt;. Use mailto: for email links or tel: for calls.</small>
    </div>
    <div class="row mb-3">
        <div class="col-6">
            <label class="form-label">Background Color</label>
            <select name="bg_color" class="form-select" id="<?php echo $prefix; ?>bg_color">
                <?php foreach ($colorOptions as $val => $label): ?>
                    <option value="<?php echo htmlspecialchars($val); ?>"><?php echo htmlspecialchars($label); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6">
            <label class="form-label">Text Color</label>
            <select name="text_color" class="form-select" id="<?php echo $prefix; ?>text_color">
                <?php foreach ($textColorOptions as $val => $label): ?>
                    <option value="<?php echo htmlspecialchars($val); ?>"><?php echo htmlspecialchars($label); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <div class="mb-3">
        <label class="form-label">Link URL <small class="text-muted">(optional)</small></label>
        <input type="url" name="link_url" class="form-control"
               id="<?php echo $prefix; ?>link_url" placeholder="https://example.com">
    </div>
    <div class="mb-3">
        <label class="form-label">Link Text <small class="text-muted">(optional)</small></label>
        <input type="text" name="link_text" class="form-control"
               id="<?php echo $prefix; ?>link_text" placeholder="e.g., Shop now">
    </div>
    <div class="row mb-3">
        <div class="col-6">
            <label class="form-label">Starts At <small class="text-muted">(optional)</small></label>
            <input type="datetime-local" name="starts_at" class="form-control"
                   id="<?php echo $prefix; ?>starts_at">
        </div>
        <div class="col-6">
            <label class="form-label">Ends At <small class="text-muted">(optional)</small></label>
            <input type="datetime-local" name="ends_at" class="form-control"
                   id="<?php echo $prefix; ?>ends_at">
        </div>
    </div>
    <div class="mb-3">
        <label class="form-label">Sort Order</label>
        <input type="number" name="sort_order" class="form-control" value="0" min="0"
               id="<?php echo $prefix; ?>sort_order">
        <small class="text-muted">Lower number = shown first</small>
 </div>
 <div class="mb-3 form-check">
 <input type="hidden" name="is_dismissible" value="0">
 <input type="checkbox" name="is_dismissible" value="1" class="form-check-input"
 id="<?php echo $prefix; ?>is_dismissible" checked>
        <label class="form-check-label" for="<?php echo $prefix; ?>is_dismissible">
            Dismissible (users can close the banner)
 </label>
 </div>
<div class="mb-3 form-check">
 <input type="hidden" name="is_active" value="0">
 <input type="checkbox" name="is_active" value="1" class="form-check-input"
 id="<?php echo $prefix; ?>is_active" checked>
        <label class="form-check-label" for="<?php echo $prefix; ?>is_active">Active</label>
 </div>
 <hr>
 <div class="mb-2 form-check">
 <input type="hidden" name="show_countdown" value="0">
 <input type="checkbox" name="show_countdown" value="1" class="form-check-input banner-countdown-toggle"
 id="<?php echo $prefix; ?>show_countdown"
               onchange="toggleCountdownField('<?php echo $prefix; ?>')">
        <label class="form-check-label fw-semibold" for="<?php echo $prefix; ?>show_countdown">
            <i class="fas fa-clock me-1"></i>Show Countdown Timer
        </label>
    </div>
    <div class="mb-3" id="<?php echo $prefix; ?>countdown_end_wrap" style="display:none;">
        <label class="form-label">Countdown Ends At <span class="text-danger">*</span></label>
        <input type="datetime-local" name="countdown_end" class="form-control"
               id="<?php echo $prefix; ?>countdown_end">
        <small class="text-muted">A live "X days X hrs X mins X secs" timer will appear in the banner.</small>
    </div>
    <?php
    return ob_get_clean();
}
