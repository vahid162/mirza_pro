<?php
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../db/checkouts.php';
require __DIR__ . '/../db/settlement.php';
require __DIR__ . '/../db/referral_gifts.php';
function clearSelectCache(...$args) {}
$source = file_get_contents(__DIR__ . '/../function.php');
$begin = strpos($source, 'function addBalance(');
$end = strpos($source, 'require_once', $begin);
eval(substr($source, $begin, $end - $begin));

$checks = 0;
function giftCheck($ok, string $test) {
    global $checks;
    if (!$ok) throw new RuntimeException($test);
    ++$checks;
}
function setupGift(): void {
    global $pdo;
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE user(id TEXT PRIMARY KEY, affiliates TEXT, Balance INTEGER, affiliatescount INTEGER, username TEXT DEFAULT 'demo');
        CREATE TABLE reagent_report(user_id INTEGER UNIQUE, reagent TEXT, get_gift INTEGER);
        CREATE TABLE affiliates(Discount TEXT,price_Discount TEXT);
        INSERT INTO user(id,affiliates,Balance,affiliatescount) VALUES ('1','2',100,0), ('2','0',500,9), ('3','2',50,0);
        INSERT INTO reagent_report VALUES (1,'2',0);
        INSERT INTO affiliates VALUES ('onDiscountaffiliates','100')");
}
function giftState(): array {
    global $pdo;
    return [$pdo->query("SELECT Balance FROM user ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
        $pdo->query('SELECT get_gift FROM reagent_report')->fetchAll(PDO::FETCH_COLUMN)];
}
setupGift();
giftCheck(mirzaReferralCount('2')===2 && mirzaReferralCount('1')===0, 'use current relationships');
$result=mirzaClaimReferralGift('1','2');
giftCheck($result===['state'=>'paid','amount'=>50,'referrer'=>'2','beforeBuyer'=>100,'beforeReferrer'=>500], 'report');
giftCheck(giftState()===[[150,550,50],[1]], 'both wallets');
giftCheck(mirzaClaimReferralGift('1','2')['state']==='claimed' && giftState()===[[150,550,50],[1]], 'replay');
foreach ([
    "UPDATE affiliates SET Discount='offDiscountaffiliates'" => 'disabled',
    "UPDATE affiliates SET price_Discount=NULL" => 'disabled',
    "UPDATE affiliates SET price_Discount='0'" => 'disabled',
    "UPDATE user SET affiliates='3' WHERE id='1'" => 'missing',
    "DELETE FROM user WHERE id='2'" => 'missing',
    "DELETE FROM reagent_report" => 'mismatch',
    "UPDATE reagent_report SET reagent='3'" => 'mismatch',
    "UPDATE reagent_report SET get_gift=1" => 'claimed',
] as $change => $want) {
    setupGift();
    $pdo->exec($change);
    $before=giftState();
    giftCheck(mirzaClaimReferralGift('1','2')['state']===$want, $change);
    giftCheck(giftState()===$before && !$pdo->inTransaction(), 'no partial claim');
}
foreach (['1','2'] as $full) {
    setupGift();
    $pdo->exec("UPDATE user SET Balance=2147483647 WHERE id='$full'");
    $before=giftState();
    $failed=false;
    try { mirzaClaimReferralGift('1','2'); } catch (RuntimeException $e) { $failed=true; }
    giftCheck($failed && giftState()===$before && !$pdo->inTransaction(), 'rollback including claim and prior credit');
}
setupGift();
giftCheck(mirzaReferralCounts([]) === [], 'empty API page');
giftCheck(mirzaReferralCounts(['1','2','3']) === [2=>2], 'one aggregate per API page');
giftCheck(mirzaReferrerPage(1) === [1,[['id'=>'2','username'=>'demo']],false], 'distinct referrers');
for ($i=10;$i<30;$i++) {
    $pdo->exec("INSERT INTO user(id,affiliates,Balance) VALUES ('$i','0',0),('x$i','$i',0)");
}
[$p1,$first,$more] = mirzaReferrerPage(1);
[$p2,$next,$more2] = mirzaReferrerPage(2);
[$p3,$last,$more3] = mirzaReferrerPage(3);
giftCheck([$p1,$p2,$p3] === [1,2,3] && $more && $more2 && !$more3, 'referral navigation');
giftCheck(count(array_unique(array_column(array_merge($first,$next,$last),'id')))===21, 'all referrers once');
giftCheck(mirzaReferrerPage(4)===[$p1,$first,$more], 'stale referrer button');
echo "Referral gift: PASS ($checks checks)\n";
