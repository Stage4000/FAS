<?php
declare(strict_types=1);
require __DIR__.'/../includes/contact-turnstile.php';
$good=['success'=>true,'action'=>'contact','hostname'=>'flipandstrip.com'];
foreach ([$good, array_replace($good,['hostname'=>'www.flipandstrip.com'])] as $value)
    if (!fas_contact_turnstile_accepts($value)) throw new RuntimeException('Valid response rejected.');
foreach ([false, [], array_replace($good,['success'=>false]), array_replace($good,['success'=>1]), array_replace($good,['action'=>'checkout']), array_replace($good,['hostname'=>'flipandstrip.com.example.org'])] as $value)
    if (fas_contact_turnstile_accepts($value)) throw new RuntimeException('Invalid response accepted.');
echo "Contact Turnstile response tests passed.\n";
