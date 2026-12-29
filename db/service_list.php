<?php

// Both menus show the same invoices. Fetch one extra visible row to decide
// whether Next is available without counting unrelated, hidden invoices.
function mirzaServiceList($owner, $messageId, string $callback, int $currentPage, bool $renewal, bool $showNotes, bool $allowImport = false): void
{
    global $pdo, $textbotlang;

    $suffix = $renewal ? '_extends' : '';
    $next = 'next_page' . $suffix;
    $previous = 'previous_page' . $suffix;
    $page = match ($callback) {
        $next => max(1, $currentPage) + 1,
        $previous => max(1, $currentPage - 1),
        default => 1,
    };
    $size = 20;
    $stmt = $pdo->prepare("SELECT id_invoice, username, note FROM invoice
        WHERE id_user = :owner AND Status IN ('active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold')
        ORDER BY time_sell DESC, id_invoice DESC LIMIT :limit OFFSET :offset");
    $stmt->bindValue(':owner', $owner, PDO::PARAM_STR);
    $stmt->bindValue(':limit', $size + 1, PDO::PARAM_INT);
    $stmt->bindValue(':offset', ($page - 1) * $size, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows && $page > 1) {
        // Old keyboards and invoices removed between taps can point past the end.
        $page = 1;
        $stmt->bindValue(':offset', 0, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $labels = $textbotlang['users'];
    $title = $renewal
        ? $labels['extend'][$rows ? 'selectOrderDirect' : 'emptyServiceforExtend']
        : $labels['sell'][$rows ? 'service_sell' : 'service_not_available'];
    $buttons = [];
    foreach (array_slice($rows, 0, $size) as $row) {
        $note = $showNotes && (string) $row['note'] !== '' ? ' | ' . $row['note'] : '';
        $buttons[] = [[
            'text' => '✨' . $row['username'] . $note . '✨',
            'callback_data' => ($renewal ? 'extend_' : 'product_') . $row['id_invoice'],
        ]];
    }
    if (!$renewal && $allowImport) {
        $buttons[] = [['text' => $labels['page']['notusernameme'], 'callback_data' => 'notusernameme']];
    }
    $nav = [];
    if (count($rows) > $size) {
        $nav[] = ['text' => $labels['page']['next'], 'callback_data' => $next];
    }
    if ($page > 1) {
        $nav[] = ['text' => $labels['page']['previous'], 'callback_data' => $previous];
    }
    if (!$renewal && $rows) {
        $nav[] = ['text' => $labels['search']['title'], 'callback_data' => 'searchservice'];
    }
    if ($nav) {
        $buttons[] = $nav;
    }
    $buttons[] = [[
        'text' => $renewal ? $labels['backbtn'] : $textbotlang['keyboard']['backToMainMenu'],
        'callback_data' => 'backuser',
    ]];
    $keyboard = json_encode(['inline_keyboard' => $buttons]);
    if ($page !== $currentPage) {
        update('user', 'pagenumber', $page, 'id', $owner);
    }
    if (in_array($callback, ['backorder', $next, $previous], true)) {
        Editmessagetext($owner, $messageId, $title, $keyboard);
    } else {
        sendmessage($owner, $title, $keyboard, 'html');
    }
}
