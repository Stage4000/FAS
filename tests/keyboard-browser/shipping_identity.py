"""Exact reviewed PR183 copy restoration for historical test identities only.
Runtime fixtures retain current source. Unknown bytes are never normalized.
"""
import hashlib

HASHES = {'product.php': ('b17a178e4c8e32ce2c37aae7cb9ddf1ee34230ad6012e1ec2b3abeee90b45336', 'cbfbccac53984a56b6334f82dd75521fb26f4c402a3ea76331c42bfb9f5fb752'), 'cart.php': ('25a6ab74534ce92ddceeb49343024c845f4f940c9322a9be46a00f51aea888fd', 'e3c6f6ee0b91ed5c849ef38bb314abbcdb69cbfef5bcb70bdb58c124495f3d60')}
COPIES = {'product.php': [('Free shipping to continental US', 'Free shipping · Lower 48 + DC'), ('This item qualifies for free shipping to continental US addresses. The $0 shipping option appears during checkout after an eligible address is entered.', 'This item qualifies for free shipping to eligible addresses in the 48 contiguous states and Washington, DC. Enter your address at checkout to see the $0 option.'), ('Enter city, state, and ZIP to check estimated shipping or continental US free-shipping eligibility.', 'Enter your city, state, and ZIP to estimate shipping and check whether your address qualifies for free shipping.')], 'cart.php': [('Free shipping eligible for continental US addresses', 'Free shipping eligible in the 48 contiguous states and Washington, DC')]}

# Later committed non-heading updates. Reverse only the exact known bytes
# for historical controls; runtime browser fixtures still use current source.
LATER_HEADING_BYTES = {
    'cart.php': ('25a6ab74534ce92ddceeb49343024c845f4f940c9322a9be46a00f51aea888fd', '3a0582b94aced2bae6000b3de9ca713efda19ab8abc217e6fdd819116211c46f', (
        (b'                        <h2 id="email-cart-heading" class="h6 fw-bold">Not ready to check out?</h2>\n                        <p class="small text-muted">Save a link to these parts so you can return later.</p>\n                        <form data-email-cart method="post">\n                            <p data-growth-unavailable class="small text-muted">This form requires JavaScript. If it stays unavailable, reload the page.</p>\n                            <fieldset data-growth-controls disabled class="border-0 p-0 m-0 w-100">\n                            <label class="form-label small" for="cart-save-email">Email address</label>\n                            <input id="cart-save-email" name="email" type="email" autocomplete="email" maxlength="254" required class="form-control mb-2">\n                            <div class="form-check mb-3"><input id="cart-save-consent" name="consent" type="checkbox" required class="form-check-input"><label for="cart-save-consent" class="form-check-label small">Email me this cart and one reminder if I don\xe2\x80\x99t check out. This does not sign me up for marketing emails.</label></div>\n                            <button type="submit" class="btn btn-outline-danger w-100">Email my cart</button>\n                            </fieldset>\n                            <p data-growth-status class="small mt-2 mb-0" role="status" aria-live="polite"></p>\n                        </form>\n',
         b'                        <h2 id="email-cart-heading" class="h6 fw-bold">Not ready to check out?</h2>\n                        <p class="small text-muted">Save a link to these parts so you can return later.</p>\n                        <form data-email-cart>\n                            <label class="form-label small" for="cart-save-email">Email address</label>\n                            <input id="cart-save-email" name="email" type="email" autocomplete="email" maxlength="254" required class="form-control mb-2">\n                            <div class="form-check mb-3"><input id="cart-save-consent" name="consent" type="checkbox" required class="form-check-input"><label for="cart-save-consent" class="form-check-label small">Email me this cart and one reminder if I don\xe2\x80\x99t check out. This does not sign me up for marketing emails.</label></div>\n                            <button type="submit" class="btn btn-outline-danger w-100">Email my cart</button>\n                            <p data-growth-status class="small mt-2 mb-0" role="status" aria-live="polite"></p>\n                        </form>\n'),
    )),
    'includes/footer.php': ('6033339dccfe08e4117c25df9b567923c8baa3822285d1b65dd1a8b395bbf697', '63477a16927f15535b6f1208b3dff2baeb345be15cce52b5eae61b65e26a61b1', (
        (b'            <div class="row g-4 align-items-center">\n                <div class="col-lg-5"><h2 id="newsletter-heading" class="h4 fw-bold">Find your next part.</h2><p class="text-muted mb-0">Get new arrivals and offers from Flip and Strip in your inbox.</p></div>\n                <div class="col-lg-7"><form data-newsletter-signup method="post">\n                            <p data-growth-unavailable class="small text-muted">This form requires JavaScript. If it stays unavailable, reload the page.</p>\n                            <fieldset data-growth-controls disabled class="border-0 p-0 m-0 w-100">\n                    <label for="newsletter-email" class="form-label">Email address</label>\n                    <div class="d-flex flex-column flex-sm-row gap-2"><input id="newsletter-email" name="email" type="email" autocomplete="email" maxlength="254" required class="form-control"><button type="submit" class="btn btn-danger text-nowrap">Sign up</button></div>\n                    <div class="form-check mt-3"><input id="newsletter-consent" name="consent" type="checkbox" class="form-check-input" required><label for="newsletter-consent" class="form-check-label small">Email me new arrivals and offers from Flip and Strip. I can unsubscribe anytime.</label></div>\n                    </fieldset>\n                            <p data-growth-status class="small mt-2 mb-0" role="status" aria-live="polite"></p>\n                </form></div>\n            </div>\n',
         b'            <div class="row g-4 align-items-center">\n                <div class="col-lg-5"><h2 id="newsletter-heading" class="h4 fw-bold">Find your next part.</h2><p class="text-muted mb-0">Get new arrivals and offers from Flip and Strip in your inbox.</p></div>\n                <div class="col-lg-7"><form data-newsletter-signup>\n                    <label for="newsletter-email" class="form-label">Email address</label>\n                    <div class="d-flex flex-column flex-sm-row gap-2"><input id="newsletter-email" name="email" type="email" autocomplete="email" maxlength="254" required class="form-control"><button type="submit" class="btn btn-danger text-nowrap">Sign up</button></div>\n                    <div class="form-check mt-3"><input id="newsletter-consent" name="consent" type="checkbox" class="form-check-input" required><label for="newsletter-consent" class="form-check-label small">Email me new arrivals and offers from Flip and Strip. I can unsubscribe anytime.</label></div>\n                    <p data-growth-status class="small mt-2 mb-0" role="status" aria-live="polite"></p>\n                </form></div>\n            </div>\n'),
        (b'<script src="/public/js/address-autofill.js?v=<?php echo filemtime(__DIR__ . \'/../public/js/address-autofill.js\'); ?>"></script>\n<script src="/public/js/main.js?v=<?php echo filemtime(__DIR__ . \'/../public/js/main.js\'); ?>"></script>\n<script src="/public/js/growth.js?v=20261121-form-ready"></script>\n    <!-- Animation & UX Enhancement JS -->\n    <script src="/public/js/animations.js?v=<?php echo filemtime(__DIR__ . \'/../public/js/animations.js\'); ?>"></script>\n',
         b'<script src="/public/js/address-autofill.js?v=<?php echo filemtime(__DIR__ . \'/../public/js/address-autofill.js\'); ?>"></script>\n<script src="/public/js/main.js?v=<?php echo filemtime(__DIR__ . \'/../public/js/main.js\'); ?>"></script>\n<script src="/public/js/growth.js?v=20260930-1"></script>\n    <!-- Animation & UX Enhancement JS -->\n    <script src="/public/js/animations.js?v=<?php echo filemtime(__DIR__ . \'/../public/js/animations.js\'); ?>"></script>\n'),
    )),
    'products.php': ('bea9dc98c5536124c9030d27cf9f8f89b2025337783fe14c2cb56d82847278f3', 'cdf7ef79a6dbd4bb63e738148d8c34d45112f4aaa52b79932e3acf7bb0af7dc5', (
        (b"}\n\nfunction renderSavedSearches(searches) {\n    const container = document.getElementById('savedSearches');\n    if (!container) return;\n\n    searches ??= getSavedSearches();\n    container.textContent = '';\n\n",
         b"}\n\nfunction renderSavedSearches() {\n    const container = document.getElementById('savedSearches');\n    if (!container) return;\n\n    const searches = getSavedSearches();\n    container.textContent = '';\n\n"),
        (b"    });\n}\n\nconst pendingSavedSearchRefresh = new WeakSet();\nfunction refreshSavedSearches() {\n    const container = document.getElementById('savedSearches');\n    if (!container) return;\n    if (container.contains(document.activeElement)) {\n        pendingSavedSearchRefresh.add(container);\n        return;\n    }\n    pendingSavedSearchRefresh.delete(container);\n    const searches = getSavedSearches(true);\n    if (searches !== null) renderSavedSearches(searches);\n}\n\nwindow.addEventListener('storage', event => {\n    if (event.key !== null && event.key !== savedSearchStorageKey) return;\n    try {\n        if (event.storageArea !== localStorage) return;\n    } catch {\n        return;\n    }\n    refreshSavedSearches();\n});\n\nwindow.addEventListener('pageshow', event => {\n    if (event.persisted) refreshSavedSearches();\n});\n\ndocument.addEventListener('focusout', event => {\n    const container = document.getElementById('savedSearches');\n    if (!container || !pendingSavedSearchRefresh.has(container) ||\n        !container.contains(event.target) || container.contains(event.relatedTarget)) return;\n    // Let focus settle, then discard work for a list replaced by an AJAX response.\n    setTimeout(() => {\n        if (container === document.getElementById('savedSearches') && pendingSavedSearchRefresh.has(container)) {\n            refreshSavedSearches();\n        }\n    }, 0);\n});\n\ndocument.addEventListener('click', event => {\n",
         b"    });\n}\n\ndocument.addEventListener('click', event => {\n"),
        (b"    }\n});\n\nlet savedSearchNotifyReady = false;\nfunction enableSavedSearchNotifyForms(root = document) {\n    if (!savedSearchNotifyReady) return;\n    root.querySelectorAll('[data-saved-search-notify]').forEach(form => {\n        const fields = form.querySelector('[data-saved-search-fields]');\n        const notice = form.querySelector('.saved-search-notify-unavailable');\n        if (fields) fields.disabled = false;\n        if (notice) notice.hidden = true;\n    });\n}\n\ndocument.addEventListener('submit', async event => {\n",
         b"    }\n});\n\ndocument.addEventListener('submit', async event => {\n"),
        (b'    }\n});\n\n// The delegated submit handler must exist before either entry path is enabled.\nsavedSearchNotifyReady = true;\nenableSavedSearchNotifyForms();\n\n// AJAX category filtering\n',
         b'    }\n});\n\n// AJAX category filtering\n'),
        (b"        if (controller !== catalogRequestController) return;\n        content.innerHTML = data.html;\n        enableSavedSearchNotifyForms(content);\n        content.querySelectorAll('[data-aos]').forEach(el => {\n            ['data-aos','data-aos-delay','data-aos-duration','data-aos-offset'].forEach(attr => el.removeAttribute(attr));\n",
         b"        if (controller !== catalogRequestController) return;\n        content.innerHTML = data.html;\n        content.querySelectorAll('[data-aos]').forEach(el => {\n            ['data-aos','data-aos-delay','data-aos-duration','data-aos-offset'].forEach(attr => el.removeAttribute(attr));\n"),
    )),
}


# Exact Manuals navigation addition from e34543c6a124. Remove it only for
# historical heading comparisons, never from the runtime browser candidate.
MANUALS_FOOTER_SHA256 = '8e298d1f8dc9aa3662cdf2505b0ebe4eea637b2dd0a6b48760570b9e5d6f36f8'
MANUALS_FOOTER_LINE = b'                        <li><a href="/manuals/" class="text-white-50 text-decoration-none">Manuals</a></li>\n'

# Exact support address presentation; historic heading comparisons stay pinned.
SUPPORT_FOOTER_SHA256 = '107cb2e6c39757d0033a5c40505a543f8b498a7bdb593d936ed263880b1951b8'
SUPPORT_FOOTER_OLD = b'FLIPANDSTRIPCYCLES@GMAIL.COM'
SUPPORT_FOOTER_NEW = b'support@flipandstrip.com'

def restore_pre_public_support_footer(data):
    if hashlib.sha256(data).hexdigest() != SUPPORT_FOOTER_SHA256 or data.count(SUPPORT_FOOTER_NEW) != 2:
        raise ValueError('Exact reviewed public support footer required')
    prior = data.replace(SUPPORT_FOOTER_NEW, SUPPORT_FOOTER_OLD)
    if hashlib.sha256(prior).hexdigest() != MANUALS_FOOTER_SHA256:
        raise ValueError('Public support footer restoration must equal exact preimage')
    return prior


def later_heading_preimage(path, data):
    if path == 'includes/footer.php' and hashlib.sha256(data).hexdigest() == SUPPORT_FOOTER_SHA256:
        data = restore_pre_public_support_footer(data)
    if path == 'includes/footer.php' and hashlib.sha256(data).hexdigest() == MANUALS_FOOTER_SHA256:
        if data.count(MANUALS_FOOTER_LINE) != 1:
            raise ValueError('Exact Manuals footer anchor required')
        data = data.replace(MANUALS_FOOTER_LINE, b'', 1)
        if hashlib.sha256(data).hexdigest() != LATER_HEADING_BYTES[path][1]:
            raise ValueError('Exact pre-Manuals footer required')
    pins = LATER_HEADING_BYTES.get(path)
    if pins is None or hashlib.sha256(data).hexdigest() != pins[1]:
        return data
    for current, prior in pins[2]:
        if data.count(current) != 1:
            raise ValueError('Exact later heading anchor required: ' + path)
        data = data.replace(current, prior, 1)
    if hashlib.sha256(data).hexdigest() != pins[0]:
        raise ValueError('Exact later heading preimage required: ' + path)
    return data


def restore(path, data):
    if path == "cart.php":
        data = later_heading_preimage(path, data)
    pins = HASHES.get(path)
    if pins is None or hashlib.sha256(data).hexdigest() != pins[0]:
        return data
    restored = data
    for old, new in COPIES[path]:
        old, new = old.encode(), new.encode()
        if restored.count(new) != 1:
            raise ValueError('Exact shipping copy anchor required: ' + path)
        restored = restored.replace(new, old, 1)
    if hashlib.sha256(restored).hexdigest() != pins[1]:
        raise ValueError('Shipping copy restoration must equal exact preimage: ' + path)
    return restored
