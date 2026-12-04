<div class="actions" style="margin-bottom:12px">
    <a class="btn {{ request()->routeIs('staff.plans*') ? '' : 'ghost' }}" style="min-height:36px;padding:0 12px" href="{{ route('staff.plans') }}">Plans</a>
    <a class="btn {{ request()->routeIs('staff.tax-rules*') ? '' : 'ghost' }}" style="min-height:36px;padding:0 12px" href="{{ route('staff.tax-rules') }}">Tax rules (fallback)</a>
    <a class="btn {{ request()->routeIs('staff.service-area*') ? '' : 'ghost' }}" style="min-height:36px;padding:0 12px" href="{{ route('staff.service-area') }}">Service area</a>
</div>
