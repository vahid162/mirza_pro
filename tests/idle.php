<?php
require_once __DIR__.'/../db/idle_sessions.php';
$t = time();
$u = ['step'=>'sample','last_message_time'=>$t-3601];
if (!idleConversation($u,60,$t,false,null,null) || idleConversation($u,60,$t-1,false,'','')
    || idleConversation($u,0,$t,false,'','') || idleConversation($u,60,$t,true,'','')
    || idleConversation($u,60,$t,false,'/start abc','') || idleConversation($u,60,$t,false,null,'start')) throw new RuntimeException('Timeout boundary');
foreach (['home','getprice','get_step_payment','get_step_payment_buy','get_step_payment_service','getresidcurrency',
    'cart_to_cart_user','gettextticket','getextsupport','getmessageAsuser'] as $step) {
    if (idleConversation(['step'=>$step]+$u,60,$t,false,'','')) throw new RuntimeException('Protected step expired');
}
echo "Conversation policy: PASS (16 checks)\n";
