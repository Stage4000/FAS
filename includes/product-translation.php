<?php
/** Local, manually written Spanish copy; never sent to a provider. */
use FAS\Translation\TranslationLanguage;
$spanish=$requestedTranslationLanguage==='es';
?>
<div class="border rounded-3 p-3 mb-3" data-product-translation lang="<?= $spanish?'es':'en' ?>">
    <form class="d-flex flex-column flex-sm-row align-items-sm-end gap-2" action="<?= htmlspecialchars($canonicalPath,ENT_QUOTES,'UTF-8') ?>" method="get">
        <div class="flex-grow-1">
            <label for="product-translation-language" class="form-label small fw-semibold"><?= $spanish?'Idioma de la descripción':'Product listing language' ?></label>
            <select id="product-translation-language" name="lang" class="form-select" aria-describedby="product-translation-scope">
                <?php foreach (TranslationLanguage::OPTIONS as $code=>$label): ?>
                    <option value="<?= htmlspecialchars($code,ENT_QUOTES,'UTF-8') ?>" lang="<?= htmlspecialchars($code,ENT_QUOTES,'UTF-8') ?>" <?= $selectedTranslationLanguage===$code?'selected':'' ?>><?= htmlspecialchars($label,ENT_QUOTES,'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn btn-outline-secondary text-nowrap"><?= $spanish?'Ver descripción':'Translate listing' ?></button>
    </form>
    <p id="product-translation-scope" class="small text-muted mb-0 mt-2"><?= $spanish?'Traducción automática del título y de las notas originales de eBay. El precio, los números de pieza y las condiciones oficiales no cambian.':'Translate the original eBay listing title and notes. Prices, part numbers, checkout and official terms remain unchanged.' ?></p>
    <?php if ($requestedTranslationLanguage!=='en' && $translatedListing===null): ?>
        <p class="small text-muted mt-2 mb-0" role="status">La traducción no está disponible temporalmente. Se muestra la descripción original en inglés. <span lang="en">Translation is temporarily unavailable. The original English listing is shown.</span></p>
    <?php elseif ($translatedListing!==null): ?>
        <p class="small mt-2 mb-0">Traducción automática. <a href="<?= htmlspecialchars($canonicalPath,ENT_QUOTES,'UTF-8') ?>?lang=en">Ver el original en inglés</a>.</p>
        <details class="small text-muted mt-2">
            <summary>Acerca de la traducción automática</summary>
            <p class="mb-0 mt-2">Las traducciones pueden contener errores. La descripción original en inglés es la referencia oficial.</p>
            <?php if ($translationProvider==='google'): ?>
                <p class="mb-0 mt-2" lang="en">This service may contain translations powered by Google. Google disclaims all warranties related to the translations, express or implied, including any warranties of accuracy, reliability, and any implied warranties of merchantability, fitness for a particular purpose and noninfringement.</p>
            <?php elseif ($translationProvider==='cloudflare'): ?>
                <p class="mb-0 mt-2">Traducción mediante Cloudflare Workers AI.</p>
            <?php endif; ?>
        </details>
    <?php endif; ?>
</div>
