<x-tab :href="route('staff.carriers.show', $carrier)" :on="request()->routeIs('staff.carriers.show')">Overview</x-tab>
<x-tab :href="route('staff.carriers.plans', $carrier)" :on="request()->routeIs('staff.carriers.plans*')">Plans and features</x-tab>
<x-tab :href="route('staff.carriers.billing-codes', $carrier)" :on="request()->routeIs('staff.carriers.billing-codes*')">Billing codes</x-tab>
