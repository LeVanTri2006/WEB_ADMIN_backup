<?php
require_once __DIR__ . '/vendor/autoload.php';

define('SEPAY_API_KEY', 'SP-LIVE-LV2B963A');
define('SEPAY_SECRET_KEY', 'spsk_live_t5kau2ENLLSkPBAEcbU13f5dEdvk9SpN');

use SePay\SePayClient;

function getSePayClient() {
    return new SePayClient(SEPAY_API_KEY, SEPAY_SECRET_KEY);
}
?>
