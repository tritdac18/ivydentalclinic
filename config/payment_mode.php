<?php
/**
 * Payment mode switch.
 *
 *   paymongo  (default) — real PayMongo checkout links. Needs valid keys in config/paymongo_config.php.
 *   demo                — built-in mock checkout (payments/demo/checkout.php). No provider is
 *                         contacted, no money moves, confirmation emails are captured in the demo inbox.
 *
 * Choose the mode ONE of these ways (first match wins):
 *   1. Environment variable   IVY_PAYMENT_MODE=demo
 *   2. config/payment_mode.local.php   (git-ignored, create it on each server):
 *          <?php define('IVY_PAYMENT_MODE', 'demo');
 *
 * Demo mode now works on ANY host (localhost, InfinityFree, ...) because shared hosting can neither set
 * environment variables nor run `php -S`. It must be switched on explicitly; it is never automatic.
 */

if (is_file(__DIR__ . '/payment_mode.local.php')) {
    require_once __DIR__ . '/payment_mode.local.php';
}

function getPaymentMode() {
    $mode = getenv('IVY_PAYMENT_MODE');
    if (($mode === false || $mode === '') && defined('IVY_PAYMENT_MODE')) {
        $mode = IVY_PAYMENT_MODE;
    }
    $mode = strtolower(trim((string)$mode));

    return $mode === 'demo' ? 'demo' : 'paymongo';
}

function isDemoPaymentMode() {
    return getPaymentMode() === 'demo';
}

/** Human label for buttons: "PayMongo" or "PayMongo (Demo – no real charge)". */
function paymentModeLabel() {
    return isDemoPaymentMode() ? 'PayMongo (Demo – no real charge)' : 'PayMongo';
}
