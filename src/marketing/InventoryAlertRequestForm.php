<?php
declare(strict_types=1);
namespace FAS\Marketing;

require_once __DIR__.'/InventoryAlertRequests.php';

/** Dormant exact-search form. The existing legacy capture form is not changed. */
final class InventoryAlertRequestForm
{
    private static function escape(string $value):string
    {
        return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
    /** Only a future independently approved runtime and server-owned supported scope render this component. */
    public static function render(array $scope,bool $approvedRuntimeReady=false):string
    {
        if(!$approvedRuntimeReady)return '';
        try{$scope=InventoryAlertMatch::scope($scope);}
        catch(\InvalidArgumentException $e){return '';}
        $make=self::escape($scope['manufacturer']);$part=self::escape($scope['search']);
        $categories='';$attributes='';
        if(isset($scope['category_scope'])){
            $category=$scope['category_scope'];
            $categories='<dt>Category</dt><dd>'.self::escape(implode(' › ',$category['labels'])).'</dd>';
            foreach(InventoryAlertCategoryScope::request($category) as $key=>$value)$attributes.=' data-'.$key.'="'.self::escape($value).'"';
        }
        $version=self::escape(InventoryAlertRequests::CONSENT_VERSION);$consent=self::escape(InventoryAlertRequests::CONSENT_TEXT);
        return <<<HTML
<section class="inventory-alert-request" data-inventory-alert-form>
  <div class="inventory-alert-request-heading">
    <span class="inventory-alert-eyebrow">One-time stock alert</span>
    <h2>Get an email when a matching part becomes available</h2>
    <p>We'll email a verification link first. Once confirmed, we'll send one notice if newly available inventory matches this exact search. No promotional subscription.</p>
  </div>
  <dl class="inventory-alert-scope">
    <dt>Manufacturer</dt><dd>$make</dd>
    <dt>Exact identifier</dt><dd>$part</dd>$categories
  </dl>
  <p class="inventory-alert-hint">An identifier or category match does not establish vehicle compatibility.</p>
  <form method="post" action="/api/inventory-alert/request" data-manufacturer="$make" data-search="$part" data-consent-version="$version"$attributes>
    <fieldset disabled>
      <label>Email address
        <input type="email" name="email" autocomplete="email" required maxlength="254" placeholder="you@example.com">
      </label>
      <label class="inventory-alert-consent"><input type="checkbox" name="consent" required> <span>$consent</span></label>
      <button type="submit">Request one-time alert</button>
    </fieldset>
    <p class="inventory-alert-status" role="status" aria-live="polite" tabindex="-1">This form is not ready. No request has been made.</p>
    <noscript><p>Enable JavaScript to send this secure request. No request has been made.</p></noscript>
  </form>
</section>
HTML;
    }
}
