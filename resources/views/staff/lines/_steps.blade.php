{{-- Every step of a line with the carrier's answer. Expects $line. --}}
<x-section class="full" title="History" lead="Every step, with the carrier's answer. Calls are also in the call log." flush>
    @if ($line->events->isEmpty())
        <p class="empty">Nothing yet.</p>
    @else
        <div class="table-scroll"><table>
            <thead><tr><th>When</th><th>What</th><th>Detail</th><th>By</th></tr></thead>
            <tbody>
            @foreach ($line->events as $e)
                <tr>
                    <td>{{ Fmt::dateTime($e->created_at) }}</td>
                    <td class="wrap">@if ($e->event === 'step_failed' || $e->event === 'alert')<span class="badge bad">{{ $e->event === 'alert' ? 'Alert' : 'Failed' }}</span> @endif{{ $e->summary }}</td>
                    <td class="wrap code">{{ collect($e->detail ?? [])->map(fn ($v, $k) => Fmt::label($k).': '.(is_scalar($v) ? $v : json_encode($v)))->implode(' · ') }}</td>
                    <td class="wrap">{{ \Illuminate\Support\Str::before($e->by, ' <') }}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    @endif
</x-section>
