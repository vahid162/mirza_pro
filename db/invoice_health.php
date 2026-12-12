<?php

// This is an inventory, not an instruction to archive, reactivate or delete accounts.
function invoiceHealth(PDO $pdo, string $testName): array
{
    $q = $pdo->prepare("SELECT COUNT(*) AS open_total,
        COUNT(DISTINCT CASE WHEN p.id IS NULL THEN i.Service_location END) AS missing_panels,
        COALESCE(SUM(p.id IS NULL),0) AS without_panel,
        COALESCE(SUM(p.id IS NOT NULL AND COALESCE(p.status,'') <> 'active'),0) AS inactive_panel,
        COALESCE(SUM(p.id IS NULL AND i.name_product <> ?),0) AS skipped_missing,
        COALESCE(SUM(p.id IS NOT NULL AND p.status='active' AND i.name_product <> ?),0) AS with_active_panel,
        COALESCE(SUM(i.name_product <> ?),0) AS non_test,
        COALESCE(SUM(i.notifctions LIKE '%\"panel_action_review\"%'),0) AS action_review,
        COALESCE(SUM(i.notifctions LIKE '%\"retry_after\"%'),0) AS retrying
        FROM invoice i LEFT JOIN
          (SELECT name_panel, MIN(id) AS id, IF(COUNT(*)=1,MAX(status),'ambiguous') AS status
           FROM marzban_panel GROUP BY name_panel) p ON i.Service_location=p.name_panel
        WHERE i.Status IN ('active','end_of_time','end_of_volume','sendedwarn','send_on_hold')");
    $q->execute([$testName,$testName,$testName]);
    return array_map('intval',$q->fetch(PDO::FETCH_ASSOC));
}
