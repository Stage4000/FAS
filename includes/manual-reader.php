<?php $manualPublicView=isset($manualViewId) && !$manualPreview; $manualTextReady=($manualTextReady??false)===true;$manualOutlineReady=($manualOutlineReady??false)===true; if(!$manualPublicView){$manualOriginalUrl=$manualDownloadUrl??$manualFileUrl;}
$manualInventoryLinks=[];
if($manualPublicView){
    $inventoryManufacturer=trim((string)($manualMetadata['manufacturer']??''));
    $inventoryModel=trim((string)($manualMetadata['model']??''));
    if($inventoryManufacturer!=='' && $inventoryModel!==''){
        // Only separate the independently reviewed published model pair. Other
        // punctuation may be part of an original OEM model or identifier.
        $reviewedPair=strcasecmp($inventoryManufacturer,'Kawasaki')===0
            && strcasecmp($inventoryModel,'KX85, KX100')===0;
        $models=$reviewedPair?['KX85','KX100']:[$inventoryModel];
        foreach($models as $model){
            $manualInventoryLinks[]=[
                'url'=>'/products?'.http_build_query(['search'=>$inventoryManufacturer.' '.$model],'','&',PHP_QUERY_RFC3986),
                'label'=>$reviewedPair?'Search '.$model.' parts ↗':'Search parts by keyword ↗',
            ];
        }
    }
}
?>
<section class="manual-reader" data-manual-reader <?php if($manualPublicView):?>data-view-manual-id="<?=manualsH($manualViewId)?>"<?php else:?>data-pdf-url="<?=manualsH($manualFileUrl)?>" data-pdf-ranges="<?=isset($manualFileBytes) && $manualFileBytes > \FAS\Manuals\ManualStorage::MAX_BROWSER_UPLOAD_BYTES ? 'on' : 'off'?>"<?php endif;?> aria-label="<?=$manualPublicView?'Manual':'PDF'?> book reader">
<div class="manual-reader-top"><a href="<?=manualsH($manualBackUrl)?>" class="manual-back">← <?=$manualPreview?'Back to editor':'All manuals'?></a><span class="manual-kicker">FLIP <span>&</span> STRIP / THE WORKSHOP LIBRARY</span><?php if($manualPreview):?><strong class="manual-preview-tag">Private preview</strong><?php endif;?></div>
<header class="manual-reader-heading"><div><p class="manual-eyebrow"><?=manualsH($manualMetadata['manufacturer'])?> · <?=manualsH($manualMetadata['years'])?></p><h1><?=manualsH($manualMetadata['title'])?></h1><p><?=manualsH($manualMetadata['model'])?><?= $manualMetadata['language']?' / '.manualsH($manualMetadata['language']):''?></p></div><?php if(!$manualPublicView):?><a class="manual-download" href="<?=manualsH($manualOriginalUrl)?>" download>Download PDF ↗</a><?php elseif($manualInventoryLinks):?><div><div class="d-flex flex-wrap gap-2"><?php foreach($manualInventoryLinks as $i=>$inventoryLink):?><a class="btn btn-outline-light btn-sm" id="manual-inventory-search<?=$i===0?'':'-'.$i?>" href="<?=manualsH($inventoryLink['url'])?>"><?=manualsH($inventoryLink['label'])?></a><?php endforeach;?></div><p class="mt-2">Keyword results are not a fitment guarantee.</p></div><?php endif;?></header>
<div class="manual-toolbar" aria-label="Reader controls">
<div class="manual-toolbar-group"><button type="button" data-prev aria-label="Previous page" disabled>←</button><form data-page-form><label>Page <input type="number" data-page value="1" min="1" aria-label="Page number" disabled></label><span data-count>of …</span><button type="submit" data-go disabled>Go</button></form><button type="button" data-next aria-label="Next page" disabled>→</button></div>
<div class="manual-toolbar-group"><button type="button" data-layout disabled>Single page</button><button type="button" data-zoom-out aria-label="Zoom out" disabled>−</button><output data-zoom>100%</output><button type="button" data-zoom-in aria-label="Zoom in" disabled>+</button><button type="button" data-fit disabled>Fit</button><button type="button" data-fullscreen hidden>Full screen</button><button type="button" data-load-cancel hidden>Stop loading</button></div>
</div>
<div class="manual-reader-status" role="status" aria-live="polite" tabindex="-1" data-status>Opening the manual…</div>
<div class="manual-book-stage" data-stage tabindex="0" aria-label="Manual pages. Use the left and right arrow keys to turn pages."><div class="manual-book" data-book><div class="manual-paper" data-paper="0"><canvas aria-hidden="true"></canvas><span data-page-label></span></div><div class="manual-paper" data-paper="1" hidden><canvas aria-hidden="true"></canvas><span data-page-label></span></div></div></div>
<div class="manual-reader-bottom"><p>← → Turn pages <span>·</span> Swipe on touch screens <span>·</span> Use zoom for the details</p><button type="button" data-motion aria-pressed="false">Page animation on</button></div>
<details <?php if($manualPublicView&&!$manualOutlineReady):?>hidden inert<?php endif;?> class="manual-search" data-outline><summary>Table of contents</summary><p data-outline-status role="status"><?=$manualPublicView?'Open to load the manual’s sections.':'Open to load the PDF’s embedded sections.'?></p><ol data-outline-list></ol></details>
<details <?php if($manualPublicView&&!$manualTextReady):?>hidden inert<?php endif;?> class="manual-search"><summary>Find a word or part number in this <?=$manualPublicView?'manual':'PDF'?></summary><form data-search-form><label for="manual-search-term">Search document text</label><div><input id="manual-search-term" data-search-input type="search" maxlength="100" placeholder="Try a component or part number"><button type="submit" data-search-submit disabled>Find</button><button type="button" data-search-cancel hidden>Stop</button></div></form><p data-search-status role="status" tabindex="-1"></p><ol data-search-results></ol></details>
<details <?php if($manualPublicView&&!$manualTextReady):?>hidden inert<?php endif;?> class="manual-text"><summary>Read text from the current page</summary><div data-page-text><p><?=$manualPublicView?'Open to read the reviewed text for this page.':'Page text will appear when the PDF loads. Scanned pages may not contain selectable text.'?></p></div></details>
<?php if($manualPublicView&&!$manualTextReady):?><p class="manual-notice">Text search is not available for this scan.</p><?php endif;?>
<noscript><p class="manual-notice">The animated reader needs JavaScript. <?php if(!$manualPublicView):?><a href="<?=manualsH($manualOriginalUrl)?>">Download the PDF</a> to read it in your preferred PDF application.<?php endif;?></p></noscript>
</section><script type="module" src="/public/js/manual-reader-loader.mjs?v=20261129-reviewed-text1"></script>
