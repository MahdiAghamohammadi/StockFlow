<?php

return [
    'permissions' => [
        'users.view', 'users.update', 'roles.view', 'roles.create',
        'roles.update', 'roles.delete', 'roles.assign', 'permissions.view',
        'categories.view', 'categories.create', 'categories.update', 'categories.delete',
        'products.view', 'products.create', 'products.update', 'products.delete',
        'orders.view', 'orders.create', 'orders.confirm', 'orders.fulfill', 'orders.cancel',
        'inventory.view', 'inventory.stock_in', 'inventory.stock_out', 'inventory.transfer',
        'warehouses.view', 'warehouses.create', 'warehouses.update', 'warehouses.delete',
    ],
    'system_roles' => ['admin', 'staff'],
];
