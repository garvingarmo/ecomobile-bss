<?php

namespace App\Staff;

use App\Models\User;

/**
 * The staff side menu, in one place. Add a page: one line in its group (label, route, the routes that mark it as the
 * current page, and the roles that see it; null = everyone). A group with no visible item is not shown.
 */
final class Menu
{
    /** @return array<string, list<array{label: string, route: string, params?: array, on: list<string>, roles: ?list<string>}>> */
    public static function groups(): array
    {
        return [
            'Overview' => [
                ['label' => 'Home', 'route' => 'staff.home', 'on' => ['staff.home'], 'roles' => null],
            ],
            'Customers' => [
                ['label' => 'Customers', 'route' => 'staff.customers', 'on' => ['staff.customers', 'staff.customers.show', 'staff.customers.edit', 'staff.customers.new', 'staff.lookup', 'staff.lookup.show', 'staff.telgoo5.lookup'], 'roles' => ['csr']],
                ['label' => 'Approvals', 'route' => 'staff.approvals', 'on' => ['staff.approvals'], 'roles' => ['csr_manager']],
                ['label' => 'Lines', 'route' => 'staff.lines', 'on' => ['staff.lines', 'staff.lines.show'], 'roles' => ['csr']],
                ['label' => 'Port-ins', 'route' => 'staff.port-ins', 'on' => ['staff.port-ins'], 'roles' => ['csr']],
                ['label' => 'New activation', 'route' => 'staff.orders.new', 'on' => ['staff.orders.new', 'staff.lines.new', 'staff.customers.new'], 'roles' => ['admin']],
                ['label' => 'Order queue', 'route' => 'staff.orders.queue', 'on' => ['staff.orders.queue', 'staff.orders.show'], 'roles' => ['admin']],
                ['label' => 'Add a line', 'route' => 'staff.orders.add-line', 'on' => ['staff.orders.add-line', 'staff.customers.activate'], 'roles' => ['admin']],
            ],
            'Inventory' => [   // was "SIMs" (owner, Dec 14 2026)
                ['label' => 'SIM lookup', 'route' => 'staff.sims.lookup', 'on' => ['staff.sims.lookup*'], 'roles' => null],
                ['label' => 'SIM codes', 'route' => 'staff.sims.codes', 'on' => ['staff.sims.codes*'], 'roles' => ['csr']],
                ['label' => 'SIM inventory', 'route' => 'staff.inventory', 'on' => ['staff.inventory*'], 'roles' => ['csr', 'inventory']],
                ['label' => 'Device check', 'route' => 'staff.devices.check', 'on' => ['staff.devices.check*'], 'roles' => ['csr', 'inventory']],
            ],
            'Catalog' => [
                ['label' => 'Plans', 'route' => 'staff.plans', 'on' => ['staff.plans*'], 'roles' => ['csr']],
                ['label' => 'Tax rules', 'route' => 'staff.tax-rules', 'on' => ['staff.tax-rules*'], 'roles' => ['csr']],
                ['label' => 'Service area', 'route' => 'staff.service-area', 'on' => ['staff.service-area*'], 'roles' => ['csr']],
            ],
            'Carriers' => [
                ['label' => 'Carriers', 'route' => 'staff.carriers', 'on' => ['staff.carriers*'], 'roles' => ['csr']],
                ['label' => 'Queue', 'route' => 'staff.queue', 'on' => ['staff.queue*'], 'roles' => ['csr']],
                ['label' => 'Call log', 'route' => 'staff.calls', 'on' => ['staff.calls*'], 'roles' => ['csr']],
            ],
            'System' => [
                ['label' => 'Settings', 'route' => 'staff.settings', 'params' => ['security'], 'on' => ['staff.settings*'], 'roles' => ['admin']],
                ['label' => 'Health', 'route' => 'staff.health', 'on' => ['staff.health'], 'roles' => null],
                ['label' => 'My password', 'route' => 'staff.password', 'on' => ['staff.password*'], 'roles' => null],
            ],
        ];
    }

    /** The groups and items this user may see. */
    public static function for(User $user): array
    {
        $out = [];
        foreach (self::groups() as $group => $items) {
            $items = array_values(array_filter($items, fn ($i) => $i['roles'] === null || $user->hasRole(...$i['roles'])));
            if ($items) {
                $out[$group] = $items;
            }
        }

        return $out;
    }
}
