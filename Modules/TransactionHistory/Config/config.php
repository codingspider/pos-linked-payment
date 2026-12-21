<?php

return [
    'name' => 'TransactionHistory',
    'module_version' => '1.0',
    // transaction columns never shown as "changed"
    'ignore_fields' => ['id', 'business_id', 'created_at', 'updated_at', 'invoice_token'],
];
