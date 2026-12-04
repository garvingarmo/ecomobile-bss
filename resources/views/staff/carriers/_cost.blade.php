@if ($plan->exists)
    <div class="card">
        <h2>Wholesale cost</h2>
        <div class="table-wrap" style="margin-bottom:14px">
            <table>
                <thead><tr><th>From</th><th>To</th><th>Per month</th><th>Set by</th><th>Note</th></tr></thead>
                <tbody>
                @forelse ($plan->costs as $c)
                    <tr><td>{{ $c->effective_from->format('M j, Y') }}</td><td>{{ $c->effective_to?->format('M j, Y') ?? 'now' }}</td><td>${{ number_format($c->monthly_cents / 100, 2) }}</td><td class="small">{{ $c->set_by }}</td><td class="small">{{ $c->note }}</td></tr>
                @empty
                    <tr><td colspan="5" class="muted">No cost yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <form method="post" action="{{ route('staff.carriers.plans.cost', [$carrier, $plan]) }}" class="actions">
            @csrf
            <input type="text" name="monthly" inputmode="decimal" placeholder="$ per month" required style="width:150px">
            <input type="date" name="effective_from" value="{{ now()->toDateString() }}" required style="width:auto;min-height:46px;border:1.5px solid var(--line);border-radius:10px;padding:0 10px">
            <input type="text" name="note" placeholder="Note (e.g. contract amendment)" style="flex:1;min-width:180px">
            <button class="btn ghost" type="submit">Set cost</button>
        </form>
    </div>
@endif
