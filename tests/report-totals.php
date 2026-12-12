<?php
// Execute production report SQL against synthetic data without loading bot configuration.
if (PHP_SAPI !== 'cli') exit(1);
error_reporting(E_ALL);
set_error_handler(static function ($level,$message,$file,$line): never {
    throw new ErrorException($message, 0, $level, $file, $line);
});
$admin = file_get_contents(__DIR__ . '/../admin.php');
$daily = file_get_contents(__DIR__ . '/../cronbot/statusday.php');
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE invoice (id_user TEXT, Status TEXT COLLATE NOCASE, name_product TEXT, time_sell INTEGER, price_product INTEGER, Volume INTEGER, Service_location TEXT)');
$pdo->exec('CREATE TABLE service_other (type TEXT, status TEXT COLLATE NOCASE, price INTEGER, time INTEGER)');
$pdo->exec('CREATE TABLE user (id TEXT, Balance INTEGER, agent TEXT, username TEXT)');
$pdo->exec('CREATE TABLE payment_report (payment_Status TEXT, Payment_Method TEXT, price INTEGER, id_user TEXT)');
$checks = 0;
function reportCheck(bool $ok, string $test): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($test);
    ++$checks;
}
function reportRows(string $sql, bool $daily = false): array
{
    global $pdo;
    // Adapt only the MySQL time functions to the numeric fixture timestamps.
    $sql = str_replace(['NOW() - INTERVAL 1 HOUR', 'FROM_UNIXTIME(time_sell)', "{\$textbotlang['common']['labels']['testServiceName']}"],
        ['10','time_sell','test'], $sql);
    $stmt = $pdo->prepare($sql);
    $args = $daily
        ? [':startDate'=>10, ':endDate'=>20, ':testName'=>'test', ':location'=>'panel',
           ':startDate1'=>10, ':endDate1'=>20, ':startDate2'=>10, ':endDate2'=>20]
        : [':requestedDate'=>10, ':requestedDateend'=>20];
    foreach ($args as $name=>$value) {
        if (preg_match('/' . $name . '\b/', $sql)) $stmt->bindValue($name, $value);
    }
    $stmt->execute();
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}
preg_match_all('/"([^"]*SELECT COUNT\(\*\) AS count,\s*COALESCE\(SUM\([^)]+\),0\) as sum FROM (?:invoice|service_other)[^"]*)"/i', $admin, $matches);
$periodQueries = $matches[1];
reportCheck(count($periodQueries) === 30, 'six periods each have five numeric totals');
foreach ($periodQueries as $sql) {
    $row = reportRows($sql);
    reportCheck($row['count'] === 0 && number_format($row['sum'], 0) === '0', 'empty period total');
}
preg_match_all('/"SELECT (COALESCE\(SUM\([^)]+\),0\) AS .SUM\([^)]+\).) FROM (invoice|payment_report)/', $admin, $raw, PREG_SET_ORDER);
reportCheck(count($raw) === 7, 'unaliased report queries retain legacy names');
foreach ($raw as [, $expression, $table]) {
    $row = $pdo->query("SELECT $expression FROM $table")->fetch(PDO::FETCH_ASSOC);
    reportCheck(in_array(array_key_first($row), ['SUM(price)','SUM(price_product)','SUM(Volume)'],true)
        && current($row) === 0, 'legacy key and empty aggregate');
}
preg_match('/select\("user", "(COALESCE\(SUM\(Balance\)[^"]+)"/', $admin, $wallet);
reportCheck($pdo->query("SELECT {$wallet[1]} FROM user")->fetch(PDO::FETCH_ASSOC) === ['SUM(Balance)'=>0], 'empty balance report');
preg_match_all('/\$(sql(?:Invoices|Extensions|TopAgents|Panel)) = "([^"]+)";/', $daily, $jobs, PREG_SET_ORDER);
reportCheck(count($jobs) === 4, 'four daily report aggregates');
foreach ($jobs as [, $name, $sql]) {
    if ($name === 'sqlTopAgents') continue;
    $row = reportRows($sql, true);
    reportCheck($row['total_price'] === 0 && ($name === 'sqlExtensions' || $row['total_volume'] === 0), 'empty daily aggregate');
}
$pdo->exec("INSERT INTO user VALUES ('7',0,'n','fixture')");
$invoice = $pdo->prepare("INSERT INTO invoice VALUES ('7',?, 'plan',15,10,3,'panel')");
$service = $pdo->prepare('INSERT INTO service_other VALUES (?,?,10,15)');
$excluded = ['pending','processing','fulfilling','review','Unpaid','failed','Unsuccessful'];
foreach ([...$excluded,'active','end_of_volume','disablebyadmin'] as $state) $invoice->execute([$state]);
foreach (['change_location', 'extra_user', 'extra_time_user', 'extend_user'] as $type) {
    foreach ([...$excluded,'paid',null,''] as $state) $service->execute([$type,$state]);
}
foreach ($periodQueries as $sql) {
    $row = reportRows($sql);
    reportCheck($row['count'] === 3 && $row['sum'] === 30, 'history retained, pending and failed orders excluded');
}
foreach ($jobs as [, $name, $sql]) {
    $row = reportRows($sql, true);
    $ok = match ($name) {
        'sqlExtensions' => $row['total_price'] === 30 && $row['count'] === 3,
        'sqlTopAgents' => $row['total_spent'] === 20,
        default => $row['total_price'] === 20 && $row['total_volume'] === 6,
    };
    reportCheck($ok, 'daily totals and historical paid defaults');
}
echo "Report totals: PASS ($checks checks)\n";
