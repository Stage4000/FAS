<?php
declare(strict_types=1);
namespace FAS\Marketing;

/** Dormant accessible landing response. No actual route or sender is registered. */
final class InventoryAlertLanding
{
    public static function response(string $operation):array
    {
        if(!in_array($operation,['confirm','cancel'],true))throw new \InvalidArgumentException('Unknown inventory alert action.');
        $confirm=$operation==='confirm';
        $title=$confirm?'Confirm your inventory alert':'Cancel your inventory alert';
        $description=$confirm
            ?'Confirm this request to receive one email when newly available inventory matches your verified search.'
            :'Cancel this request so that it cannot create a new inventory notice.';
        $button=$confirm?'Confirm one-time alert':'Cancel one-time alert';
        $headers=[
            'Content-Type'=>'text/html; charset=utf-8','Cache-Control'=>'private, no-store','Pragma'=>'no-cache',
            'Referrer-Policy'=>'no-referrer','X-Content-Type-Options'=>'nosniff','X-Frame-Options'=>'DENY','X-Robots-Tag'=>'noindex, nofollow',
            'Content-Security-Policy'=>"default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
        ];
        $body=<<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<meta name="robots" content="noindex, nofollow">
<title>$title | Flip and Strip</title>
<link rel="stylesheet" href="/public/css/inventory-alert-landing.css">
<script src="/public/js/inventory-alert-landing.js" defer></script>
</head>
<body data-inventory-alert-operation="$operation">
<main class="alert-card">
<p class="alert-brand">Flip and Strip <span>Inventory notices</span></p>
<h1>$title</h1>
<p id="alert-description">$description</p>
<p>This is separate from promotional emails. Opening this page does not complete your request.</p>
<div class="alert-actions">
<button type="button" id="alert-submit" aria-describedby="alert-description alert-status" disabled>$button</button>
<p id="alert-status" role="status" aria-live="polite" tabindex="-1">No action has been taken.</p>
</div>
<noscript><p>Enable JavaScript to use the secure link. No action has been taken.</p></noscript>
</main>
</body>
</html>
HTML;
        return ['status'=>200,'headers'=>$headers,'body'=>$body];
    }
}
