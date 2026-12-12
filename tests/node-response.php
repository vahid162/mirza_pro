<?php
$source = file_get_contents(dirname(__DIR__) . '/function.php');
$start = strpos($source, 'function mirzaNodeWriteSucceeded(');
eval(substr($source, $start, strpos($source, 'function panelErrorText(', $start) - $start));
foreach ([false, null, [], ['status'=>526], ['status'=>200,'body'=>'<html>'], ['status'=>200,'body'=>'{"detail":"error"}'], ['error'=>'invalid'], ['status'=>200,'body'=>'{"success":false}']] as $item) {
    if (mirzaNodeWriteSucceeded($item)) throw new RuntimeException('Invalid node result accepted');
}
foreach ([['id'=>1,'status'=>'connected'],['status'=>204],['status'=>200,'body'=>'{}']] as $item) {
    if (!mirzaNodeWriteSucceeded($item)) throw new RuntimeException('Valid node update rejected');
}
echo "Node result checks passed\n";
