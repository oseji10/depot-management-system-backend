<?php

namespace App\Support;

/**
 * Every permission the platform knows about. Permissions are global; roles are per store.
 * Later modules add their permissions here.
 */
class Permissions
{
    public const CATALOGUE = [
        'Organization' => [
            'branches.view', 'branches.create', 'branches.update', 'branches.delete',
            'warehouses.view', 'warehouses.create', 'warehouses.update', 'warehouses.delete',
            'users.view', 'users.create', 'users.update',
            'roles.view', 'roles.manage',
            'audit.view', 'business.manage',
        ],
        'Catalogue' => [
            'products.view', 'products.manage',
            'pricing.view', 'pricing.manage',
        ],
        'Inventory' => [
            'inventory.view', 'inventory.adjust', 'inventory.approve', 'inventory.transfer', 'inventory.count',
            'goods-receipts.view', 'goods-receipts.record', 'goods-receipts.post', 'goods-receipts.reverse',
            'containers.view', 'containers.manage',
        ],
        'Purchasing' => [
            'purchasing.view', 'purchasing.manage',
        ],
        'Sales' => [
            'sales.view', 'sales.create', 'sales.discount', 'sales.refund', 'sales.import', 'sales.amend',
            // Agreeing to credit the depot has let out of the door. Give it to whoever signs off on credit.
            'sales.approve_credit',
            'terminals.view', 'terminals.manage',
            'customers.view', 'customers.manage',
            'proformas.view', 'proformas.manage',
        ],
        'Van sales' => [
            'trips.view', 'trips.manage', 'targets.view', 'targets.manage',
        ],
        'Rebates' => [
            'rebates.view', 'rebates.configure', 'rebates.calculate', 'rebates.approve', 'rebates.settle',
        ],
        'Accounting' => [
            'accounts.view', 'accounts.manage', 'journals.create', 'journals.post', 'journals.reverse', 'periods.close',
            'expenses.view', 'expenses.create', 'expenses.manage', 'expenses.approve', 'reports.view',
        ],
        'HR' => [
            'employees.view', 'employees.manage', 'payroll.view', 'payroll.manage', 'payroll.approve', 'payroll.pay',
            'staff-charges.view', 'staff-charges.manage', 'staff-charges.approve',
            'overtime.view', 'overtime.manage', 'overtime.approve',
        ],
        'Fleet' => [
            'deliveries.view', 'deliveries.manage', 'vehicles.view', 'vehicles.manage',
            'imprest.view', 'imprest.manage', 'fuel.view', 'fuel.manage',
        ],
    ];

    public static function all(): array
    {
        return array_merge(...array_values(self::CATALOGUE));
    }

    /** Starting-point roles copied into every new store. Stores can edit them or add their own. */
    /** The hidden key a standard role is recognised by, whatever it is later renamed to. */
    public static function roleKey(string $name): string
    {
        return in_array($name, ['Van Salesman', 'Field Sales'], true) ? 'van_salesman' : \Illuminate\Support\Str::slug($name, '_');
    }

    public static function roleTemplates(): array
    {
        $all = self::all();
        $views = array_values(array_filter($all, fn ($p) => str_ends_with($p, '.view')));

        return [
            'Owner' => $all,
            // Adding to a sale after the fact (sales.amend) is kept to accountants and cashiers (and the Owner).
            'Administrator' => array_values(array_diff($all, ['sales.amend'])),
            'Depot Manager' => array_values(array_diff($all, ['roles.manage', 'business.manage', 'sales.amend'])),
            // Accountants can do everything an administrator can. Leave their branches empty to give them every branch;
            // tick branches on the Users page to keep one to those branches only.
            'Accountant' => $all,
            'Inventory Officer' => [
                'branches.view', 'warehouses.view', 'products.view', 'products.manage', 'pricing.view',
                'inventory.view', 'inventory.adjust', 'inventory.transfer', 'inventory.count', 'containers.view', 'containers.manage',
                'purchasing.view', 'purchasing.manage', 'goods-receipts.view', 'goods-receipts.record', 'goods-receipts.post',
                'trips.view', 'trips.manage',
            ],
            'Sales Cashier' => [
                'branches.view', 'warehouses.view', 'products.view', 'inventory.view', 'customers.view', 'customers.manage', 'sales.view', 'sales.create', 'sales.amend', 'containers.view', 'containers.manage', 'proformas.view', 'proformas.manage',
            ],
            // Van salesmen and drivers. They can only sell from their own van, and only see their own sales.
            'Van Salesman' => ['products.view', 'customers.view', 'customers.manage', 'sales.view', 'sales.create', 'expenses.view', 'expenses.create', 'proformas.view', 'proformas.manage'],
            'Warehouse Officer' => [
                'warehouses.view', 'products.view', 'inventory.view', 'inventory.transfer', 'inventory.count', 'containers.view', 'containers.manage',
                'purchasing.view', 'goods-receipts.view', 'goods-receipts.record', 'trips.view', 'trips.manage',
            ],
            'Delivery Coordinator' => ['sales.view', 'deliveries.view', 'deliveries.manage', 'vehicles.view', 'vehicles.manage'],
            'Driver' => ['deliveries.view'],
            'HR Officer' => ['users.view', 'employees.view', 'employees.manage', 'payroll.view', 'payroll.manage', 'staff-charges.view', 'staff-charges.manage', 'overtime.view', 'overtime.manage', 'targets.view'],
            'Auditor' => array_values(array_unique(array_merge($views, ['audit.view', 'reports.view']))),
        ];
    }
}
