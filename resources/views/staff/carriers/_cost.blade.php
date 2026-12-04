@if ($plan->exists)
    <x-section title="Wholesale cost" lead="A new cost ends the current one the day before it starts." flush>
        @if ($plan->costs->isEmpty())
            <p class="empty">No cost yet.</p>
        @else
            <div class="table-scroll"><table>
                <thead><tr><th>From</th><th>To</th><th class="num">Per month</th><th>Set by</th><th>Note</th></tr></thead>
                <tbody>
                @foreach ($plan->costs as $c)
                    <tr><td>{{ Fmt::date($c->effective_from) }}</td><td>{{ $c->effective_to ? Fmt::date($c->effective_to) : 'Now' }}</td><td class="num">{{ Fmt::money($c->monthly_cents) }}</td><td>{{ $c->set_by }}</td><td class="wrap">{{ $c->note }}</td></tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
        @if (auth()->user()->hasRole('admin'))
            <form method="post" action="{{ route('staff.carriers.plans.cost', [$carrier, $plan]) }}" style="padding:16px 18px 18px;border-top:1px solid var(--line)">
                @csrf
                <div class="form-grid">
                    <div class="field"><label>Per month ($)</label><input type="text" name="monthly" inputmode="decimal" required></div>
                    <div class="field"><label>From</label><input type="date" name="effective_from" value="{{ now()->toDateString() }}" required></div>
                    <div class="field"><label>Note</label><input type="text" name="note" placeholder="e.g. contract amendment"></div>
                </div>
                <div class="form-foot"><button class="btn" type="submit">Set cost</button></div>
            </form>
        @endif
    </x-section>
@endif
