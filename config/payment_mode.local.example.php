<?php
/**
 * Payment Mode Override — EXAMPLE / TEMPLATE
 *
 * Copy this file to config/payment_mode.local.php on your server (e.g. InfinityFree)
 * to switch between:
 *   'demo'     — built-in mock PayMongo checkout (no real charges, works without PayMongo account)
 *   'paymongo' — real PayMongo checkout links (requires valid keys in config/paymongo_config.php)
 */
define('IVY_PAYMENT_MODE', 'demo');
