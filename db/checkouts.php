<?php
require_once __DIR__ . '/commissions.php';

// Everything inside this transaction is local SQL. Panel and Telegram requests happen after commit.
function checkoutTransaction(callable $work)
{
    global $pdo;
    $outer = $pdo->inTransaction();
    if ($outer) $pdo->exec('SAVEPOINT checkout_work');
    else $pdo->beginTransaction();
    try {
        $result = $work($pdo);
        if ($result === false) {
            if ($outer) $pdo->exec('ROLLBACK TO SAVEPOINT checkout_work');
            else $pdo->rollBack();
        } elseif (!$outer) $pdo->commit();
        if ($outer) $pdo->exec('RELEASE SAVEPOINT checkout_work');
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            if ($outer) $pdo->exec('ROLLBACK TO SAVEPOINT checkout_work');
            else $pdo->rollBack();
        }
        throw $e;
    } finally {
        foreach (['user','invoice','service_other','discountsell','giftcodeconsumed','payment_report','discount'] as $table) clearSelectCache($table);
    }
}

function checkoutAmount($value): ?int
{
    if (!is_numeric($value) || !is_finite((float)$value) || $value < 0 || $value > 2147483647) return null;
    return (int)round($value);
}

function savePaymentAttempt(PDOStatement $stmt, array $values, array $user): bool
{
    return checkoutTransaction(function ($pdo) use ($stmt,$values,$user) {
        [$owner,$order,,$amount] = $values;
        if ((string)$owner !== (string)$user['id'] || !checkoutAmount($amount)) return false;
        $check = $pdo->prepare("SELECT id FROM payment_report WHERE id_order=? FOR UPDATE");
        $check->execute([$order]);
        if ($check->fetchColumn() !== false) return false;
        $stmt->execute($values);
        return $stmt->rowCount() === 1 && linkPaymentToOrder($order, $user);
    });
}

function linkPaymentToOrder(string $order_id, $user): bool
{
    global $pdo;
    if ($user['step'] === 'get_step_payment_buy') {
        [$table,$id] = ['invoice','id_invoice'];
    } elseif ($user['step'] === 'get_step_payment_service') {
        [$table,$id] = ['service_other','id'];
    } elseif ($user['step'] === 'get_step_payment') {
        return true;
    } else return false;
    $check = $pdo->prepare("SELECT * FROM $table WHERE $id=? FOR UPDATE");
    $check->execute([$user['Processing_value_one']]);
    $rows = $check->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== 1 || (string)$rows[0]['id_user'] !== (string)$user['id']
        || ($rows[0]['Status'] ?? $rows[0]['status']) !== 'unpaid'
        || !in_array($rows[0]['id_payment'], [null,'','none'],true)
        || (string)$rows[0]['payable_amount'] !== (string)$user['Processing_value']) return false;
    $s = $pdo->prepare("UPDATE $table SET id_payment=? WHERE $id=? AND id_user=? AND status='unpaid'");
    $s->execute([$order_id,$user['Processing_value_one'],$user['id']]);
    if ($s->rowCount() !== 1) return false;
    step('home',$user['id']);
    return true;
}

function checkoutReceipt($order, $owner, string $method, ?string $note)
{
    return checkoutTransaction(function ($pdo) use ($order,$owner,$method,$note) {
        $check = $pdo->prepare("SELECT * FROM payment_report WHERE id_order=? FOR UPDATE");
        $check->execute([$order]);
        $rows = $check->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1 || !in_array($method,['cart to cart','arze digital offline'],true)) return false;
        $stmt = $pdo->prepare("UPDATE payment_report SET payment_Status='waiting',at_updated=?,dec_not_confirmed=COALESCE(?,dec_not_confirmed)
            WHERE id=? AND id_user=? AND Payment_Method=? AND payment_Status='Unpaid' AND COALESCE(bottype,'')=''");
        $stmt->execute([date('Y/m/d H:i:s'),$note,$rows[0]['id'],$owner,$method]);
        return $stmt->rowCount()===1 ? $rows[0] : false;
    });
}

function starQuoteMatches(array $row, array $event, $user): bool
{
    $quote = json_decode((string)($row['dec_not_confirmed'] ?? ''), true);
    return ($row['Payment_Method'] ?? '') === 'Star Telegram' && ($row['payment_Status'] ?? '') === 'Unpaid'
        && empty($row['bottype']) && (string)$row['id_user'] === (string)$user && !empty($user)
        && ($event['currency'] ?? '') === 'XTR' && !empty($event['invoice_payload'])
        && $row['id_order'] === $event['invoice_payload'] && is_int($event['total_amount'] ?? null)
        && $event['total_amount'] > 0 && ($quote['stars'] ?? null) === $event['total_amount'];
}

function checkoutStars(array $event, $owner, bool $settle)
{
    return checkoutTransaction(function ($pdo) use ($event,$owner,$settle) {
        $q = $pdo->prepare("SELECT * FROM payment_report WHERE id_order=? FOR UPDATE");
        $q->execute([$event['invoice_payload'] ?? '']);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1 || !starQuoteMatches($rows[0],$event,$owner)) return false;
        if (!$settle) return $rows[0];
        $charge = $event['telegram_payment_charge_id'] ?? '';
        if (!is_string($charge) || $charge==='') return false;
        $key = hash('sha256',$charge);
        $mark = $pdo->prepare("INSERT IGNORE INTO config (scope,name,value) VALUES ('settlement',?,?)");
        $mark->execute([$key,$rows[0]['id_order']]);
        if ($mark->rowCount()!==1 || !claimPaymentPaid($rows[0]['id_order'],'Star Telegram',$owner)) return false;
        $save = $pdo->prepare('UPDATE payment_report SET dec_not_confirmed=? WHERE id=?');
        $save->execute([json_encode(['stars'=>$event['total_amount'],'charge'=>$key]),$rows[0]['id']]);
        return $rows[0];
    });
}

function checkoutGift($owner, string $code)
{
    return checkoutTransaction(function ($pdo) use ($code,$owner) {
        $q = $pdo->prepare("SELECT * FROM discount WHERE code=? FOR UPDATE");
        $q->execute([$code]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1 || !checkoutAmount($rows[0]['price'])) return false;
        $q = $pdo->prepare("SELECT 1 FROM giftcodeconsumed WHERE id_user=? AND code=? FOR UPDATE");
        $q->execute([$owner,$code]);
        if ($q->fetchColumn()) return false;
        $q = $pdo->prepare("UPDATE discount SET limitused=COALESCE(CAST(limitused AS UNSIGNED),0)+1
            WHERE code=? AND COALESCE(CAST(limitused AS UNSIGNED),0)<CAST(limituse AS UNSIGNED)");
        $q->execute([$code]);
        if ($q->rowCount()!==1) return false;
        $pdo->prepare('INSERT INTO giftcodeconsumed (id_user,code) VALUES (?,?)')->execute([$owner,$code]);
        addBalance($owner,$rows[0]['price']);
        return $rows[0];
    });
}

function reserveRenewal(array $user, $username, array $product, array $old, $price, $payable, $coupon, $quote, $type='extend_user')
{
    return checkoutTransaction(function ($pdo) use ($user,$username,$product,$old,$price,$payable,$coupon,$quote,$type) {
        $uid = $user['id'];
        $amount = checkoutAmount($price);
        if ($amount===null || ($payable!==null && !checkoutAmount($payable))) return false;
        $lock = $pdo->prepare("UPDATE user SET Processing_value='' WHERE id=? AND BINARY Processing_value=BINARY ? AND BINARY Processing_value_four <=> BINARY ?");
        $lock->execute([$uid,$user['Processing_value'],$user['Processing_value_four'] ?? null]);
        if ($lock->rowCount()!==1 || ($coupon!==null && !consumeDiscountCode($coupon,$uid,$quote,'extend'))) return false;
        if ($payable===null && !deductBalance($user,$amount)) return false;
        $value = json_encode(['volumebuy'=>$product['Volume_constraint'],'Service_time'=>$product['Service_time'],
            'oldvolume'=>$old['data_limit'],'oldtime'=>$old['expire'],'code_product'=>$product['code_product'],
            'id_order'=>bin2hex(random_bytes(6)), 'discount_code'=>$coupon], JSON_THROW_ON_ERROR);
        $s = $pdo->prepare("INSERT INTO service_other (id_user,username,value,type,time,price,status,output,payable_amount) VALUES (?,?,?,?,?,?,?,'',?)");
        $s->execute([$uid,$username,$value,$type,date('Y/m/d H:i:s'),$amount,$payable===null?'processing':'unpaid',$payable]);
        $id = $pdo->lastInsertId();
        if ($coupon!==null && !bindOrderDiscount('service_other',$id,$uid,$coupon)) return false;
        return $id;
    });
}

function activateMiniInvoice($id, $owner, $username, ?array &$commission = null): bool
{
    $commission = null;
    return checkoutTransaction(function ($pdo) use ($id, $owner, $username, &$commission) {
        $s = $pdo->prepare("UPDATE invoice SET Status = 'active'
            WHERE id_invoice = ? AND id_user = ? AND username = ? AND Status = 'review'");
        $s->execute([$id, $owner, $username]);
        if ($s->rowCount() !== 1) return false;
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $s = $pdo->prepare('SELECT * FROM invoice WHERE id_invoice = ? AND id_user = ?' . $lock);
        $s->execute([$id, $owner]);
        $invoice = $s->fetch(PDO::FETCH_ASSOC);
        if (!$invoice || $invoice['username'] !== $username) return false;
        $commission = mirzaSettleReferral($invoice, 'miniapp');
        return true;
    });
}

function finishWalletOrder(string $kind, $id, $owner, array $outcome, ?array &$commission = null): bool
{
    $commission = null;
    return checkoutTransaction(function ($pdo) use ($kind,$id,$owner,$outcome,&$commission) {
        $invoice = $kind==='invoice';
        [$key,$price] = $invoice ? ['id_invoice','price_product'] : ['id','price'];
        if (!in_array($kind,['invoice','service_other'],true)) return false;
        $s = $pdo->prepare("SELECT * FROM $kind WHERE $key=? AND id_user=? AND status='processing' FOR UPDATE");
        $s->execute([$id,$owner]);
        $rows = $s->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)!==1) return false;
        $ok = ($outcome['status'] ?? false)===true;
        $ambiguous = !empty($outcome['outcome_unknown']) || !is_bool($outcome['status'] ?? null)
            || (!$ok && !empty($outcome['username']));
        $state = $ambiguous ? 'review' :
            ($ok ? ($invoice?'active':'paid') : ($invoice?'Unsuccessful':'failed'));
        if (!$ok && $state!=='review') {
            addBalance($owner,$rows[0][$price]);
        }
        if (!$invoice) {
            $pdo->prepare("UPDATE service_other SET output=? WHERE id=? AND id_user=?")
                ->execute([json_encode(['status'=>$state]),$id,$owner]);
        }
        $s = $pdo->prepare("UPDATE $kind SET status=? WHERE $key=? AND id_user=? AND status='processing'");
        $s->execute([$state,$id,$owner]);
        if ($s->rowCount()!==1) return false;
        if ($invoice && $state === 'active') {
            $commission = mirzaSettleReferral($rows[0], 'wallet');
        }
        if (!$ok && $state!=='review' && !releaseOrderDiscount($kind,$id,$owner)) {
            throw new RuntimeException('Reservation needs review');
        }
        return true;
    });
}

function reserveExtra(array $user, $username, string $kind, $value, $price, $messageId)
{
    return checkoutTransaction(function ($pdo) use ($user,$username,$kind,$value,$price,$messageId) {
        $amount = checkoutAmount($price);
        if ($amount===null || !ctype_digit((string)$messageId) || !$messageId) return false;
        // A button is valid once per message. The user may have other drafts open.
        $key = hash('sha256','extra:'.$user['id'].':'.$messageId);
        $mark = $pdo->prepare("INSERT IGNORE INTO config (scope,name,value) VALUES ('settlement',?,?)");
        $mark->execute([$key,$kind]);
        if ($mark->rowCount()!==1 || !deductBalance($user,$amount)) return false;
        if ($kind==='extra_not_user') {
            $lock = $pdo->prepare("UPDATE user SET Processing_value='' WHERE id=? AND BINARY Processing_value=BINARY ?");
            $lock->execute([$user['id'],$user['Processing_value']]);
            if ($lock->rowCount()!==1) return false;
        }
        $s = $pdo->prepare("INSERT INTO service_other (id_user,username,value,type,time,price,status,output) VALUES (?,?,?,?,?,?,'processing','')");
        $s->execute([$user['id'],$username,$value,$kind,date('Y/m/d H:i:s'),$amount]);
        return $pdo->lastInsertId();
    });
}
