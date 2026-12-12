<?php
require_once __DIR__.'/../db/checkouts.php';
$n = 0;
function verifyCheckout($ok) {
    global $n;
    if (!$ok) throw new RuntimeException('Checkout check failed '.($n+1));
    $n++;
}
foreach ([NAN, INF, -1, null, '', true, [], 'invalid', 2147483648] as $v) verifyCheckout(checkoutAmount($v)===null);
foreach ([0,1,1.7,'150000',2147483647] as $v) verifyCheckout(checkoutAmount($v)===(int)round($v));
$row = ['id_user'=>'11','Payment_Method'=>'Star Telegram','id_order'=>'abc','dec_not_confirmed'=>'{"stars":35}','payment_Status'=>'Unpaid'];
$event = ['currency'=>'XTR','invoice_payload'=>'abc','total_amount'=>35];
verifyCheckout(starQuoteMatches($row,$event,11));
verifyCheckout(!starQuoteMatches($row,$event,12));
foreach (['invoice_payload'=>'wrong','currency'=>'USD','total_amount'=>34] as $k=>$v) verifyCheckout(!starQuoteMatches($row,[$k=>$v]+$event,11));
foreach (['payment_Status'=>'paid','Payment_Method'=>'other','bottype'=>'child','dec_not_confirmed'=>'{}'] as $k=>$v) verifyCheckout(!starQuoteMatches([$k=>$v]+$row,$event,11));
$src = file_get_contents(__DIR__.'/../index.php');
verifyCheckout(substr_count($src,'savePaymentAttempt(')===12);
verifyCheckout(substr_count($src,'checkoutReceipt(')===2);
verifyCheckout(substr_count($src,'finishWalletOrder(')===7);
verifyCheckout(!str_contains($src,'update("payment_report", "payment_Status", "waiting"'));
echo "checkout: PASS ($n checks)\n";
