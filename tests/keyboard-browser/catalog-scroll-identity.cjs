'use strict';
// Exact CSS-only control. Never accepts a near match or rewrites another asset.
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const BEFORE = 'a93225a27b120a97b80fcedb5537d1c033e1214024388721096b3ac6105682b5';
const AFTER = 'e95cade954370b5b003f4d7d863135c4920eb81ef8b582fb76c8c22d955c6ca3';
const BEFORE_WITH_NAVBAR_PALETTE = '7265e9beb0f1eff75e157d1ed1efb1022bf5af2d0a29a4be9a7cb13537ed2081';
const AFTER_WITH_NAVBAR_PALETTE = '43a2d0ccd6d7a0e2da3fce7bdafb6631237f5b8e76a9be1c0fb5362fd6a918da';
const BEFORE_WITH_SELECT_CONTRAST = '4188686284b8fc362b6c6971d2830a336d4455aacb0904ae504db68ca1e9e6f4';
const AFTER_WITH_SELECT_CONTRAST = 'bc2226c32c3fc011fefd14890c01d2363ec962de3fe74c4f82b48f9081476199';
const BEFORE_WITH_NATIVE_SELECT_FOCUS = '9752f2eb32f1fc5b2bcbc67ae595e8fc5825b312f1e3be019112b1f539ca6c43';
const AFTER_WITH_NATIVE_SELECT_FOCUS = '1ebe616eda6fb25e473ba52afbf2dabe1b64908eb4bd3cde2e0ba84bb8eef3be';
const preimages = new Map([
    [AFTER, BEFORE],
    [AFTER_WITH_NAVBAR_PALETTE, BEFORE_WITH_NAVBAR_PALETTE],
    [AFTER_WITH_SELECT_CONTRAST, BEFORE_WITH_SELECT_CONTRAST],
    [AFTER_WITH_NATIVE_SELECT_FOCUS, BEFORE_WITH_NATIVE_SELECT_FOCUS],
]);
const OLD = '#main-content { scroll-margin-top: 6rem; }';
const NEW = '#main-content, #productsContent { scroll-margin-top: 6rem; }';
const digest = data => crypto.createHash('sha256').update(data).digest('hex');
function baselineCss(data) {
    const before = preimages.get(digest(data));
    assert.ok(before, 'exact reviewed catalog CSS required');
    const text = data.toString('utf8');
    assert.equal(text.split(NEW).length, 2, 'one exact shared offset rule');
    const restored = Buffer.from(text.replace(NEW, OLD));
    assert.equal(digest(restored), before, 'catalog CSS restoration equals exact pinned preimage');
    return restored;
}
module.exports = {BEFORE, AFTER, BEFORE_WITH_NAVBAR_PALETTE, AFTER_WITH_NAVBAR_PALETTE, BEFORE_WITH_SELECT_CONTRAST, AFTER_WITH_SELECT_CONTRAST, BEFORE_WITH_NATIVE_SELECT_FOCUS, AFTER_WITH_NATIVE_SELECT_FOCUS, OLD, NEW, digest, baselineCss};
