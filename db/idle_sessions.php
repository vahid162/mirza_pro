<?php
function idleConversation(array $user, int $minutes, int $now, bool $admin, $text, $callback): bool
{
    $step = $user['step'] ?? '';
    $last = (int)($user['last_message_time'] ?? 0);
    $protected = ['none','home','','cart_to_cart_user','getresidcurrency','getprice',
        'get_step_payment','get_step_payment_service','get_step_payment_buy',
        'gettextticket','getextsupport','getmessageAsuser'];
    return !$admin && $minutes>0 && $last>0 && $now-$last > $minutes*60
        && !in_array($step,$protected,true) && $callback!=='start'
        && !in_array($text,['/start','start'],true) && !str_starts_with((string)$text,'/start ');
}

function closeIdleConversation(PDO $pdo, array $user, int $now): bool
{
    // Match the exact state that was evaluated. Never overwrite another handler's newer draft.
    $q = $pdo->prepare("UPDATE user SET Processing_value='0', Processing_value_one='0',
        Processing_value_tow='0', Processing_value_four='0', step='home',last_message_time=?,message_count='1'
        WHERE id=? AND step=? AND last_message_time=?
        AND Processing_value=? AND Processing_value_one=? AND Processing_value_tow=? AND Processing_value_four=?");
    $q->execute([$now,$user['id'],$user['step'],$user['last_message_time'],$user['Processing_value'],
        $user['Processing_value_one'],$user['Processing_value_tow'],$user['Processing_value_four']]);
    clearSelectCache('user');
    return $q->rowCount()===1;
}
