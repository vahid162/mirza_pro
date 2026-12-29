<?php

// This is an append-only record of successful purchase settlements. Existing
// invoices must not be used to seed it: their historic payouts are unknown.
return [
    'create' => <<<SQL
        invoice_id VARCHAR(200) NOT NULL PRIMARY KEY,
        buyer_id VARCHAR(100) NOT NULL,
        referrer_id VARCHAR(100) NOT NULL,
        source VARCHAR(12) NOT NULL,
        purchase_price DECIMAL(20,8) NOT NULL,
        rate_percent DECIMAL(12,6) NOT NULL,
        commission_amount INT UNSIGNED NOT NULL,
        points TINYINT UNSIGNED NOT NULL,
        first_buyer_id VARCHAR(100) NULL,
        created_at BIGINT UNSIGNED NOT NULL,
        UNIQUE KEY first_commission (first_buyer_id),
        KEY buyer_history (buyer_id),
        KEY referrer_history (referrer_id, created_at)
        SQL,
    'options' => 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin',
];
