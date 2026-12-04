<x-tab :href="route('staff.plans')" :on="request()->routeIs('staff.plans*')">Plans</x-tab>
<x-tab :href="route('staff.tax-rules')" :on="request()->routeIs('staff.tax-rules*')">Tax rules</x-tab>
<x-tab :href="route('staff.service-area')" :on="request()->routeIs('staff.service-area*')">Service area</x-tab>
