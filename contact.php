<?php
$pageTitle = 'Contact Us';
$metaTitle = 'Contact Flip and Strip | Parts Questions';
$metaDescription = 'Contact Flip and Strip for questions about motorcycle, ATV/UTV, boat, automotive parts, shipping, orders, or product fitment.';
$canonicalUrl = 'https://flipandstrip.com/contact';
// Resolve optional inquiry context server-side from a currently public listing.
$inquiryProduct = null;
$inquirySubject = '';
$inquirySku = '';
$inquiryPath = '';
$partId = is_string($_GET['part'] ?? null)
    ? filter_var($_GET['part'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
if ($partId !== false) {
    require_once __DIR__ . '/src/config/Database.php';
    require_once __DIR__ . '/src/models/Product.php';
    require_once __DIR__ . '/src/utils/Seo.php';
    $partModel = new \FAS\Models\Product(\FAS\Config\Database::getInstance()->getConnection());
    $candidate = $partModel->getById($partId);
    if ($candidate && (int)($candidate['show_on_website'] ?? 0) === 1 && (int)($candidate['quantity'] ?? 0) > 0) {
        $inquiryProduct = $candidate;
        $inquirySku = trim(str_replace(["\r", "\n"], ' ', (string)($candidate['sku'] ?? '')));
        $inquirySubject = 'Part question: listing #' . (int)$candidate['id'] . ($inquirySku !== '' ? ' (SKU ' . $inquirySku . ')' : '');
        $inquiryPath = parse_url(\FAS\Utils\Seo::productUrl($candidate), PHP_URL_PATH) ?: '';
    }
}
require_once __DIR__ . '/includes/header.php';

// Load contact-only bot protection; the live secret is outside the document root.
require_once __DIR__ . '/includes/contact-turnstile.php';
$configFile = __DIR__ . '/src/config/config.php';
$config = is_file($configFile) ? require $configFile : [];
$contactProtection = fas_contact_turnstile_settings($config);
$turnstileEnabled = $contactProtection['enabled'];
$turnstileSiteKey = $contactProtection['site_key'];
?>

<div class="container my-5">
    <div class="row">
        <div class="col-lg-8 mx-auto">
            <h1 class="mb-5 fw-bold text-center" data-aos="fade-down">Contact Us</h1>
            
            <div class="mb-5" data-aos="fade-up" data-aos-delay="100">
                <h2 class="h3 mb-4">Send Us a Message</h2>
                <?php if ($inquiryProduct !== null): ?>
                    <div class="border rounded-3 p-3 mb-4" id="part-inquiry-context">
                        <p class="small text-muted mb-1">About this listing</p>
                        <a class="fw-semibold" href="<?php echo htmlspecialchars($inquiryPath, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"><?php echo htmlspecialchars((string)$inquiryProduct['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></a>
                        <p class="small mb-0">Listing #<?php echo (int)$inquiryProduct['id']; ?><?php if ($inquirySku !== ''): ?> · SKU <?php echo htmlspecialchars($inquirySku, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?><?php endif; ?></p>
                    </div>
                <?php endif; ?>
                <div id="contact-alert" class="alert" style="display: none;"></div>
                <p id="contact-unavailable" role="status">The message form is unavailable until it finishes loading. If it stays unavailable, use the Direct Support email or text links below.</p>
                <form id="contact-form" method="post" action="/api/contact-form.php">
                    <fieldset id="contact-fields" disabled>
                    <div class="mb-3">
                        <label for="name" class="form-label">Name *</label>
                        <input type="text" class="form-control" id="name" name="name" autocomplete="name" required>
                    </div>
                    <div class="mb-3">
                        <label for="email" class="form-label">Email *</label>
                        <input type="email" class="form-control" id="email" name="email" autocomplete="email" required>
                    </div>
                    <div class="mb-3">
                        <label for="subject" class="form-label">Subject *</label>
                        <input type="text" class="form-control" id="subject" name="subject" value="<?php echo htmlspecialchars($inquirySubject, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" required>
                    </div>
                    <div class="mb-3">
                        <label for="message" class="form-label">Message *</label>
                        <textarea class="form-control" id="message" name="message" rows="5" required></textarea>
                    </div>
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle me-2"></i>
                        <strong>Note:</strong> For specific part inquiries, please include the make, model, and year of your vehicle.
                    </div>
                    <?php if ($turnstileEnabled && !empty($turnstileSiteKey)): ?>
                    <div class="mb-3">
                        <div class="cf-turnstile" data-sitekey="<?php echo htmlspecialchars($turnstileSiteKey); ?>" data-theme="auto" data-action="contact"></div>
                    </div>
                    <?php endif; ?>
                    <p class="small text-body-secondary">To help prevent spam, we may keep your IP address and approximate country for up to 30 days. No device location is requested. <a href="https://db-ip.com">IP Geolocation by DB-IP</a>.</p>
                    <button type="submit" class="btn btn-danger btn-lg w-100" id="submit-btn">
                        <i class="fas fa-paper-plane"></i> Send Message
                    </button>
                    </fieldset>
        </form>
        </div>

        <section id="shipping-returns" tabindex="-1" aria-labelledby="shipping-returns-heading" class="border rounded-3 p-3 p-md-4 mt-5" style="scroll-margin-top: 6rem;">
            <h2 id="shipping-returns-heading" class="h5 mb-3">Shipping and return help</h2>
            <dl class="mb-3">
                <dt>Shipping rates</dt>
                <dd>Rates are calculated at checkout before payment.</dd>
                <dt>Eligible returns</dt>
                <dd>Eligible orders may be returned within 30 days.</dd>
                <dt>Final sale and item-specific terms</dt>
                <dd class="mb-0">Returns are not accepted for final-sale listings. If an item's return terms need confirmation, contact us before ordering.</dd>
            </dl>
            <p class="mb-3">Have a question about starting a return? Contact support to ask about eligibility and next steps for your specific order.</p>
            <div id="direct-support" class="border-top pt-3">
            <h3 class="h6"><i class="fas fa-headset me-2"></i>Direct Support</h3>
            <p class="mb-2">
                <strong>Email support:</strong>
                <a href="mailto:support@flipandstrip.com">support@flipandstrip.com</a>
            </p>
            <p class="mb-0">
                <strong>Text support:</strong>
                <a href="sms:+14073085294">407 308 5294</a>
                <span class="text-muted ms-2">Text us for a quick response.</span>
            </p>
            </div>
        </section>

        <div class="alert alert-secondary mt-5">
            <h2 class="h5"><i class="fas fa-clock me-2"></i>Response Time</h2>
            <p class="mb-0">We typically respond to all inquiries within 24 hours during business days.</p>
        </div>
        </div>
    </div>
</div>

<?php if ($turnstileEnabled && !empty($turnstileSiteKey)): ?>
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
<?php endif; ?>

<script>
document.getElementById('contact-form').addEventListener('submit', async function(e) {
    e.preventDefault();
    
    const form = e.target;
    const submitBtn = document.getElementById('submit-btn');
    const alertDiv = document.getElementById('contact-alert');
    
    // Disable submit button
    submitBtn.disabled = true;
    submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending...';
    
    // Get form data
    try {
        const formData = new FormData(form);
        const response = await fetch('/api/contact-form.php', {
            method: 'POST',
            body: formData
        });
        
        const result = await response.json();
        
        // Show alert
        alertDiv.style.display = 'block';
        if (result.success) {
            const currentFormData = new FormData(form);
            const hasNewerEdits = ['name', 'email', 'subject', 'message'].some(
                field => currentFormData.get(field) !== formData.get(field)
            );
            alertDiv.className = 'alert alert-success';
            alertDiv.innerHTML = '<i class="fas fa-check-circle me-2"></i>' + (hasNewerEdits
                ? 'Your original message was accepted. Your newer edits have not been sent and are still in the form.'
                : result.message);
            if (!hasNewerEdits) {
                form.reset();
            }
        } else {
            alertDiv.className = 'alert alert-danger';
            alertDiv.innerHTML = '<i class="fas fa-exclamation-triangle me-2"></i>' + result.message;
        }
        
        // Scroll to alert
        alertDiv.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        
    } catch (error) {
        alertDiv.style.display = 'block';
        alertDiv.className = 'alert alert-danger';
        alertDiv.innerHTML = '<i class="fas fa-exclamation-triangle me-2"></i>An error occurred. Please try again later.';
    } finally {
        // Re-enable submit button
        submitBtn.disabled = false;
        submitBtn.innerHTML = '<i class="fas fa-paper-plane"></i> Send Message';

        // A submission can consume the token even if sending the email fails.
        try {
            if (window.turnstile && typeof window.turnstile.reset === 'function') {
                window.turnstile.reset();
            }
        } catch (error) {
            // A widget reset failure must not change the submission result.
        }
    }
});
// Enable only after the handler above has been installed successfully.
document.getElementById('contact-fields').disabled = false;
document.getElementById('contact-unavailable').hidden = true;
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
