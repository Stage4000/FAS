<?php
/** Explicitly included only for the public product detail page. */
use FAS\Translation\TranslationLanguage;
?>
<div class="border rounded-3 p-3 mb-3" data-product-translation>
    <form class="d-flex flex-column flex-sm-row align-items-sm-end gap-2" action="<?= htmlspecialchars($canonicalPath,ENT_QUOTES,'UTF-8') ?>" method="get">
        <div class="flex-grow-1">
            <label for="product-translation-language" class="form-label small fw-semibold">Product listing language</label>
            <select id="product-translation-language" name="lang" class="form-select" aria-describedby="product-translation-scope">
                <?php foreach (TranslationLanguage::OPTIONS as $code=>$label): ?>
                    <option value="<?= htmlspecialchars($code,ENT_QUOTES,'UTF-8') ?>" lang="<?= htmlspecialchars($code,ENT_QUOTES,'UTF-8') ?>" <?= $selectedTranslationLanguage===$code?'selected':'' ?>><?= htmlspecialchars($label,ENT_QUOTES,'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn btn-outline-secondary text-nowrap">Translate with Google</button>
    </form>
    <p id="product-translation-scope" class="small text-muted mb-0 mt-2">Translate the product title and listing notes. Prices, part numbers, checkout and other official English terms remain unchanged.</p>
    <?php if ($requestedTranslationLanguage!=='en' && $translatedListing===null): ?>
        <p class="small text-muted mt-2 mb-0" role="status">Translation is temporarily unavailable. The original English listing is shown.</p>
    <?php elseif ($translatedListing!==null): ?>
        <p class="small mt-2 mb-0">Machine translation. <a href="<?= htmlspecialchars($canonicalPath,ENT_QUOTES,'UTF-8') ?>?lang=en">View original English</a>.</p>
        <details class="small text-muted mt-2">
            <summary>About machine translation</summary>
            <p class="mb-0 mt-2">This service may contain translations powered by Google. Google disclaims all warranties related to the translations, express or implied, including any warranties of accuracy, reliability, and any implied warranties of merchantability, fitness for a particular purpose and noninfringement. The original English listing remains authoritative.</p>
        </details>
    <?php endif; ?>
</div>
