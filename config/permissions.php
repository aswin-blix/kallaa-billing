<?php

/*
| What each role may do. Checked with Gate / $user->can('ability').
| Owners see every store in their account; managers and cashiers only the
| stores they are assigned to (store_user). Row-level security enforces the
| store boundary in the database; these abilities control actions inside it.
*/

return [
    'owner' => [
        'billing.use',
        'cash.manage',
        'billing.change-price',
        'billing.cancel',
        'billing.review',
        'documents.manage',
        'staff.manage',
        'staff.manage-managers',
        'counters.manage',
        'masters.manage',
        'stock.manage',
        'reports.view',
        'settings.store',
    ],

    'manager' => [
        'billing.use',
        'cash.manage',
        'billing.change-price',
        'billing.cancel',
        'billing.review',
        'documents.manage',
        'staff.manage',
        'counters.manage',
        'masters.manage',
        'stock.manage',
        'reports.view',
    ],

    'cashier' => [
        'billing.use',
    ],
];
