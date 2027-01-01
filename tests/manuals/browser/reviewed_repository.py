"""Exact manuals overlay and finite corrections; no network or Git ancestry lookup.

The source manifest is the existing, independently reviewed policy root. It does
not hash itself. Its finite key/status schema is checked here; it is NOT proof
against arbitrary edits to this verifier or the reviewed workflow/policy files.
"""
from pathlib import Path
import hashlib
import json
import re
import subprocess
import sys
sys.dont_write_bytecode = True

MAIN = '6993209ba92dbe77c36e3a61ba7146bf2d2db236'
MAIN_TREE = '8fdf7f25f130ddbda16d7b27ecc90fb6c7699345'
MANUALS = 'b99c463f31210413562efdef3e729383c30436a8'
MANUALS_TREE = 'b4bd3e1baa9980ed97cc5198290dcec514e8c7c4'
# Already merged on main after the historical catalog baseline; no new runtime edits.
HISTORICAL_MAIN = {
    'docs/reviewed-product-facts.md': 'e4f740df5b1578a80d257e0d8deac934bdee88f0',
    'src/utils/ReviewedProductFacts.php': 'af5c5e4b277dd3005e825ec0f384756ed9441637',
    'tests/rotor-reviewed-facts-test.php': None,
}
INTEGRATED_MAIN = '73ad3d987a971ee99c36b6aeaddd9cf1ae0684e5'
INTEGRATED_MAIN_TREE = 'b1626db71e9f668b3cdd13a2a41bcf74fa452f10'
MANIFEST = 'tests/manuals/browser/source-manifest.json'
INVENTORY = 'tests/manuals/browser/reviewed-repository.json'
# Exact finite names. A/M is relative to main, not the b99 snapshot.
ANALYTICS_BLOB = 'ab6e86db443145db471f7297cb7c9d86c91e8838'
ANALYTICS_TEST_BLOB = 'f667e88ea1b2ebd9340fdc2ef6a831606a9663eb'
GALLERY_FOCUS_BLOB = 'f0261fb7c43544d14881b7cc952e28d7176267f3'
COMPATIBILITY = {
    'product.php': 'M',
    'tests/keyboard-browser/heading-unit-test.py': 'M',
    'tests/keyboard-browser/email-restore.cjs': 'M',
    'tests/keyboard-browser/shipping_identity.py': 'A',
    'tests/keyboard-browser/shipping-identity-test.py': 'A',
    'tests/keyboard-browser/storage-unavailable.cjs': 'M',
    'tests/keyboard-browser/malformed-hydration.cjs': 'M',
    # Menu visibility and keyboard focus after leaving the compact navigation.
    'public/css/style.css': 'M',
    'tests/keyboard-browser/navbar.cjs': 'M',
    # Responsive homepage branding and the offline browser fixture that renders it.
    'index.php': 'M',
    'public/images/hero-image-300.webp': 'A',
    'public/images/hero-image-600.webp': 'A',
    'public/images/hero-image-900.webp': 'A',
    'tests/homepage-visual/prepare-fixture.py': 'M',
    'tests/homepage-visual/check-layout.cjs': 'M',
    'tests/analytics-link-classification-test.cjs': 'A',
    'public/js/analytics.js': 'M',
    # Saved-search capture and the two catalog notification renderers.
    'api/products.php': 'M',
    'api/saved-search.php': 'M',
    'includes/saved-search-notify-form.php': 'A',
    'products.php': 'M',
    'src/utils/SavedSearchCapture.php': 'M',
    'tests/catalog-heading-identity-test.py': 'A',
    'tests/catalog-focus-restoration-test.cjs': 'A',
    'tests/catalog-loader-lifecycle-test.cjs': 'M',
    'tests/form-input-shape-test.php': 'M',
    'tests/saved-search-capture-test.php': 'A',
    'admin/sale.php': 'M',
    'tests/sale-schedule-http-test.py': 'A',
    # Exact checkout discount row presentation and lifecycle regression.
    'checkout.php': 'M',
    'tests/checkout-coupon-lifecycle-test.cjs': 'A',
    'tests/cart-malformed-hydration-test.cjs': 'M',
    'tests/keyboard-browser/shipping-identity-test.py': 'A',
    # Reviewed banner UTC input and countdown presentation.
    'admin/banners.php': 'M',
    'includes/header.php': 'M',
    'src/utils/Timezone.php': 'M',
    # Exact reminder generation runtime and disposable regression overlay.
    'src/marketing/Growth.php': 'M',
    'tests/growth-generation-test.py': 'A',
    'tests/fixtures/growth-generation/race.php': 'A',
    'tests/fixtures/growth-generation/same-second.php': 'A',
    'tests/fixtures/growth-generation/payload.php': 'A',
    'tests/fixtures/growth-generation/legacy.php': 'A',
    'tests/fixtures/growth-generation/tokens.php': 'A',
    '.github/workflows/admin-product-acceptance.yml': 'M',
    '.github/workflows/keyboard-browser.yml': 'M',
    '.github/workflows/manual-reader-browser.yml': 'A',
    'tests/admin-product-browser/run.py': 'M',
    'tests/admin-product-browser/guard-test.py': 'M',
    'tests/keyboard-browser/heading_runner.py': 'M',
    'tests/keyboard-browser/catalog-scroll-guard-test.py': 'M',
    MANIFEST: 'A',
    INVENTORY: 'A',
    'tests/manuals/browser/fullsite-pins.json': 'A',
    'tests/manuals/browser/prepare-fullsite.py': 'A',
    'tests/manuals/browser/fullsite-check.cjs': 'A',
    'tests/manuals/browser/reviewed_repository.py': 'A',
    'tests/manuals/browser/repository-compatibility-test.py': 'A',
    'docs/manuals-whole-repository-gates.md': 'A',
    # Finite reviewed motion/geometry corrections; all other b99 runtime pins stay immutable.
    'includes/manual-reader.php': 'A',
    'public/js/manual-reader-loader.mjs': 'A',
    'public/js/manual-reader.mjs': 'A',
    'tests/manuals/reader-canvas-lifecycle-test.cjs': 'A',
    'tests/manuals/browser/check.cjs': 'A',
    'docs/manuals-motion-interruption.md': 'A',
    'docs/manuals-resize-navigation.md': 'A',
}


# Exact already-merged main drift and finite large-original changes.
# Bind preimages and postimages without admitting other repository changes.
LATER_MAIN = {
    'src/showcase/ShowcasePrivateStorage.php': ('c44232b3d534c8fbf72a5062954068e8cdd370d8', '66bbc26bf90b2ed535ede1d780609cadf9ef75ee'),
    'src/showcase/ShowcaseRepository.php': ('3e8071604930961a468072b78534456b5701d87d', '3a25e4bb80a40b3e9adf55953268b059b5084009'),
    'tests/manuals/browser/stage-diagnostics-test.py': ('20ab86f15ab6cee09e61d5c473b01022a1faf325', 'ad234b84b078b9d042872aaf2a4d9a462b9ab0e2'),
    'tests/manuals/browser/prepare.py': ('2a739976b909c86d06c7c9dd4f45fbc19af5888a', '6c23414b35dcdc3e17e152bd777848371fca5e9e'),
    'tests/manuals/browser/fixture-check.py': ('870fd6234b303c64166842aef2a7c0a4640c6a2e', '24911426c4600199c9a4bce82e54d1d1a12aac47'),
    'tests/manuals/browser/check.cjs': ('41df685d28f55d3a59c6e7fbe18d72f5d1a82f13', 'd204c4cc71a3c4f01c836489d7fa4c14afecd7c8'),
    'tests/manuals/range-http-test.py': ('47179b700a0b9e849b230943aab11cdd11833820', 'b09429af68a27146758caf145eb4e465d92531c8'),
    'tests/manuals/open-basedir-test.py': ('d11b25ea2f0910174e03ab979617bf0e7d991657', '9467e4707fb093aad4b75617822ecd02733a2e2b'),
    'tests/manuals/http-test.py': ('6f567d8620ed5539b3695aa0d530d58a5260b3df', '42183f78ac71c7487c0010fa64a32cad6b759368'),
    'tests/manuals/browser/fullsite-check.cjs': ('a25a99400363dbce57c18e534021feac78d6fb31', '00a7683b59282a607981511f4e9b7650e72b346a'),
    '.github/workflows/manual-reader-browser.yml': ('986e6e55c67549df3308c5487d4fc81674683d4e', '27b8195ed6cbf089026ee9b239a523b949ecd982'),
    'tests/stale-inventory-csrf-http-test.py': ('b8026c225f21bd37615fc9ef939c96dfdfc81c63', '101597374abaf14b8c8a5c2622aa84a6caa4a4e8'),
    'tests/manuals/prepare-fixture.py': ('855b98ba3e76c549bcd18489db8478d24d053d1b', '57c0cd9c2e2c3607c4048029df876b727f1b9486'),
    'tests/banner-input-validation-http-test.py': ('6c8e5274bce727af794fdfbf21d7f17afa995139', '49eebfdf3c8e0b4ed3afcd36b59f03efd4e52a5f'),
    'tests/banner-csrf-http-test.py': ('d7ae700887e1daaf0fc57518f4bdd24606024c33', '8d70e566e3aa971282d3204602438b9bd8779065'),
    'admin/coupons.php': ('d6648193b2b05bf7f1d4affbe3b6160df9d00098', '09d9f00f5203a60b8ed3cb7b08c0bc5c8fd38483'),
    'admin/index.php': ('3fb458f334bbfb4871587d2968af2a8409279ced', '0c2ff5ab648c104ffd94db81af57e7fad72759e5'),
    'admin/manuals-file.php': ('70b402c0330625fe7a250c81bf3b8e5ef2c3a505', 'f8f5485bfd210537c5d8da6836edbf364fa1bc19'),
    'admin/shipping-label-cancel.php': ('2185ae5fb6438bf9b4d3863633f013f560ded8b2', '47f2679973c8ac1976bbae6c9eee18f493d9f7a5'),
    'admin/shipping-label.php': ('81cfb0124df67a7c7c767dc46ea985cf3a9f8943', '546b8c1dda80385617bb641110bd86e9da2b5c4a'),
    'admin/shipping-notification.php': ('b8273e62e924979798939f4248557877b763ae00', '305a986ec67434518d20b4f7c457ed421dd67c5f'),
    'admin/shipping-operations.php': ('cc47b79f87f8890c1c86f45ada5d33fa06ff5989', 'c3d4cf7a7abb3c1957d4a4bd18371da8050cfc93'),
    'admin/stale-inventory.php': ('484b9a5c65d167b342e7eecc81591adadba43b01', 'b5d10aebb52ea79866b2a5ba1b6b03e41887d90a'),
    'build_manual.py': (None, 'c607af7906dbe73703d34c4df6a2f456438bbc9f'),
    'docs/manuals-prepared-preview.md': (None, '87c658503b5f2c7465e038a432d51cf9d63c09c7'),
    'docs/manuals-view-text.md': (None, 'e0fdc99a6b476084eda3822886ae1e40917ce919'),
    'extend_manual.py': (None, '459c8f3d7458ea28cb2e1e45df7b40b0ca581055'),
    'manuals/file.php': ('a90a4cf12ea4183483dc71c39ffae1aedba37de4', '766ebe64c57645e7606d612abebb5bc860e96231'),
    'manuals/index.php': ('f61c4f09d7ad325785c9e7ca5eb7ab8f16fb6cf1', '8d183d3340c04184f4d54d2903306d6c4d16fdce'),
    'manuals/page.php': (None, 'f9f4cf18af453e189620f9cc8bcdb413a36cbeb6'),
    'manuals/text.php': (None, '212011566bcaa01a517cff88734ed9d3b1c82b11'),
    'manuals/view-manifest.php': (None, '8d850264d7b7da750885f60a20995cd8352da0dc'),
    'ohiolink-finding-aid.html': (None, '39358586a65e8c5ac25ec84176b4bf75162cf002'),
    'public/css/manuals.css': ('48919a7182e948cf104f4c0566b1bbcb24c9905a', 'f7cb8a55dab027bb654d0bde5326aa02e50a232a'),
    'public/js/manual-view-source.mjs': (None, 'b8ade9f278b3d89642dda4e124d25763a50d4da8'),
    'public/js/timezone.js': ('789840c70d84c0486a86ebe4a03a4684184d42bc', 'ccf0ea478775f5949c148aa7a9bec69e646238d3'),
    'scripts/manuals-index-preview.py': (None, '8636fdaf1db003770c23a1d8c1a4902f10728c8a'),
    'scripts/manuals-prepared-preview.php': (None, '8378d746563121fba318af6bea4657d9f11ecde8'),
    'scripts/manuals-reviewed-text.php': (None, '0d3be658130738f24903f9f90168ff47039a53f7'),
    'scripts/manuals-view-pages-requirements.txt': (None, '584de38393ade642ea71b01aadc4baf728bf0bde'),
    'scripts/manuals-view-pages.py': (None, '1f64828c39370369a6452661bfd38cd98c0a032d'),
    'src/manuals/ManualPreparedPreview.php': (None, 'aa96b2bb380fc202a9f3ca6924ab20feb8b6badc'),
    'src/manuals/ReviewedViewText.php': (None, '8823e90b4a7abf3fc766616d136f5fe3ac350bac'),
    'src/manuals/ViewPages.php': (None, '459403c02e89bb11a58e2ade6554104145410013'),
    'src/manuals/bootstrap.php': ('8d973edd1906d3b3cd9182311ebf506db68510b8', 'f73bd9c1a2b41a7eeefc99539a91bf56dd2385d5'),
    'src/manuals/view-http.php': (None, 'd39e8e8bcd743476e5e16e1bcdd78d3891929858'),
    'src/models/Coupon.php': ('bb899ad8a612b4c38fd0d18c72339123d57105d8', 'bcc251c5527695e0bd6ab2c3723e2c12be8f6778'),
    'tests/manuals/prepared-preview-http-test.py': (None, '1d688b72ec28ab195ad71febdf877f2fd18f0cec'),
    'tests/manuals/prepared-preview-test.php': (None, '0b71a94fc3b4e56d4889140fafe0069702be7beb'),
    'tests/manuals/reader-failure-test.cjs': ('a613eddca43df4163c6d446b39bac2c9d8eb1948', 'd75e11c08224a3c129b64fa99dee4608139970d8'),
    'tests/manuals/reader-input-race-test.cjs': ('c68e8c1e0f9a8dfbb98eaed1905e522318ee8b33', 'ae11016fcaf5bd621a7572006525a5499b30a14f'),
    'tests/manuals/reader-lazy-text-race-test.cjs': ('12b186c08cefb00cd32e9c3780c6a0c40a3004a7', 'aa5269b0662828c821f8835c90f2f3f6d88d531e'),
    'tests/manuals/reader-lazy-text-test.cjs': ('24e854c0ddbcd562a3188f9ac5943ff4332638c0', '550e3a333312a757832c13e7afe2ecf75f411ad6'),
    'tests/manuals/reader-lifecycle-test.cjs': ('12403bacd9d2f7f27696a6abeec058af68f0dad6', 'efd4543d90291a4577ffb3a677967a17f760e5ed'),
    'tests/manuals/reader-load-control-test.cjs': ('0ca1ed4c61a38e1418c6e84b865105cebef6c397', 'dbf0c3baf6d62ad5f82efa5f0d9d07928461fe81'),
    'tests/manuals/reader-outline-integration.cjs': ('e1bdc85e185e961657eefbd93d58dc53a8491319', '5275319048f045ea8bfdc101d083d84922aab5b6'),
    'tests/manuals/reader-page-resources-integration.cjs': ('f9f920b57ceab8d7efcaede9d2c9f7341a031763', '8971a535efec772e427a6e3733815feb199684b6'),
    'tests/manuals/reader-pending-load-test.cjs': ('ffc531ae3de71bcc7d068d69bc5be9d35f3cc6f7', '61c404f7c0dbd6567a41052e76950c65ef780312'),
    'tests/manuals/reader-search-focus-test.cjs': ('64fc71e2a23a3d1848a6852c4b00e11518c65c60', 'f2182c97697dc37a116f5ffa08205ac612d3017b'),
    'tests/manuals/reader-search-test.cjs': ('96a2edb5f3f46e39a88a3e6e0d57c819a42f56a2', '906e6472b6f829992f5736c2134ea9f7ee237ac9'),
    'tests/manuals/reader-search-yield-test.cjs': ('64a37f21864a4897b508134f26ac35134ea82d3b', '8ca67467908ff7939906c08b15e36c7e1369dbba'),
    'tests/manuals/reader-text-dedup-test.cjs': ('3670f669ffad652e02680647c7b3c8201414ef84', '2557b52da307d78a0a2e2f50154c979b0ad46267'),
    'tests/manuals/swipe-ownership-test.cjs': ('e6fa1bbdf9ad431a5cd0f5bf246a91ba5b8b147d', '386c3da7680273c4acb8ca30ded7c933d0c3dd08'),
    'tests/manuals/view-pages-storage-test.php': (None, '75fcbdad9e5c72a52d1fee829688703366713355'),
    'tests/manuals/view-pages-writer-test.py': (None, '550e6c53ebd86c78ac78c0d5b288bd4f6a475f41'),
    'tests/manuals/view-text-http-test.py': (None, '34ff0b5af1b85b849f878a46f3a7e7120a4badee'),
    'tests/manuals/view-text-reader-test.cjs': (None, '661680efa3bb94b887a344a4e8e68547f9caa17f'),
    'tests/manuals/view-text-source-test.mjs': (None, '413b77b33a7dbc3e69e27709ed79ac70d1833c85'),
    'tests/manuals/view-text-test.php': (None, 'fe618667ee78882fbb84b5a025948d7842f5618c'),
    'admin/growth.php': ('8f88313f57559cf42dd9d7d24f97add0a96f4266', '4012d5ca71266c99012dceaa97f3aa2e92275c2c'),
    'admin/merchant-feed-health.php': ('e3e6ec6ac3b9fb9f5945c65b3c69744ffa4e4bc8', 'acf76cfa8c3f77b18b9a1188bd15238129e0572d'),
    'admin/product-content.php': ('c162e2c4d39e9b04ec0a9876e15006a3ff341e22', 'ff517418713a330c9ff72db3c8094e4d645f16ff'),
    'admin/purgestore.php': ('36f6d450157a9f68ceee971cb5e9da705bd0dbac', 'fff83e6f5ccc4b5cc1d892c036812d8696f757c5'),
    'admin/pwa-test.php': ('e6cc7d43f6cda322c605dc4717ff2d49d8d900db', '01ac9c3bd11fdcc32af588c0cc7cecadc2c0309a'),
    'cart.php': ('badbd6ca9a53fef9672b0cf8b0ec6a2122c46aac', 'd78ea31930a80ba5ca0550615455b36a6ebeb5b7'),
    'docs/responsive-images.md': ('545e71d7f86cfbae1c8782f029fa4432c36d2924', 'f70d4da75f076c9ffd158dc088ac7f5701414f66'),
    'docs/showcase-admin-entry.md': ('2865f31d095f572767209c97361afc8f4e5518a1', 'c806bb09e6d44d7895032e7cbba020eaa3ef4b44'),
    'includes/footer.php': ('2ad0d3cb8581fc09e71d307650606149c6dc7009', 'b7411913d6ab4c9b52879a9dd7d3b56f2f534f41'),
    'includes/saved-search-notify-form.php': ('75a773af8dc82988be07246c5da2e30f98d49cdf', 'deb44574a38184bd534834bac99ee5c72e176a43'),
    'products.php': ('655e3bca25ad5e8ef5b28a357c1c40dabef68ca6', '8e66e1bbfd33ebb7de23566de02de128c9bdb2d8'),
    'public/js/growth.js': ('1c84708e8cc8cf021f943f8c6f17b537d2eb2692', '4d9012c4bb69c23c370f29ffc6f4b3a737ec0882'),
    'src/integrations/EbayAPI.php': ('0fcf9c088e4ed6c12c98b2021273a1f66de47cf7', 'cbde6d9aca411165911509008e0225823aab680f'),
    'src/utils/ImportedImage.php': ('802a203112acd7caaa2fc0a7ef13d051fb843fb4', 'a8a5a33cc6e57936a4a642335f66bb3442f74b7a'),
    'src/utils/MerchantFeedBuilder.php': ('96f08ce3b940bae904326eacd4318040ff551804', '0753b18332f4333439cd467589e65befdd562493'),
    'src/utils/merchant-feed-gallery-rules.php': (None, 'e25b59fea01ecee296929a91ac680578e899e8ac'),
    'src/utils/merchant-feed-image-pairs.php': (None, 'aac488d12c30073bbb3ef99f3e998d4a1a3c7899'),
    'tests/merchant-feed-image-test.php': (None, 'e96d11ee161a9220f9e170564fdd1c3daa84c0b2'),
    'tests/remote-image-http-test.py': ('9cab467c5e8a0967a68f18a1c34bd097a5ec9ac3', '29064df9d14db377e54f62f0b547d6041f5f7b5c'),
    'tests/saved-search-rendering-test.cjs': ('afb8575f7ed86101a96f510526863c210622941d', 'a8e6b7b54e07400dae94cbba56c82eb35108d3c0'),
    # Large-original work and already-merged #201/#202 paths.
    'admin/manuals-preview.php': ('ba32474c66f5eb089b10d01db6a49a7af5ed8f22', '436e330b4451a7dd71afc0054d63733dfcfb056a'),
    'docs/manuals-range-delivery.md': ('649d61ac090e1b6da026bc08e5952d2309875c21', '100741ab90d3fb409577619da86fadf5e27a347a'),
    'docs/manuals-system.md': ('c5803c876228c960da9c86211ec5271982f28bfc', 'e326599281796ed1d182ed8abf07291f50def790'),
    'includes/manual-reader.php': ('b95a0f122c019bc55ad0f1cf0eb428c21a914dc4', '5e1c348451e4d14890c10b8d98fdb11eaa301d66'),
    'manuals/view.php': ('b83035ef391273a900307a866b6dc565a5615922', '89082fa506c81d5288d03ed4e02013c4366f1ee3'),
    'public/js/manual-reader-loader.mjs': ('ea718a243941705dc65021b03e9c3474fd33593d', 'a80d98730896389c9f05952d7d80c434254a8c28'),
    'public/js/manual-reader.mjs': ('fbc1c8c880c2d999304995cdcdf86f885eb91be0', '1067977b6293b805d4cde1790e266fa0198fd1b3'),
    'scripts/confirmation-scheduler.php': (None, '0772696f4f1e75d5201e9c089dfb60663e9b07cb'),
    'src/manuals/.htaccess': (None, '187c2bd4dbefc0582fe860cd45a0756c6965adf7'),
    'src/manuals/ManualLibrary.php': ('165487299dd7d6b5685897bc3ca9e26b6d124556', '088bcaba868d4de83f3cfe7ce790e32974bb4e3e'),
    'src/marketing/Growth.php': ('11b42ad23954ae8033b5e855776cb6f04c7b0e59', '00def8c10b170a4634b64d4ddae96f85b71795bc'),
    'tests/growth-test.php': ('eb5a5e7adb9a882b8e3e65a502932cff6e565739', '3837bf9f975079a2e138fa5e40d46f60dad6b1bb'),
    'tests/manuals/browser/run.py': ('237538ca151de6aa4c5a15e13e87a440cc7f3d39', 'f9db72a28833273077e4bb834a93a311621c79c4'),
    'tests/manuals/large-original-browser-test.cjs': (None, '983e50b52b2983a5dba038a1cd1a079173d92716'),
    'tests/manuals/large-original-test.py': (None, 'b1bac6b6825a9e300397b99c7e18e34ddd7f6618'),
    'tests/manuals/range-test.php': ('3c00defd330a8182c2aad84de2d60eba89826111', 'f43aef715ad3427bd89fafc3b33f87a518c2b85a'),
    'tests/manuals/upload-storage-test.php': ('27cecd0cba20de878b2aff7cae45959131c863e0', 'b7972750034798783f49cc7e65bfda5af133e23a'),
}


LARGE_MANUAL_TEST_SOURCES = {
    'tests/manuals/large-original-browser-test.cjs',
    'tests/manuals/large-original-test.py',
}


# Finite reviewed showcase additions. Sparse exclusion is not a source exemption:
# the entire committed tree and all materialized bytes remain verified.
SHOWCASE_ADDITIONS = {
    ".github/workflows/showcase-browser-acceptance.yml": "fc4819ad087bded6ed64ed48dcbf107e878023d4",
    "admin/showcase-detail.php": "e3e0660dd7885224cfcc5c2d8e8bbca6a7c69c2f",
    "admin/showcase-moderate.php": "f20c022785a75e6c88b14bc13bfb0f37978ac8c7",
    "admin/showcase-photo.php": "aedf3092e05da131569208dccfbde0330ceadd7e",
    "admin/showcase-queue.php": "fca6c5004225f27ae9fedd4b296a369c623d37dc",
    "docs/customer-showcase-foundation.md": "9a050fc443ee4d4ee79cf53ba6bc42bc3eda3657",
    "docs/showcase-admin-app-integration.md": "ac4ac824ac94910e80e602a135bea1bb0f74e4d9",
    "docs/showcase-admin-controller.md": "b6d64be901333f9b2c23ce39924cf1c359334be7",
    "docs/showcase-admin-entry.md": "2865f31d095f572767209c97361afc8f4e5518a1",
    "docs/showcase-admin-history-privacy.md": "49233def47db935661ea632788e35f811e46cef5",
    "docs/showcase-admin-runtime.md": "dafe104f3496bcd751bf2b94e767313f3f05c412",
    "docs/showcase-concurrency.md": "100a57a3364589385471d21d8f08b272020e1141",
    "docs/showcase-controller-integration.md": "362cd6f97e00fd69cd693c2c05b82e2b562bc3b6",
    "docs/showcase-gallery-integration.md": "7ec2366f43e5274992cab3c83db42803c77c9876",
    "docs/showcase-intake-application.md": "f57b5bc5b1b1e65cbc9a1daa54f58a6eafe2880d",
    "docs/showcase-intake-revocation.md": "2aa4817de5e80e73e4fbd838e4423dab0f1f3c98",
    "docs/showcase-intake-runtime.md": "2093ca9f0578992bcb24322b1590520a9fd1c6cc",
    "docs/showcase-private-storage.md": "fa64cdb3f56ecee0c428593443b90ac7ddb62aab",
    "docs/showcase-public-controller.md": "018f5fdd964193c7137111c8f2321c43a250ad30",
    "docs/showcase-public-entry.md": "a94a82f2fbff86dcb040cad77ea4fa4a87e40a04",
    "docs/showcase-public-runtime.md": "02b4fa11619965cf6a8acc96f526e0319eb5a650",
    "docs/showcase-rate-admission.md": "5acab5f1cde0abe17af59033a3476712167559ea",
    "docs/showcase-request-integration.md": "1134f59a3f7ee05204b70ef25e49b171e8aaeb4f",
    "docs/showcase-root-route.md": "5d2dc22fc19e43f00c04fd4ca0784f0edc6e671a",
    "docs/showcase-session-integration.md": "1d422bc30773c667c7d13f17615d8ccd4a69ae13",
    "showcase-gallery.php": "9642d4f345ce5f074f8c4d15d6811fee532a0165",
    "showcase-photo.php": "5d83ab87e46ee7df8ea4b4fb8b81b226dffe4acb",
    "showcase.php": "6324d874e18f8a3c9276af822ddc88655c9c95fd",
    "src/showcase/ShowcaseAdminAuthorization.php": "5837374c064563e279551e341f2928481eecdab7",
    "src/showcase/ShowcaseAdminController.php": "2b1002f587be191fa4b6fafb4cebe03f2a01178d",
    "src/showcase/ShowcaseAdminRuntime.php": "3041ef34bbce05134ededdd47a18959c11eccc2d",
    "src/showcase/ShowcaseConcurrency.php": "a523b206945740c641362bc415c45e98144a54cd",
    "src/showcase/ShowcaseForm.php": "83efa24645c830eda3318231212b5ccf7f5f19dc",
    "src/showcase/ShowcaseIntakeApplication.php": "a43dbf83c077e4d6f637dc2a45cf6ff7624b015e",
    "src/showcase/ShowcaseIntakeController.php": "703aa12bdb4a0d33bc116ea6fd8c49319286dee8",
    "src/showcase/ShowcaseIntakeRuntime.php": "87e9322995371480d59e6a0a24cd6a646e39d259",
    "src/showcase/ShowcasePhoto.php": "3f853e102f1e076bc230d0e2dca6fe421d0d64f5",
    "src/showcase/ShowcasePrivateStorage.php": "c44232b3d534c8fbf72a5062954068e8cdd370d8",
    "src/showcase/ShowcasePublicController.php": "767ce1cc768d8d58c44119d5e5d422daf7890024",
    "src/showcase/ShowcasePublicRuntime.php": "a49b4dc7cf64413a74246f6285d9fe0340f35591",
    "src/showcase/ShowcaseRateAdmission.php": "65a16c253b704708fe29f5df42ecead9b25bd15a",
    "src/showcase/ShowcaseRepository.php": "3e8071604930961a468072b78534456b5701d87d",
    "src/showcase/ShowcaseRequest.php": "31fac09cf1d06a6a67e6481dc526d68116a06236",
    "src/showcase/ShowcaseSessionForms.php": "0aea12fbcaf9c67d411e07a2c00dfd0589c7f5e4",
    "src/showcase/ShowcaseSubmission.php": "8656cf609a4de7f9e199fac006f2e8e2605e894c",
    "src/showcase/ShowcaseViews.php": "f9d2518c8c6632c76f0e0bd93e542ea5958e89d2",
    "src/showcase/admin-entry.php": "057507428020bce8add171efd22ef612d3fc7b11",
    "src/showcase/public-entry.php": "664e3ebf79e3ebd9ae6592a0bf9859501e4aa116",
    "tests/fixtures/README.txt": "21ffc13b9129914961ab189ae58f9e518cf3654e",
    "tests/fixtures/admin-auth-main.php": "f387c7c6657d247e0709951b17f5da45f160aa74",
    "tests/showcase-admin-authorization-test.php": "3d5e2584562d634f978c41a00475dd897e29221b",
    "tests/showcase-admin-browser-check.py": "c4226ded4a604fe12313da4b9e2be1b1adc9f8a5",
    "tests/showcase-admin-controller-guard.py": "3132fb5a2231bb190f5987decca26c89e9051a85",
    "tests/showcase-admin-controller-test.php": "ab8c01f97bc5f4ed0c28a264b5532b068568f2ef",
    "tests/showcase-admin-current-app-test.php": "fbb473e9c77301788c7247d0909271d5a7078096",
    "tests/showcase-admin-entry-test.py": "9bd12de17e09434ae27086bc55469e0f27ccaef8",
    "tests/showcase-admin-guard.py": "05325870ca9a1f38dec0f95142122a8d78692006",
    "tests/showcase-admin-http-router.php": "dbfeac586730c20f3b8083aabac741abdc11dff4",
    "tests/showcase-admin-http-test.py": "1b4df03295354ce0ba98a781a2126b23db32827e",
    "tests/showcase-admin-runtime-test.py": "ab71ac93325260c17a2009538015acd954227cb6",
    "tests/showcase-application-guard.py": "7825d99e151ab25e7a1dc5c652577db00fd9404b",
    "tests/showcase-application-http-test.py": "baf09d1879b29b3adbdf953066a56a684145dff8",
    "tests/showcase-application-router.php": "a095d10a44e600d3597415be0f8f7d029b6caa4e",
    "tests/showcase-boundary-test.php": "7cb325c626abf9ebc0ce4289f347c79c058775ae",
    "tests/showcase-concurrency-guard.py": "a3c5484b435be11be708c490c14caccb50918fcd",
    "tests/showcase-concurrency-process-test.py": "bd67022bfb306cc7d5e5d440d06506ec86d9d27d",
    "tests/showcase-concurrency-test.php": "1c71123928fb5672ef6352ed309ccbdfc20af6ec",
    "tests/showcase-controller-guards.py": "d3729fb5418ff6d2be30307c02489babfdc74783",
    "tests/showcase-controller-http-test.py": "db08cbcbd6a7b4a3009632a115579b6155aa92af",
    "tests/showcase-controller-router.php": "6fe244fa658f863c3449bc065dee00f8158045f6",
    "tests/showcase-foundation-test.php": "d4991d94c96427c953c3640110a0836199b51c00",
    "tests/showcase-gallery-guards.py": "8b62f28e863c7699e644d86dde8f490fd59fd75d",
    "tests/showcase-gallery-test.php": "696aeca04b3e934c68d71e9db4d83dcdd533142a",
    "tests/showcase-http-router.php": "3f4e6c5c787a1064210de4187a317702837ac1c2",
    "tests/showcase-http-test.py": "6c5294e418801bb48432ad7095cbb0caf0b69fa4",
    "tests/showcase-intake-revocation-test.php": "2bc3ca742983319fde5646ff680dd94813b15206",
    "tests/showcase-intake-runtime-test.php": "1054056e8978616fca8d0ff1ce4dc79a7b7b7384",
    "tests/showcase-private-storage-guard.py": "5b7459380f8ae0e57823648833e1a4cb2c2ad092",
    "tests/showcase-private-storage-test.php": "4461016145c91b3c159c0497d3b381b2e4fd1191",
    "tests/showcase-public-controller-test.php": "95d31b7f503999cbfe3243e44945709831cc3dcf",
    "tests/showcase-public-entry-test.py": "273d6cce00b1a22262170c03a5de55244e483120",
    "tests/showcase-public-runtime-test.php": "7e3c5325b7c82647d43b37ad79fe2dcf954a5731",
    "tests/showcase-rate-guard.py": "80d694fb7814d7d9924e1702efd4a452f5b5e21b",
    "tests/showcase-rate-test.php": "92398c9ac6d1bae20c12bb85263184d40791197e",
    "tests/showcase-repository-test.php": "50ebb83749778d98c056863a0994d1eb660d4683",
    "tests/showcase-request-test.php": "2eeb2977802a5c27287bdd3a92ec3fb11fb8950f",
    "tests/showcase-root-smoke.py": "099bdf338f864b157c1f1ecd38cc536d3cc48de4",
    "tests/showcase-session-guard.py": "fc40321fcfab476cc4980c669cbc146ce96070d7",
    "tests/showcase-session-http-test.py": "4ad1f8e05ac37ce593977476e9c348e68ff534a7",
    "tests/showcase-session-router.php": "b89b31fb59cfd9d2d5badf2f8931727ca521b16d",
    "tests/showcase-session-test.php": "4d375c3cf0a297433631b5884549ee6b9b20ce64"
}


def require(ok, message):
    if not ok:
        raise RuntimeError(message)


def blob(data):
    return hashlib.sha1(b'blob ' + str(len(data)).encode() + b'\0' + data).hexdigest()


def unique_pairs(pairs):
    result = {}
    for key, value in pairs:
        require(key not in result, 'Duplicate policy key')
        result[key] = value
    return result


def decode(data):
    return json.loads(data, object_pairs_hook=unique_pairs)


def read_regular(root, rel):
    path = root / rel
    require(not Path(rel).is_absolute() and all(p not in ('', '.', '..') for p in rel.split('/')),
            'Unsafe policy path')
    require(path.is_file() and not path.is_symlink() and path.resolve().is_relative_to(root),
            'Missing/nonregular required policy source: ' + rel)
    # Also disallow symlinked ancestors, including links that remain in root.
    require(not any(p.is_symlink() for p in [path, *path.parents] if p != root and root in p.parents),
            'Linked required policy source: ' + rel)
    require(not path.stat().st_mode & 0o111, 'Executable required policy source: ' + rel)
    return path.read_bytes()


def entries_map(entries):
    result = {}
    require(isinstance(entries, list), 'Invalid inventory')
    for row in entries:
        require(set(row) == {'path', 'mode', 'type', 'sha'}, 'Invalid inventory entry keys')
        name = row['path']
        require(isinstance(name, str) and name and not name.startswith('/')
                and all(p not in ('', '.', '..', '.git') for p in name.split('/')),
                'Invalid inventory path')
        require(name not in result and row['mode'] in ('100644', '100755')
                and row['type'] == 'blob' and re.fullmatch('[0-9a-f]{40}', row['sha']),
                'Duplicate/nonregular inventory entry')
        result[name] = {key: row[key] for key in ('mode', 'type', 'sha')}
    return result


def tree_hash(entries):
    root = {}
    for path, entry in entries.items():
        node = root
        parts = path.split('/')
        for part in parts[:-1]:
            node = node.setdefault(part, {})
            require(isinstance(node, dict), 'Inventory path collision')
        require(parts[-1] not in node, 'Inventory path collision')
        node[parts[-1]] = (entry['mode'], entry['sha'])
    def digest(node):
        data = b''
        for name, value in sorted(node.items(), key=lambda pair: (pair[0] + ('/' if isinstance(pair[1], dict) else '')).encode()):
            mode, oid = ('40000', digest(value)) if isinstance(value, dict) else value
            data += mode.encode() + b' ' + name.encode() + b'\0' + bytes.fromhex(oid)
        return hashlib.sha1(b'tree ' + str(len(data)).encode() + b'\0' + data).hexdigest()
    return digest(root)


# Exact FAS deployed checkout parity and subsequent source-only capture settlement.
# The previously reviewed process-order postimage was 53266eb67f1775795ba9c7dbdc078b33fddbdfd6;
# the new process-order postimage and three explicit settlement paths below are source-only.
# The prior Manuals postimage c94c98289a6501d46861df57ba213b8966be19bc is extended only
# for the named Orders UI and tests; shipping evidence remains pinned by SHIPPING_ADMIN.
SHIPPING_ADMIN = {'admin/order-details.php': ('897e717fb53278fc94a3f3ba336adb5f9f1f10db', '6d148af5e50377c9edee18cf67fc7ddb2e5cd63b'), 'admin/shipping-readiness.php': ('e78beb765104fe84969bfd735bde8b00175c88a1', 'c3bf1a003b8a82e0bc0866dff0604777ce9f8eb4'), 'tests/shipping-label-http-test.py': ('17287d23eda0c9c54831b2a0413c5c6fca1b2fae', 'b5e0c593e8f50ee1359e921634d4e919068bdce0')}


LATER_MAIN.update(SHIPPING_ADMIN)

# The verified live legacy feed is a dynamic rewrite, not a static snapshot.
# This is the only permitted deletion; bind the immutable historical blob.
RETIRED_STATIC_FEED = {'google-merchant-feed.txt':'45e79144c3d088a6f388b22479ec97317a8cfe46'}

CHECKOUT_PARITY = {
    'scripts/manuals-machine-search.py': (None, '10a21af76299170f65e9f7ac3c10688f365600f4'),
    'tests/manuals/machine-search-prep-test.py': (None, 'c6296b3759599e7df36b221eeac90bd822b78fb0'),
    'tests/manuals/view-text-test.php': ('fe618667ee78882fbb84b5a025948d7842f5618c', '098cd00809d2756a1c22bad69e584534818d70ec'),
    'src/manuals/MachineViewSearch.php': (None, 'c0d4590da7c5255f3d33ab51a4f3f6607083a265'),
    'src/manuals/ViewPages.php': ('459403c02e89bb11a58e2ade6554104145410013', 'cfcfc8fb168a474b1d09cff4ac09b96affec47ad'),
    'tests/form-input-shape-test.php': ('36cc4f28616e6aa9ed3685a18958c288777bf7ec', 'a80b4529955394de61513e0bee5c97c88e2160e6'),
    'tests/contact-turnstile-test.php': (None, '35fa61815774945108e1220ee8c728b558663048'),
    'tests/contact-spam-signals-test.php': (None, 'fa27909de52c1a4eefe0c9628788b522a2005db3'),
    'tests/contact-spam-signals-integration-test.py': (None, '0d4aa819c0d221f165af360ab84fc452dd6af9f7'),
    'tests/contact-provider-response-http-test.py': ('1b1254fccf75ea69bc495cd9331bde8edd4be3cd', '37f3d8048ee0dde4ab50a26c178f3e05c4f779ba'),
    'tests/contact-delivery-test.py': ('2e4e160cf6c62d4eb3eec8b8668fe88724f1722c', '1838387de58e4ab4d1be03e4d94aae1fe8d7a58c'),
    'scripts/contact-country-data.php': (None, '2285437b806a76b9f21817a17bba84e5c7a9d07c'),
    'includes/contact-turnstile.php': (None, '2600ca80a1a6d1be72a21e15fb5ec58b5784bcde'),
    'includes/contact-spam-signals.php': (None, '97806c6b7d553ac4734987d685d7c016485a99d1'),
    'docs/contact-spam-signals.md': (None, '86442d786c81246a59b9a1c98206516536fd8a4c'),
    'api/contact-form.php': ('6f97709f0b1770fc27e136fb20e6066cd12e1b37', 'cb17b18fe140e8ed98dd757231120fe706ab80ec'),
    'tests/merchant-feed-id-test.php': ('d16e129a5bee748fae8d4c141c8a387d152ea210', '980991f6fb1e82666f63f732c4b758bffb1b44b1'),
    'google-merchant-feed.php': ('c5af37e82b8709cd258ee4f70d62caa3c11265d9', '070edc174c296c3ebd1f9e320fc2c0c8be736f52'),
    'tests/product-sync-ownership-integration-test.php': ('26e925fa454072e132ec0069e2da4c03fc9f08cb', '52f3ba286f4a879515685f39330fa89a0e01da45'),
    'tests/marketplace-shipping-copy-test.php': ('a14b06145a5d7d4da3ccac154b3685335c766c47', '4d50aa05ce27132f99e1ac89cef282c255433a15'),
    'docs/marketplace-shipping-cleanup.md': ('cc8f274aa0dbd1fe416e8c09a77f727bf1ffe00f', '136886df4d291f464256126f6cb3ab2ad13f8bf6'),
    'scripts/manuals-review-batches.py': (None, '985cac9c2ac3356cf13cde8e94c4ac8052bd74e4'),
    'tests/manuals/review-batch-test.py': (None, '7792006a151513759a99b43995e750574ddea61a'),
    'tests/manuals/review-batch-browser-test.cjs': (None, 'eedc253d1f614f57b22cd6225860c5d0eb6a71be'),
    'tests/website-price-test.php': (None, '73287a5737fbdd273ef9c0960e8e9a956665c4da'),
    'tests/website-price-install-test.py': (None, '487fa713feeca1e6dcd5b6109c43c7ef078dacac'),
    'tests/website-price-http-test.py': (None, 'ffd1802d823a18b1d05cb1ad5e16cb965ad8694d'),
    'tests/wallet-checkout-state-test.cjs': (None, '3109970e22f191f43d7d60662689f63826b23c5f'),
    'tests/merchant-feed-legacy-route-test.py': (None, '1f55b3efbcab1a292618505d9f992e2631e071da'),
    'tests/keyboard-browser/malformed_identity.py': ('2e19b7b6e54fa22a3db1e419c00c29626c22a12e', '66dafb703ab88dcfbdbaa9064ab2b8ba55d14749'),
    'tests/keyboard-browser/malformed-identity.cjs': ('52cd30143a58da510a1e8e740b91c167b35e5525', '534285538b15a3e22894c1cc4d68aa298cf36fcc'),
    'tests/keyboard-browser/malformed-identity-test.cjs': ('83bf9fef0d91630a9372f4ed1f6087c57c20a420', '5ee2498a811bc5353712b4ce014d4e98d539e50b'),
    'tests/googlepay-http-test.py': ('de5e23765aef0f5905c73e4100bb677014a19061', '38151fea6bafda59a2f36f965791149e823e190c'),
    'tests/googlepay-client-test.cjs': ('85f43ffcdff341eafb4f11d7cedbf55de2750ff2', '1df1b09fafb225dba88f5d30557fdf5e4d4cb80f'),
    'tests/email-restore-preservation-test.cjs': ('5ddf103c9e7a3d6704bc2ee8bfc0423f6f057488', '73f47b61f381de37d6dadb41619334637002745e'),
    'tests/ebay-trading-currency-contract-test.php': (None, 'd79048e39e4f5e86a5f79ca2c6e5e2fc7fd748b8'),
    'tests/ebay-sync-retry-currency-test.php': (None, '4f98448b629cac720943804f5af648ac6a876214'),
    'tests/cart-pricing-test.cjs': (None, '94f60cf888b7cbff3ca5c85ca87612dcd2451de5'),
    'tests/applepay-client-test.cjs': ('1c75682b5cf9ab3f43dc5c61fbb4ce3c3504a333', 'f4c6acb2d29ff0392ec07f13c13b2330f678d297'),
    'src/utils/WebsitePrice.php': (None, '8008ca7881578730c9bc74bd575246b7d9112add'),
    'src/utils/SqliteSchemaDefinition.php': ('dbd5add50d6f0add648491231d531c22b268ddc4', 'a3286964b7bdfa4b6d8800b5dc591b42bed94ee4'),
    'src/integrations/EbayAPI.php': ('cbde6d9aca411165911509008e0225823aab680f', 'f2c4135895a40ad2e38919902533632f9fb087ed'),
    'scripts/install-website-prices.php': (None, '71c380a173cbccb5ff7d56024024aa88141ae4c2'),
    'public/js/main.js': ('b88352baedbd514f2cc8241ea74a17d02fa38c7e', 'c58733dba48c5990d5959038e9d31476464384bf'),
    'docs/website-prices.md': (None, '0d5e8a4cce613747f619f80dbbe2cf6cd6d7cbc8'),
    'admin/website-price-form.php': (None, '96a295ba612592d344b3f8b26e0b003b557de568'),
    'admin/ebay-sync-health.php': ('4fd912aad6e5e2d513360a369a33b4018087df34', 'cc65ae84063dce3e3b2661314cf30d29c41e5b8a'),
    'tests/showcase-reward-checkout-http-test.py': (None, '6e982716da53e639f5506f19b1e8bb6f04679991'),
    'tests/checkout-coupon-lifecycle-test.cjs': ('c696139b8dd15d47ead2001ffa59353756bfe138', '6297ea833f1da86d9e67e585bc29b6e2f3753fac'),
    'src/payments/ShowcaseRewardReservations.php': (None, '01a9507a9bb8cb57a6a3f970f83b71a60936cd9d'),
    'src/payments/ShowcaseRewardCheckout.php': (None, '1c3ca0499fe82969fbb57f5cdd12069ebeee638e'),
    'scripts/showcase-reward-reservations.php': (None, '5bf47148f8e0d389ee0fcb8e975434444adfc6d5'),
    'docs/showcase-reward-checkout-preflight.md': (None, '0f5e55f12cd62ae81f7799d92d3cb767d7b2a2b4'),
    'api/validate-coupon.php': ('652bea7a87733a16ecb27deb57367a3c2e036e48', 'd178126ebe5e264663219adb5cf29a84465b93dc'),
    'tests/manuals/ocr-candidate-test.py': (None, '12f87c376e1d2c452b573ad7f1fa87f1e57850e0'),
    'scripts/manuals-ocr-candidates.py': (None, '79d908c5c33abb02f1627470551ba3a786eda79f'),
    'tests/manuals/swipe-ownership-test.cjs': ('386c3da7680273c4acb8ca30ded7c933d0c3dd08', 'edf4819ee2f4957f5ab3fcbb58c4df464e583f5a'),
    'tests/manuals/view-text-reader-test.cjs': ('661680efa3bb94b887a344a4e8e68547f9caa17f', '9c748a9df4c3eda3478030d4bdcc6df81c44856e'),
    'tests/manuals/reader-state-test.cjs': ('0e10ffcee09f10e8791106831056eb0b435cb362', '35e0c2138e55e7e1780c0df0e2d3c16945add056'),
    'public/js/manual-reader.mjs': ('1067977b6293b805d4cde1790e266fa0198fd1b3', '50ff3ebd66ccb8d47f23438c7585c46d1026864f'),
    'public/js/manual-reader-loader.mjs': ('a80d98730896389c9f05952d7d80c434254a8c28', 'ec9fab2791da59e09c996d275debfb693f80602c'),
    'public/css/manuals.css': ('f7cb8a55dab027bb654d0bde5326aa02e50a232a', 'e560c6d39fbc24f4b41bee6273ce19631d4170ec'),
    'manuals/view.php': ('89082fa506c81d5288d03ed4e02013c4366f1ee3', 'aa407a4969a6c80292e7eb9b831028b9f3c28f70'),
    'admin/settings.php': ('bb46012d3bcf5bdbc754c3525fc0c793f9fe208d', 'a238685f058335648811d2e4f2af425aaedf469e'),
    'docs/shipping-notifications.md': ('d47c685dabd149ec40e9d2f56f4e3b4e63228688', '5da570be7a6601bcea9ba37f54fd35c6ab90cc90'),
    'scripts/confirmation-scheduler.php': ('0772696f4f1e75d5201e9c089dfb60663e9b07cb', '081f0ad6d82609eac4fd6eb040dab25fc021a759'),
    'scripts/growth-maintenance.php': ('ee377b375788e881b6f48c6b3b704bb6e1d0fc08', 'df21626ec291ac69b95d4ea17fcdc670edd81788'),
    'scripts/shipping-maintenance.php': ('3cf788fc687b2feb7379cd1634a034a0895e8c84', 'a0d48987fa10f1840bd40e0555055672ec4acd21'),
    'src/config/config.example.php': ('4cad0dd8f8f166076f492f47fd9962e3046d1022', '969303a010ee6b292401cc1c8bc02c970067d708'),
    'src/config/shipping.example.php': ('f55cc93987086519c22acd5c3f26f5370c6ad59b', 'b9ba960855c7e2fe4ca2cecde21eb48ae7c79e14'),
    'tests/generated-mail-branding-test.py': (None, 'aebacc9a797bfe8089abb29ba2af5faa69959bb3'),
    'docs/manuals-view-text.md': ('e0fdc99a6b476084eda3822886ae1e40917ce919', '223641f755dd03e0d333a27c8f90711b09a56fac'),
    'scripts/manuals-reviewed-text.php': ('0d3be658130738f24903f9f90168ff47039a53f7', '4ed17f104ff5d37a27614f5c220fe7da2e96af20'),
    'tests/manuals/browser/run.py': ('f9db72a28833273077e4bb834a93a311621c79c4', '7371c48d4cd9df49572d490afb9a6571b2867c43'),
    'tests/growth-generation-test.py': ('4088a45990f41d365d94d0879c17acbd861e08fa', '973ca82a88df345e86150d2fda0459e55491b303'),
    'tests/ebay-remaining-quantity-test.php': ('ac53e8cd9705355f1fdcd794e3adc2bd896d17ce', '063b9ce43dbc47a12863ad92a4a3c98259bbfa75'),
    'src/utils/EbaySyncHealth.php': ('0baf0cf32f04427597993c1e98fe4f43e331d86d', '7a4bb08a7852bf22af3a2f169c24296f112eba81'),
    'DEPLOYMENT.md': ('5ef793b166863b31e0d3b48e616431c738955de3', 'd775c91f088dee264fbe42d060efce16fc6c03c3'),
    'tests/deployment-guidance-source-test.py': (None, 'ec95fe79422f5c0aa5bbede96f818132e6b91b56'),
    'tests/paypal-webhook-readiness-http-test.py': ('8a39f546b2498c1037f628e46d715555895b0a83', '87cfd3d2843ef49af62ddf98f7f9763814d4fa97'),
    'tests/manuals/intake-capacity-test.py': ('7b4132d4b3e2d25158a56c42a09164dd7d56092f', '60167b98e66f006845edd75c606e25ba2e762071'),
    'scripts/manuals-intake-capacity.py': ('d7f167734d6244624013d5c44bfef11596a01d0b', 'e168f5099ed08e5804c04102d6dc3bf4d1539086'),
    'docs/manuals-intake-capacity.md': ('94ab684390af296538dfa2037e2eff3cb92acfad', '61aa4fba496eff981f07f5de2aacf47bade638d9'),
    'tests/showcase-reward-verification-test.php': (None, 'd175faae0b7db217aea462e85933e16e40746369'),
    'tests/showcase-reward-verification-guard-test.py': (None, '6e24545447add56ecf608a278d14998bb491b53a'),
    'src/showcase/ShowcaseRewardVerificationMessage.php': (None, '0863c04c22732ad19f055bc912b35cf09e2b823f'),
    'src/showcase/ShowcaseRewardVerification.php': (None, '586f1a7a13e2b24f8ad132170a77763d8f2fd4d7'),
    'src/showcase/ShowcaseRewardPricing.php': (None, 'fd0f2e6b69224655d216af08bfd85cc5cfbd7d90'),
    'docs/showcase-reward-verification-preflight.md': (None, '8bbdde374f11bc889ad0c9c41ef8f1009bf517c5'),
    'tests/keyboard-browser/shipping-return-help-browser.cjs': (None, '2917764a97b257f585ba7bf9466ff017b1c8cec7'),
    'docs/shipping-return-help.md': (None, '3657f8d7aa67824bfb724461fee710dcc6417931'),
    'tests/product-listing-image-test.php': ('c35a994e6e90294d657faf5b41d44329b3a68b8b', '43525a105c147bf69afee5e0df5ee2767a1d69ce'),
    'admin/product-quality.php': ('b7a7ebfecc7651afccab7020926f93fb05df9760', '1233a54ac4c077ee79e8a8206b6ffa0ff7ea84f8'),
    'admin/index.php': ('0c2ff5ab648c104ffd94db81af57e7fad72759e5', '0dee71448ccec0b6a218a67592bafb3b71d3f8fb'),
    'src/utils/OrderReviewFlags.php': (None, '9b4d49a0b12b26e0814f8e7c2791bb292040d510'),
    'src/payments/PaidOrderNoticeSchema.php': (None, 'f39a57b53043ea88a28362c5ad6a966f9027c210'),
    'tests/paid-order-notice-worker-test.php': (None, 'e1a4408722292c5617ad6d744ec7a83fe7069f51'),
    'tests/paid-order-notice-wallet-factory-test.py': (None, '6ef7424b07335895382fa3e90a94c7c0d5b73046'),
    'tests/paid-order-notice-test.php': (None, '4829d96426c12bd75d5f5b95ff4459227617a4a7'),
    'tests/paid-order-notice-delivery-test.php': (None, '8ce1402d2903f0a71052a73ae7b022d184f9ad69'),
    'tests/paid-order-notice-capture-http-test.py': (None, '24e3d4891aacc1255ad30120297aed31a4cabf41'),
    'tests/applepay-test.php': ('03e9e15958828ec24f08e79f8b028a440fe81aa4', 'd3df8686d469b05d34f56a3b17fd5fc80536db00'),
    'src/payments/PaidOrderNoticeWorker.php': (None, 'e4110dad9302e91f765e207a59ab45956bb54acf'),
    'src/payments/PaidOrderNoticeReview.php': (None, '4b52d7e2a0fd8eb2cce8ce9008f89a71e0d4e988'),
    'src/payments/PaidOrderNoticeQueue.php': (None, 'b428c05ab8d86ad7939cf47ad1858d38f4ea351d'),
    'src/payments/PaidOrderNoticePolicy.php': (None, '7c61c4295f9b17339319677063b509514a6be8cb'),
    'src/payments/PaidOrderNoticeMessage.php': (None, 'd131a0b1f46ccacf0264e788bcf4fc2c741836e1'),
    'src/payments/PaidOrderNoticeDelivery.php': (None, '5b883807413dc369ac3c75624998ae8f00098114'),
    'src/payments/ApplePayService.php': ('3a43921af7acf9e04b3a1578b4314579f01e932c', 'a0ab4624a2e5326fc12fbbbca15712cc22d7872c'),
    'scripts/paid-order-notice-worker.php': (None, 'f34f98e6b9dc9f6031ebcaa49b8aad7a64e9e903'),
    'docs/paid-order-notice-preflight.md': (None, '8971a598b7984f56d85fb3127f1f9457ade0e545'),
    '.github/workflows/keyboard-browser.yml': ('f54de9d9bc8cc359a6e2282239b7443f66235a1d', '9e9422bfc51ccefb6deb0caff4978f913437207b'),
    'includes/catalog-load.php': ('2beaa2f267a2f56e2378d1b582e95950fe63e0b4', 'ddf2a56b31e4aa6ca213450384f22209ac345526'),
    'includes/catalog-meta.php': ('b77464e1cdf9f4b5684f1bde224dca683ab8a428', '4fdaec1725322dc90e85bffaadf709d85de80803'),
    'inventory-alert.php': (None, '76064a7e93f30eee200a562cca5131598f25b04b'),
    'public/css/inventory-alert-landing.css': (None, '685529e72b90e05a7c054ede7e8bdce76106f356'),
    'public/css/inventory-alert-request.css': (None, '896e465c44356be27f92625ee5721a5bc8f1c99c'),
    'public/js/inventory-alert-landing.js': (None, '5e9e90b0104f78fd467f7c72af5dcf8c00b1204d'),
    'public/js/inventory-alert-request.js': (None, '085843f5dcec77c2019e386fde4caf6fa4121ba5'),
    'scripts/inventory-alert-worker.php': (None, '73292b1bb450072964f872dc381e2c40d62a124b'),
    'src/marketing/InventoryAlertAdmission.php': (None, '576741e1f2151ebd9d8b34028b49a88e4c4dc7d8'),
    'src/marketing/InventoryAlertCategoryScope.php': (None, '4b4f3e0f690af66a01d0224b8bcd854139d87d63'),
    'src/marketing/InventoryAlertDispatch.php': (None, '0aef6f05557948767b331edb322990a19cc01e39'),
    'src/marketing/InventoryAlertHttp.php': (None, 'b86cac5dc18259774bbe56dc13d9add0c462216f'),
    'src/marketing/InventoryAlertLanding.php': (None, '80e3329a28fbe8c208bdfd722f660633b3332450'),
    'src/marketing/InventoryAlertMaintenance.php': (None, '60d31bac659ad4c56e1cafa1ed6a490083dc00d1'),
    'src/marketing/InventoryAlertMessage.php': (None, '39f2525a782641873f3f8bd31de2fe3914bb4213'),
    'src/marketing/InventoryAlertRequestForm.php': (None, 'e7069e600b23b73ff2a724d0f9f9cf835de96b97'),
    'src/marketing/InventoryAlertRuntime.php': (None, 'c08ac03fead696721563fc55c90f6b855de64fe5'),
    'src/marketing/InventoryAlertStorefront.php': (None, '8d27da173e75c0f9e6287aef5cc92b4fcb57194d'),
    'src/marketing/InventoryAlertWorker.php': (None, 'ca2f7447b7e79333f17c3eee5e96565c19a962d8'),
    'tests/inventory-alert-admission-test.php': (None, 'e174d08636289b52140d0b42352433f8934dbd80'),
    'tests/inventory-alert-category-test.php': (None, '7da1458dc36c222e5287fe86fd9e0951c8912da4'),
    'tests/inventory-alert-dispatch-test.php': (None, '6a20983e9a92c860daaa9d765d236f548810023a'),
    'tests/inventory-alert-entry-http-test.py': (None, '3f1b4d1c8914bf7bba53d172ecf25af6ea500003'),
    'tests/inventory-alert-http-boundary-test.py': (None, '9e95633ca17f0cdc3945a7c9eda76ef2ea5068a8'),
    'tests/inventory-alert-landing-test.php': (None, 'dde0c93ff9219a1b9414bcbb0647a7552919052e'),
    'tests/inventory-alert-maintenance-test.php': (None, '02ab419d7ce83c61c048eaa8c6c112226d8335c6'),
    'tests/inventory-alert-message-test.php': (None, '9610a38f7f3186e7646e24d3c1be8631f139a552'),
    'tests/inventory-alert-request-form-test.php': (None, '6b9cf7f01409bcd226e4185a0cdb7af4568f77e7'),
    'tests/inventory-alert-runtime-http-test.py': (None, '1c71ede794763f65221b5fa2c427f706912386a4'),
    'tests/inventory-alert-storefront-http-test.py': (None, '37820148473fb690c8f2d737e255e3468d736ab6'),
    'tests/inventory-alert-worker-test.php': (None, '830f8c19d6aa840532ec178d618eb3b2910297fe'),
    'tests/keyboard-browser/inventory-alert-landing-browser.cjs': (None, '649d0694efaec4c06ba4e09815090eb8b2545819'),
    'tests/keyboard-browser/inventory-alert-request-browser.cjs': (None, 'f0dc404ed085d3486f6085b4283d27ca1cb76a76'),
    'tests/keyboard-browser/inventory-alert-storefront-browser.cjs': (None, '94e4f2de04cf3cb87d08dd033a65c0ed9d5908ae'),
    'tests/merchant-feed-page-parity-http-test.py': (None, '135bc81ab168b05b1ca421afcf47afb8c6fdad92'),
    'scripts/check-merchant-feed.py': ('7bedb4c14c039a1d9bb1cb8c330a5340259c8174', '41cd4dde9431764a928e40a397cb9314369cc5e1'),
    'docs/merchant-feed-validation.md': ('9a751eeb47c52aeeadb3bf231acbbb82b0071774', '94764d368a729364e351b2fbef269d860d299af5'),
    'tests/growth-test.php': ('3837bf9f975079a2e138fa5e40d46f60dad6b1bb', '3c2fa97d1a8977551e769d7781bc0fbbf84e2bd5'),
    'docs/growth.md': ('5d05d4eb3e15e5b2c7e3e0c8385df82017c82014', '8ad8f54fd58f17e7c847efb32464ff0d7a4532d5'),
    'docs/customer-dropdown-source-inventory.md': (None, 'a38083038002305180c8b54e7d0a2cb918b78702'),
    'tests/native-select-inventory-test.py': (None, '66714c2efcb0ad60700cf5ffb7719cdee411107d'),
    'src/security/SecurityStore.php': ('dd197c255f67b6827aff99a68d97e6989ce6b7ad', '490d3641b103cba2adea7bfa32c56957547d4d6a'),
    'tests/security-constructor-lock-test.php': (None, '9b1f958569c343cc1cb2dcf3e314917b8dea72ee'),
    'admin/analytics.php': ('8fa6d481ee7e2dd1a8ea1ec7949a5810f6c6edf5', '9b48fa1a5b3bf94a3f7deda82d34cdb198957441'),
    'src/utils/Analytics.php': ('d3e71621b07a4aacc9db11d98fc3b88ca5375acd', 'f0ecfcdef5d7d622454028880220085d4ffa942d'),
    'tests/analytics-reporting-test.php': ('eab5228d524bc5a98e1c285bee6dbb8e6ac37392', 'fc2b966954e862e492f71dc3bd329de661bd41c2'),
    'tests/checkout-friction-report-http-test.py': (None, '62e596db63eba79aef39a255d08082df49fe6093'),
    'tests/report-window-utc-test.php': (None, '65e1d313f118669f034b60a5e400c388462d3346'),
    'tests/product-gallery-selection-test.php': ('6fb8ea818e9cb3ce6e3653d303c9e0874d8068a2', '10ce07e3e99fec1aa43c1fa99d54b6d980c08c77'),
    'src/utils/ProductListingImage.php': ('e7bda89b01bdd630e1af0dc782b86cf7545f5c73', 'd807a142cf4172def0d6339b4165ed6aa5206852'),
    'tests/merchant-feed-image-test.php': ('e96d11ee161a9220f9e170564fdd1c3daa84c0b2', 'b6d13b2e4677f197bbd4bf9460539a43aea4f22a'),
    'includes/manual-reader.php': ('5e1c348451e4d14890c10b8d98fdb11eaa301d66', '41c1a0d7cf85fcdd4e8079e974c497488e39912f'),
    'tests/manuals/view-text-http-test.py': ('34ff0b5af1b85b849f878a46f3a7e7120a4badee', 'd422b7aabbbd15e08470f0ce1d639e36feb96ad6'),
    'admin/products.php': ('03fa5892411b75a6c5bc9191ab931ee06da90735', 'd8187f03c33d4664bd6687e598d652e6cbc22baf'),
    'tests/product-security-http-test.py': ('e6bc9a4202caa8393cc9ee66228217886a36dc5d', '5c991fefe6101746b553ba45cabbeed910153cf9'),
    'admin/product-content.php': ('ff517418713a330c9ff72db3c8094e4d645f16ff', '01854e2752e65aafd0e1790ee006ed62f74ac22e'),
    'docs/product-content-review.md': ('caa631a54c9203ab62cfcfb924ade5fd761c3500', 'a481465d21ad545bdfa4d4f2d755e94c3a55b3af'),
    'src/utils/ProductContent.php': ('38b3ee725863a62e88da6df8e53c5f663ad66588', '3f5e8d3900041aae25c8e0af2634938ec11f71e4'),
    'tests/product-content-http-test.py': ('06fec9f6ff5cd1e8e41a2aef5233d46334b7d953', '4da7a0d9508a7fdeff3bcbef4193f2beed5183bb'),
    'tests/manuals/browser/fullsite-check.cjs': ('00a7683b59282a607981511f4e9b7650e72b346a', 'd405dbff7446c994472d0cab1a2be757d22d69cb'),
    'public/js/catalog-navigation.js': ('8c62f7a0070f9512976e57ddd86278957b2da8b1', '8192d8b8b540d80421c4dff1e3bb972ec6739150'),
    'tests/keyboard-browser/model-finder.cjs': (None, 'be932624a9e47b01f29a6331b7c36f0bb0207130'),
    'tests/keyboard-browser/model_finder_fixture.py': (None, '334df9a0d5d6e946759c9679e1401d8f465e13bb'),
    'tests/image-handoff-v2-writer-contract-test.php': ('699101dad61129a2cefbea2bb90fb7026800685d', 'd41cef694c2487de614d57d832762a2a7f94ab4e'),
    'src/models/Product.php': ('4601d4f3bb1eee7dea8562a72a5679f062b70c26', 'ff698d4d6d99fc3ca7dddd8aa2669b9c8d3bf5f5'),
    'tests/catalog-manufacturer-http-test.py': ('6a5cbb64a3ae43882d56566cd0fcd4f75b7c2afd', 'e30d139da91531d7e2a700be3fccb941cdd3b344'),
    'tests/keyboard-browser/checkout-price-unavailable.cjs': (None, '18a15932876c1a6bf33ab712437ffe81d0106d50'),
    'src/utils/Seo.php': ('2f01a3eec77b112f998dafcb1ca09e5447ff9fc4', 'd838731475ecdb0e2bcd8682f2ed366883a3c5d5'),
    'admin/merchant-feed-health.php': ('acf76cfa8c3f77b18b9a1188bd15238129e0572d', '3ed14009584ab38c699e02cd3a3f94a8a52bd05b'),
    'tests/merchant-health-price-http-test.py': (None, '316ff53d12ef7aa786c7d5a70cde471ee5a2c25e'),
    'includes/growth.php': ('08cc91eb11ee20cb70720678ea72a9f4d186b91a', '13e2beb5ab4d7d192bfbcd8b09969f4dad5493b2'),
    'src/marketing/Growth.php': ('00def8c10b170a4634b64d4ddae96f85b71795bc', 'c759fea5a05ae0477dd3ecc4b23b0e10ec715c7e'),
    'tests/growth-price-http-test.py': (None, '0d742dd989f334d191ee9b9a7da35353a26f50a3'),
    'products.php': ('8e66e1bbfd33ebb7de23566de02de128c9bdb2d8', '471e7c53dc69a953eafe1f7f49c0d6c7784030b1'),
    'api/products.php': ('0a2d249d1d42369eaca44d348b63feeff5681f1b', '3b8c7955a2bd9b61961bba47fe617029912a3a30'),
    'includes/catalog-query.php': ('f1a14d265149162ac6f4641b8094c449b8472115', 'c5417f66cfdeab985c7fb11d9ae8c5470a21a599'),
    'includes/product-merchandising.php': ('db1e8b0434362b1ce12f723d83593556d5cc4299', '4dd02dced7bb667ccf551a4daa959eecf6190b5b'),
    'tests/catalog-price-http-test.py': (None, '9df733475b5609e95f98c65706ae513df404b6d6'),
    'src/utils/MerchantFeedBuilder.php': ('0753b18332f4333439cd467589e65befdd562493', '48ec945f0b8f16cff61dac7d1003b70ddb97b433'),
    'tests/merchant-feed-price-test.php': (None, 'f8127a5e7855c1df244705e8292ba4a14b98391d'),
    '.github/workflows/admin-product-acceptance.yml': ('574c6bf56dd35bbbd0ace2b685a519d3c27a5956', '8ee685e45940069e616b13aab96563a86d8fe842'),
    'tests/manuals/browser/repository-compatibility-test.py': ('f9d4324e25a581da18d14f5601e93f955a8a1797', '0683e443cab8f854922dfc24027065eda1e54a4c'),
    'docs/showcase-reward-pricing-preflight.md': (None, 'bcd7bf16a9a6338101c2fc2d7009ae0eae0897c3'),
    'tests/showcase-reward-eligibility-preflight-test.php': (None, '70e69867a1a82718f431775b129bd6deff856274'),
    'tests/showcase-reward-issuance-test.php': (None, '9f23b6eaa4fb639e813c2b9415e6b550c4bf784a'),
    'src/payments/ApplePayFactory.php': ('45f6526d9d9c586e96cad95909c30802d3507c27', 'bcdadc91094833afdd41f27d9fb7e7d5717194c2'),
    'tests/wallet-override-price-http-test.py': (None, 'e97567e46682e86d85c9934da2ad40db2f389ef7'),
    'tests/manuals/browser/check.cjs': ('d204c4cc71a3c4f01c836489d7fa4c14afecd7c8', '38ca7ab3f7ddee59afe3044772bdd7609bff03b4'),
    'tests/manuals/browser/curl-opacity-check.cjs': (None, '4d73dbe8ae32c0b40464abbf96d7f10599b5da7a'),
    'admin/error-monitor.php': ('0fd6a3a721b1f23ea1edd3e2c435570232a60fcd', '79183824675b8b99155f18adc448accf50325335'),
    'src/utils/ErrorMonitor.php': ('b57f09f46877c5dcd8035834b77d59898727483f', '457b5f4db861ad49998997149161577583064061'),
    'docs/easyship-verified-parcel-acceptance.md': (None, 'c6df2a5335441f2982715f02a19dd251c87ad2ae'),
    'tests/easyship-measurement-baseline-test.py': (None, '8f1adc670422a0beee5d6432b8771f780be7eae4'),
    'public/css/style.css': ('19a38b3a107f051c128b269d442d656cb0a28666', 'dbf1b024e2c634ee9a4c4414886a284ebc556b41'),
    'tests/keyboard-browser/catalog-scroll-guard-test.py': ('cc6c417530f97eb764eadd9968760c3fc4a180e4', '256342a169a602a07238df00ca7e172684825f6c'),
    'tests/keyboard-browser/catalog-scroll-identity.cjs': ('4e4907a7268cacc2e582a749b7086bc26ddf60a6', '7567149a666b1758ccc3ceb4abfb2001ba428590'),
    'tests/keyboard-browser/catalog-scroll-policy-test.cjs': ('cfdaf9e84f597edafa61040468c82c475b1edb9b', '41873f7af64bd37a1139d14774dccfad65e1443a'),
    'tests/keyboard-browser/email-restore-guard-test.py': ('8930c18894174155c3bb60d2ee702bc48ef4e32b', '8849518e6ccb2fe04cff72d4eda7576fb15180d9'),
    'tests/keyboard-browser/email_restore_identity.py': ('5ce99622bec9287ad9a6504cf9aafe64baf0cd0c', '8879fb79f71089fab5f73e969201b388fb9acc56'),
    'tests/keyboard-browser/malformed-identity-test.py': ('42674d548f9c3fe0e2dc588f511d30cdeb157c4d', '9a22b7dbe27099b63f38c637094e64c8f868e23b'),
    'tests/keyboard-browser/run.py': ('75ad7e455e8dfced062d568eb1defd0bee40241a', 'f1907e1fa1522d9b37c0322e4b3295d386489534'),
    'tests/keyboard-browser/select-contrast.cjs': (None, '27dbd78d8827f499f4e276625e74965e3c2f9128'),
    'tests/keyboard-browser/storage-identity-test.py': ('23da43ac612305e7b7d2137a5b9ee02fd38e5f85', '80a2a8f6baec04ded432b9a7f54e1d068d97ef15'),
    'tests/manuals/browser/fullsite-pins.json': ('7edb5d71671acb2c34e6055f19ed4bbf1c14c0c2', '8ef815562b1de1457e750e8255914016a05e441b'),
    'contact.php': ('5ec0eb84bd8a42334d71913430daca20e88e5043', 'aaecd5a2dbd92c290647bd7f702f839eaaf4bd67'),
    'includes/footer.php': ('b7411913d6ab4c9b52879a9dd7d3b56f2f534f41', 'beca00d7e1e23211063513a218268b0d7a924626'),
    'includes/header.php': ('4a4534747849a392579cf1253f6a9f0803b31f1c', '0a006e7cae61868c9ffdaa3c3cddb054f7f8095d'),
    'tests/footer-credit-test.py': ('be248d948cb205a5ce2204fd52a5327ea02873a9', '762315fadbf6c84d3b6fdff9b03591f28ec8360f'),
    'tests/seo-presentation-http-test.py': ('86e39bad26015946ae15144bb02806e84bdee261', '2a0a24dca71d0bc6c8b1b281958f97d372f60327'),
    'tests/keyboard-browser/shipping_identity.py': ('8f15e574ea484f87a662f91fcf574184116574c1', '90ba214a3ec2a99ac629ce23d42130b9323675e4'),
    'tests/catalog-heading-identity-test.py': ('a93b52c9c7928de26b3bc9437da7ed97a35cffb1', 'ec7002ff17db62c50afcb1e589e768ef2f7a1b59'),
    'api/shipping-estimate.php': ('6f68638d9c961e75bfbb7594a616ffb868f4bc75', '95a503d17442bbd6d835832b28476e118259a1c4'),
    'tests/shipping-http-test.py': ('d762bd99352b30d23bb7b5577cbe36d6920ed32a', '06b849bdd7334b8d073f169357aead6d20c98fdc'),
    'docs/ebay-trading-api-migration-preflight.md': (None, '98f54fe4b792c60c9503a3388c616d7adedcbc17'),
    '.htaccess': ('f3cf9228476acf087b16cfd6782f6fb678d941f6', 'acc90edd894d8de192aa32de970d745e31b7235d'),
    'src/integrations/EasyShipAPI.php': ('ab9e93830c2be979543799bbc46c53bdb17c41f4', '2ee418ba519507ea97db087b5f039da53ed623a1'),
    'tests/easyship-log-privacy-test.py': (None, '4894489a6da583a7cfa724f541f116dc54d4f44d'),
    '.github/workflows/manual-reader-browser.yml': ('27b8195ed6cbf089026ee9b239a523b949ecd982', 'c1ade9f5eaac595f9069db1d2e0853b7b9736ad1'),
    'admin/orders.php': ('0ce6e271c135faaf7e4860ed43020bf286db6894', 'f5eddeaccc07876fe52c20ff76a1f97fcd2889e0'),
    'admin/order-details.php': ('6d148af5e50377c9edee18cf67fc7ddb2e5cd63b', '6884bcb3fce9496c163f484cad01e56e12962842'),
    'tests/admin-accounts-http-test.py': ('ed35a61cfdd70491f9ffba5e677d990b17a05921', 'a860ad41baf6491219cfa3876168161f8fc15749'),
    'tests/admin-paid-pending-http-test.py': (None, 'ccfebf9d6c6d1ea7e487d85ac1ce9fb894abc44b'),
    'tests/keyboard-browser/storage-unavailable.cjs': ('a7a8d948c2576793e763495209d023aae2b3212f', '2fd0b20ad1c15c287d244de8270e8682b935488e'),
    'tests/keyboard-browser/quantity.cjs': ('d2f7b5d3a01b25695b826100005dfa7bd20c0942', '198fcf9835a24e8aab76ee0ab3f350f351a4b3d8'),
    'tests/keyboard-browser/malformed-hydration.cjs': ('5802c9e4aded1dd267f9a9daa8fe545a00cec0f1', '7f8f07e32022a770ec20563208f7b2235810a79f'),
    'tests/keyboard-browser/heading.cjs': ('427fc4a577db4a6e8c2197fd61dfdb75a7a0bd7f', 'c594194090e8bab51536a1021190628ab7daf6e4'),
    'tests/keyboard-browser/heading-policy.cjs': ('6af31f0d69a83ad68e55bd9f4f8d1880b2f45efd', '8528b4e06e8f7b4e8306ca733cc875ac9fed6c74'),
    'tests/keyboard-browser/heading-policy-test.cjs': ('e167b29a176bdd7d081da5b6267a50e6e9baf03d', 'edddc0a4319e5fcc8b44b972e05625e4b897da65'),
    'tests/keyboard-browser/email-restore.cjs': ('750d24ebb8096003ede39feae1797efc01a63b8a', '2e7b916c7cbd1376944145e2d4accc4e2fc77162'),
    'tests/keyboard-browser/storage_identity.py': ('38da96168a315f18613c3e02e9a48176b879138f', '8abc10d55094aa8edf196f7a8217b2c308267b50'),
    'tests/admin-product-browser/run.py': ('70dd938696cd6ab1b0ea3e83fc1dc3444066a6ac', '81e0dab9308c1345800a26293f54426abdb4751f'),
    'api/applepay.php': ('0d6f1071e86ae6e93e3988bb1bc9317ff4f2f992', 'a21ad42b642a5d1d46951ee85df0507f247a3f8b'),
    'api/googlepay.php': ('1cfd7a11155ada2388e631dfe84aa5ea39b7ed7f', '10fca849b71aaf65220f7ea0929a2ddc171849b6'),
    'api/process-order.php': ('eccb0b3a4f4d6d41d87b7ee3be6f8ac57a75b7f4', 'dbd99cd72e9cd613080f1cad9319ba4cbd5e833e'),
    'api/paypal-webhook.php': ('37c4fcf53ae50a24676927bbcb5fd13d0da1e769', '5e43ee6b8ec2b1183f7445639f8d720a9534f683'),
    'api/product-check.php': ('00eee4a45e092137044ca858919213cdc8fd403e', 'd6cff982b7b78e0185539a3dedeeca279b9aff14'),
    'api/shipping-rates.php': ('f2a560c4e9afd180c65c909191f26ffc7bc09fa3', '4d6235897104cd646c129591fc403f7e71f95788'),
    'cart.php': ('d78ea31930a80ba5ca0550615455b36a6ebeb5b7', '1e3081e4aed0d637f62922354538d1901a51c94f'),
    'checkout.php': ('55fbb9cd5d9da429d5b7314d3de41de1bd995ad4', 'a536344aca951423caa3e62073d4b4d0dea97daa'),
    'includes/checkout-diagnostics.php': (None, '1becabf9bd0007c12020dd0f4b4c8970d51db766'),
    'includes/sale-helper.php': ('5a5eeb5dfbb652d4e975b38eaa70b8a0e212fbb7', '1fe194007d10d865231271d844c2dceafc40f2bd'),
    'includes/us-state-options.php': (None, 'e4b2b6eee1ffc4c6172f4b9ef9319ffe3121cf1c'),
    'product.php': ('f0261fb7c43544d14881b7cc952e28d7176267f3', '103977b65b8da4e031462515a4c6c05f57dc5a0f'),
    'public/js/applepay-checkout.js': ('7007e743128502c174a4148caa4629829bdc733c', 'a874b1597e586aa9a6d12318e83882481bda5300'),
    'public/js/cart-pricing.js': (None, '50d4dc76d7b44fa36e58b3b71fc34000e87074fb'),
    'public/js/googlepay-checkout.js': ('e1c919e2761621d274e177de9ef9fab93435e529', '21276f44c225df867a11bf45df10b15e88e4676c'),
    'src/payments/PayPalCaptureFinalizer.php': (None, 'a325c4bebc9670a85bdd404f85a441727e59443e'),
    'tests/paypal-capture-parity-http-test.py': (None, '566986b01a72f263249d71de3c41c185c5930580'),
    'src/payments/CheckoutPricing.php': ('dfc35b41b498e30a89860287fd79ddfc22aac9e0', '0949c84682f7a171436f21a1353c1b79e7b81176'),
    'tests/cart-malformed-hydration-test.cjs': ('c8134ae1b797f5234fb6d851adfdab7817473b35', '4f999973dd2c0cde025a7e5ac35355c68c54af3c'),
    'tests/checkout-current-prices-test.cjs': (None, '7c71dcde6af043cb2a5b11b3928cadbce93a99e2'),
    'tests/checkout-diagnostics.cjs': (None, '20eda54b3bf8178e27bd0e60aacf085dbcab62f5'),
    'tests/checkout-forget-lifecycle-test.cjs': ('ccb28207adf8ea378b07d42e66eb274534101fc7', 'e6eb439c6cfafe12344813a1ed4636f7814d59d5'),
    'tests/checkout-order-start-test.cjs': (None, '6ba85607d6a56d75c74cc84127bbd15754a0ce33'),
    'tests/checkout-sitewide-sale-test.php': (None, '2380022937c713f6b84420c1a8910a4357b9f4a8'),
    'tests/free-shipping-destination-api-test.py': ('7461b88e9cf1cf1d04cd16c61e0ec999a0a7ac52', '37b95da0870e154020b4473d04075f2add842e46'),
    'tests/keyboard-browser/heading-unit-test.py': ('70da678b68116b966fc93d9e3cbb62fe3a483fd0', '2f1e75c2540856655e23d6787ab7f7352069cd6d'),
    'tests/keyboard-browser/heading_runner.py': ('8abca8a56c4bdaec3a9f25ba8863c9a6fbd34669', 'fbf8f2814c61b07ec6ac07b18d46041dab5030a4'),
    'tests/keyboard-browser/shipping-identity-test.py': ('55c2de65e6588407c5de3adad78e227f1b4d8007', 'ba42044c3fe7fc558e102bb41448d9668d1563d1'),
    'tests/paypal-client-test.cjs': ('cc5b490c022d12ad7ccce94a48e5b35d298b58f9', 'a788a8579854495ace7408efb334c84394ce4cbc'),
    'tests/product-gallery-identity-test.py': ('2a27ceb5ed77bb36b8b88d4594836a5e914fbf4d', '8f7859af180126e5cb5d0e74c31b05f5829bc82a'),
    'docs/inventory-alert-one-time-preflight.md': (None, '0dfded68bf3709f616362da706bee327f2114584'),
    'src/marketing/InventoryAlertMatch.php': (None, '031810c8107307f70c8710b4df7ae476d596eb56'),
    'tests/inventory-alert-match-test.php': (None, '727774a10309c43601ede120ac2417549ffa33a8'),
    'tests/saved-search-alert-preflight-http-test.py': (None, 'ead5dd5ecb4dfbe418f6c880de07f80c40458821'),
    'src/marketing/InventoryAlertRequests.php': (None, '81be1d4316856b431de9014cb93849803f6788d4'),
    'tests/inventory-alert-requests-test.php': (None, 'd193068b3589900b27e503531e9e8814b1f634a5'),
    'src/marketing/InventoryAlertDelivery.php': (None, '3a94c1a333ac09021afc29db44dfbd9242d2d393'),
    'tests/inventory-alert-delivery-test.php': (None, '4770d58992fe775fe845a6ec4c8ac1942ac32115'),
    'src/marketing/InventoryAlertCatalog.php': (None, 'f78145857c0c63b7468df46895fc2c52d4ddd0e5'),
    'tests/inventory-alert-catalog-test.php': (None, 'bcfbfa43caca8f94e3671d41259767ab9d2926d3'),
    'src/utils/ProductContentQuality.php': ('98473a9fcb7ba29476df729bdbdfae36190a89d4', 'c7da812a3db379e4874924ca075d1d2b1b0fdf35'),
    'tests/product-content-test.php': ('47de2243263c57afad03798d1cad9be9f075cbf0', '7f84f9400503582455d63c74d00c02cc33952748'),
    'src/marketing/InventoryAlertEnrollment.php': (None, '4eebedfda6afec40031928e33f3899efef6821bf'),
    'tests/inventory-alert-enrollment-http-test.py': (None, '1e56a4488ebbe29ecf29ad7d09f8a936d1165a04'),
}


TRANSLATION_SOURCE = {
    'tests/keyboard-browser/shipping-identity-test.py': ('ba42044c3fe7fc558e102bb41448d9668d1563d1', '2d5b86230306748fabc4c72cadc4033ceb68d001'),
    'admin/settings.php': ('a238685f058335648811d2e4f2af425aaedf469e', '70e4c6d028ce77957794aa3e099f0b692ba68b25'),
    'admin/translation-settings.php': (None, 'b3b2ee8593cb2e9438fc7898e000ab72b7887931'),
    'docs/google-cloud-translation.md': (None, '106ce8fa296ca4a7182f9586782e3c593ca5222f'),
    'includes/google-translation-attribution.php': (None, '8b7d2768e29b6a636ee7923497ad48f034d0d3ce'),
    'includes/product-translation.php': (None, 'c13ee84b7528abe800dc65be9aa87d765cc2eb56'),
    'product.php': ('103977b65b8da4e031462515a4c6c05f57dc5a0f', 'd3f73f114d248372664ade16788abf192d11406f'),
    'src/translation/TranslationLanguage.php': (None, '9c3ca87072479722e058956474d1fe0e44e612c3'),
    'src/translation/TranslationSettings.php': (None, '8de5fa6dccd5439a2f74ce5ae509beeb54961c43'),
    'tests/translation-http-test.py': (None, 'b5027742de20694f033da914d40917338be4d3a4'),
    'tests/translation-test.php': (None, '01a4a12fc5a86130d934ea0b6528b06e310448a2'),
    'src/translation/ListingProvenance.php': (None, '6fef563bb0ea73a7f29f4b6741208eab3452a516'),
    'src/translation/ListingTranslation.php': (None, '5cb3d5f3b75703fc283020acd51f9216d95a2ea1'),
    'tests/keyboard-browser/shipping_identity.py': ('90ba214a3ec2a99ac629ce23d42130b9323675e4', '889751a8019ea27987e62567d10ce3f1b3126d32'),
    'tests/native-select-inventory-test.py': ('66714c2efcb0ad60700cf5ffb7719cdee411107d', '186fe8e8570c74e94e9b3022925bfab74b874ba5'),
    '.github/workflows/admin-product-acceptance.yml': ('8ee685e45940069e616b13aab96563a86d8fe842', '6d6f2086ff9fac6faa0d9a3e1765c52a933e789c'),
    '.github/workflows/keyboard-browser.yml': ('9e9422bfc51ccefb6deb0caff4978f913437207b', '0434998a651b4daad769d5b4722bcf5c09c15657'),
    '.github/workflows/manual-reader-browser.yml': ('c1ade9f5eaac595f9069db1d2e0853b7b9736ad1', '9c8e074c076078e2d9c4e20dbedcc8fc8e8f0e9b'),
    'public/images/google-translate-attribution.png': (None, 'cc01f7371d2501d6dd7ee82d7e644750af40530c'),
}

def load_policy(root):
    root = Path(root).resolve()
    inventory = decode(read_regular(root, INVENTORY))
    require(set(inventory) == {'main_commit', 'main_tree', 'manuals_commit', 'manuals_tree',
                               'main', 'additions', 'baseline_manifest',
                               'integrated_main_commit', 'integrated_main_tree', 'integrated_main'}, 'Inventory keys differ')
    require((inventory['main_commit'], inventory['main_tree'], inventory['manuals_commit'], inventory['manuals_tree'])
            == (MAIN, MAIN_TREE, MANUALS, MANUALS_TREE), 'Immutable inventory anchors differ')
    main = entries_map(inventory['main'])
    additions = entries_map(inventory['additions'])
    require(len(main) == 513 and len(additions) == 309 and not (main.keys() & additions.keys()),
            'Exact 513 unchanged plus 309 added paths required')
    require(all(e['mode'] == '100644' for e in additions.values()), 'Nonregular manuals addition')
    reviewed = dict(main, **additions)
    require(tree_hash(main) == MAIN_TREE and tree_hash(reviewed) == MANUALS_TREE,
            'Inventory does not reconstruct both immutable trees')
    require((inventory['integrated_main_commit'], inventory['integrated_main_tree'])
            == (INTEGRATED_MAIN, INTEGRATED_MAIN_TREE), 'Integrated main anchors differ')
    integrated = entries_map(inventory['integrated_main'])
    require(tree_hash(integrated) == INTEGRATED_MAIN_TREE, 'Integrated main inventory differs')
    require(set(main) <= set(integrated) and not (set(integrated) & set(additions)),
            'Integrated main must preserve originals and not overlap manuals')
    main_delta = {p: e for p, e in integrated.items() if main.get(p) != e}
    reviewed.update(integrated)
    # Pin the contact form readiness change and its matching offline fixtures.
    reviewed_postimages = {
        'contact.php': '5ec0eb84bd8a42334d71913430daca20e88e5043',
        'tests/contact-pending-edits-test.cjs': 'd6c9fa0f2d43ae2de34e79c961e1f06f53b44717',
        'tests/contact-retry-test.cjs': '4ced3041b3ba9c66e7b39453bbd7996ceeacd76f',
        # Exact catalog scroll controls retain the new menu colors.
        'tests/keyboard-browser/catalog-scroll-identity.cjs': '4e4907a7268cacc2e582a749b7086bc26ddf60a6',
        'tests/keyboard-browser/catalog-scroll-policy-test.cjs': 'cfdaf9e84f597edafa61040468c82c475b1edb9b',
        'tests/keyboard-browser/catalog-scroll.cjs': '818a94719167a1e0fb7773f9403f4c75d2ca4726',
    }
    for path, oid in reviewed_postimages.items():
        main_delta[path] = dict(integrated[path], sha=oid)
    reviewed.update(main_delta)
    require(len(SHOWCASE_ADDITIONS) == 91 and not (set(SHOWCASE_ADDITIONS) & set(reviewed)),
            'Showcase additions must be exactly additive')
    old_bytes = inventory['baseline_manifest'].encode()
    require(blob(old_bytes) == reviewed[MANIFEST]['sha'], 'Original manifest identity differs')
    original = decode(old_bytes)
    raw = read_regular(root, MANIFEST)
    manifest = decode(raw)
    require(set(manifest) == set(original) == {'baseline', 'baseline_tree', 'scope', 'source_blobs', 'allowed_changes'},
            'Manifest keys differ')
    require(manifest['baseline'] == MAIN and manifest['baseline_tree'] == MAIN_TREE
            and manifest['scope'] == original['scope'], 'Manifest anchors/scope differ')
    changes = {p: 'A' for p in additions}
    changes.update({p: 'M' if p in main else 'A' for p in main_delta})
    for path, status in COMPATIBILITY.items():
        require(status == ('M' if path in main else 'A'), 'Compatibility status differs')
        changes[path] = status
    changes.update({p: 'A' for p in SHOWCASE_ADDITIONS})
    for path, (before, after) in LATER_MAIN.items():
        require(re.search(r'^[0-9a-f]{40}$', after) is not None, 'Invalid later main postimage')
        if path not in COMPATIBILITY:
            historical = SHOWCASE_ADDITIONS.get(path, reviewed.get(path, {}).get('sha'))
            require(historical == before, 'Later main preimage mismatch: ' + path)
        changes[path] = 'M' if path in main else 'A'
    for path, (before, after) in CHECKOUT_PARITY.items():
        prior = LATER_MAIN.get(path, (None, reviewed.get(path, {}).get('sha')))[1]
        if path in COMPATIBILITY and path not in LATER_MAIN:
            prior = before
        require(prior == before and re.fullmatch(r'[0-9a-f]{40}', after), 'Exact checkout parity pin mismatch: ' + path)
        changes[path] = 'M' if path in main else 'A'
    for path, prior in RETIRED_STATIC_FEED.items():
        require(path not in changes and reviewed.get(path,{}).get('sha')==prior and main.get(path,{}).get('sha')==prior,
                'Exact retired static feed preimage required')
        changes[path]='D'
    for path, (before, after) in TRANSLATION_SOURCE.items():
        previous = CHECKOUT_PARITY.get(path, LATER_MAIN.get(path, (None, reviewed.get(path, {}).get('sha'))))[1]
        require(previous == before and re.fullmatch(r'[0-9a-f]{40}', after), 'Exact translation source transition required: ' + path)
        changes[path] = 'M' if path in main else 'A'
    require(manifest['allowed_changes'] == changes, 'Exact changed path/status map required')
    sources = manifest['source_blobs']
    require(set(sources) == (set(original['source_blobs']) | set(COMPATIBILITY) | set(SHOWCASE_ADDITIONS) | LARGE_MANUAL_TEST_SOURCES | set(CHECKOUT_PARITY) | set(SHIPPING_ADMIN) | set(TRANSLATION_SOURCE)) - {MANIFEST},
            'Exact source pin keys required')
    for path, oid in sources.items():
        require(isinstance(oid, str) and re.fullmatch('[0-9a-f]{40}', oid), 'Invalid source pin')
        if path in TRANSLATION_SOURCE:
            require(oid == TRANSLATION_SOURCE[path][1], 'Exact translation source pin mismatch: ' + path)
        elif path in CHECKOUT_PARITY:
            require(oid == CHECKOUT_PARITY[path][1], 'Exact checkout parity source pin mismatch: ' + path)
        elif path in LATER_MAIN:
            require(oid == LATER_MAIN[path][1], 'Exact later main source pin mismatch: ' + path)
        elif path in SHOWCASE_ADDITIONS:
            require(oid == SHOWCASE_ADDITIONS[path], 'Exact showcase source pin mismatch: ' + path)
        elif path not in COMPATIBILITY:
            expected = integrated[path]['sha'] if path in main_delta else original['source_blobs'][path]
            require(oid == expected == reviewed[path]['sha'],
                    'Immutable source pin changed: ' + path)
    require(sources['tests/analytics-link-classification-test.cjs'] == ANALYTICS_TEST_BLOB, 'Exact analytics regression pin mismatch')
    require(sources['public/js/analytics.js'] == ANALYTICS_BLOB, 'Exact analytics source pin mismatch')
    require(CHECKOUT_PARITY['product.php'][0] == GALLERY_FOCUS_BLOB, 'Exact thumbnail focus source required')
    for path in COMPATIBILITY:
        data = read_regular(root, path)
        oid = blob(data)
        require(path == MANIFEST or oid == sources[path], 'Compatibility source pin mismatch: ' + path)
        reviewed[path] = {'mode': '100644', 'type': 'blob', 'sha': oid}
    reviewed.update({p: {'mode': '100644', 'type': 'blob', 'sha': oid}
                     for p, oid in SHOWCASE_ADDITIONS.items()})
    reviewed.update({p: {'mode': '100644', 'type': 'blob', 'sha': after}
                     for p, (_, after) in LATER_MAIN.items()})
    reviewed.update({p: {'mode': '100644', 'type': 'blob', 'sha': after}
                     for p, (_, after) in CHECKOUT_PARITY.items()})
    reviewed.update({p: {'mode': '100644', 'type': 'blob', 'sha': after}
                     for p, (_, after) in TRANSLATION_SOURCE.items()})
    for path in RETIRED_STATIC_FEED: reviewed.pop(path)
    return {'expected': reviewed, 'changes': changes, 'main': main,
            'historical_main': {p: {'before': before, 'after': main[p]['sha']}
                                for p, before in HISTORICAL_MAIN.items()},
            'overlay': {**{p: reviewed[p] for p in set(additions) | set(COMPATIBILITY) | set(SHOWCASE_ADDITIONS) | set(HISTORICAL_MAIN) | set(main_delta) | set(LATER_MAIN) | set(CHECKOUT_PARITY) | set(TRANSLATION_SOURCE)}, **{p:None for p in RETIRED_STATIC_FEED}}}


def git(root, *args):
    return subprocess.run(['git', *args], cwd=root, capture_output=True, check=True, timeout=30).stdout


def parse_tree(raw):
    require(raw.endswith(b'\0'), 'Malformed tree framing')
    entries = []
    for record in raw.split(b'\0')[:-1]:
        metadata, path = record.split(b'\t', 1)
        mode, kind, oid = metadata.decode().split()
        entries.append(dict(path=path.decode(), mode=mode, type=kind, sha=oid))
    return entries_map(entries)


def verify_tree(current, expected):
    require(current == expected, 'Checkout differs from exact reviewed manuals/compatibility tree')


def verify_checkout(root):
    root = Path(root).resolve()
    policy = load_policy(root)
    # Recursive ls-tree omits empty subtrees and normalizes raw tree encoding.
    # Bind the full committed structure, not just its flattened blob inventory.
    require(git(root, 'rev-parse', 'HEAD^{tree}').decode().strip() == tree_hash(policy['expected']),
            'Committed root tree differs from exact reviewed tree')
    current = parse_tree(git(root, 'ls-tree', '-rz', 'HEAD'))
    verify_tree(current, policy['expected'])
    require(not git(root, 'diff', '--name-only', '-z', 'HEAD'), 'Dirty working tree')
    require(not git(root, 'diff', '--cached', '--name-only', '-z', 'HEAD'), 'Dirty index')
    require(not git(root, 'ls-files', '--others', '-z'), 'Untracked checkout file')
    rows = git(root, 'ls-files', '-t', '-z').split(b'\0')
    require(rows[-1] == b'', 'Malformed index framing')
    index = {}
    for row in rows[:-1]:
        require(len(row) > 2 and row[1:2] == b' ', 'Malformed index entry')
        rel = row[2:].decode()
        require(rel not in index, 'Duplicate index entry')
        index[rel] = row[:1]
    require(set(index) == set(current), 'Index/tree paths differ')
    checked = absent = 0
    for rel, entry in current.items():
        path = root / rel
        if not path.exists() and not path.is_symlink():
            require(index[rel] == b'S' and rel not in COMPATIBILITY, 'Missing tracked file: ' + rel)
            absent += 1
            continue
        require(path.is_file() and not path.is_symlink() and path.resolve().is_relative_to(root)
                and not any(p.is_symlink() for p in path.parents if p != root and root in p.parents),
                'Unsafe tracked source: ' + rel)
        require(blob(path.read_bytes()) == entry['sha'], 'Materialized source differs: ' + rel)
        require(bool(path.stat().st_mode & 0o111) == (entry['mode'] == '100755'), 'Materialized mode differs: ' + rel)
        checked += 1
    return dict(policy, receipt={'main': MAIN, 'manuals': MANUALS, 'manuals_tree': MANUALS_TREE,
                'manuals_additions': 309, 'compatibility_paths': sorted(COMPATIBILITY),
                'materialized': checked, 'absent_sparse': absent})


if __name__ == '__main__':
    print(json.dumps(verify_checkout(Path(__file__).resolve().parents[3])['receipt'], indent=2))

