@php($topups = request()->routeIs('staff.topups') || request('kind') === 'addon' || (isset($plan) && $plan instanceof \App\Models\Plan && $plan->kind === 'addon'))
<x-tab :href="route('staff.plans')" :on="request()->routeIs('staff.plans*') && ! $topups">Plans</x-tab>
<x-tab :href="route('staff.topups')" :on="$topups">Data top-ups</x-tab>
<x-tab :href="route('staff.tax-rules')" :on="request()->routeIs('staff.tax-rules*')">Tax rules</x-tab>
<x-tab :href="route('staff.service-area')" :on="request()->routeIs('staff.service-area*')">Service area</x-tab>
