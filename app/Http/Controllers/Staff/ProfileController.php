<?php

namespace App\Http\Controllers\Staff;

use App\Models\CallerVerification;
use App\Models\Customer;
use App\Models\CustomerNote;
use App\Models\Line;
use App\Models\SensitiveAccess;
use App\Support\Fmt;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

/**
 * The customer profile's own actions (owner, Dec 9 2026): verify the caller (personal details stay hidden until then,
 * 30 minutes, as Maven's CPNI gate), notes, notification settings, the IDs kept until Telgoo5 is retired, a line's
 * device, the carrier's live status, and sending the eSIM QR to the customer.
 */
class ProfileController
{
    /** Verify the caller: the account PIN the caller gives, or photo ID in person; or look without verifying (reason, logged). */
    public function verify(Request $request, Customer $customer): RedirectResponse
    {
        $d = $request->validate(['method' => ['required', Rule::in(array_keys(CallerVerification::METHODS))],
            'pin' => ['nullable', 'required_if:method,pin', 'string', 'max:12'],
            'id_type' => ['nullable', 'required_if:method,photo_id', Rule::in(['drivers_license', 'state_id', 'passport', 'other'])],
            'reason' => ['nullable', 'required_if:method,skipped', 'string', 'min:5', 'max:255']],
            ['pin.required_if' => 'Enter the PIN the caller gives.', 'reason.required_if' => 'Say why you look without verifying the caller.']);
        $key = 'verify:'.$request->user()->id.':'.$customer->id;
        if ($d['method'] === 'pin') {
            if (RateLimiter::tooManyAttempts($key, 5)) {
                return back()->withErrors(['pin' => 'Too many wrong PINs: try again in '.ceil(RateLimiter::availableIn($key) / 60).' minutes, or verify another way.']);
            }
            if (! hash_equals((string) $customer->pin, trim((string) $d['pin']))) {
                RateLimiter::hit($key, 900);
                SensitiveAccess::create(['subject_type' => 'customer', 'subject_ref' => $this->ref($customer), 'what' => 'verify_failed',
                    'by' => mb_substr($this->by($request), 0, 100), 'reason' => 'wrong PIN given by the caller', 'source' => 'bss']);

                return back()->withErrors(['pin' => 'That PIN does not match. The caller is not verified.']);
            }
            RateLimiter::clear($key);
        }
        $detail = match ($d['method']) {
            'photo_id' => str_replace('_', ' ', $d['id_type']),
            'skipped' => $d['reason'],
            default => null,
        };
        CallerVerification::grant($customer, $request->user(), $d['method'], $detail, $request->ip());

        return back()->with('ok', $d['method'] === 'skipped' ? 'Shown without verifying the caller: recorded with your reason.' : 'Caller verified for '.CallerVerification::MINUTES.' minutes.');
    }

    /** End the verification now (the call is over). */
    public function endVerification(Request $request, Customer $customer): RedirectResponse
    {
        CallerVerification::where('customer_id', $customer->id)->where('user_id', $request->user()->id)->where('expires_at', '>', now())->update(['expires_at' => now()]);

        return back()->with('ok', 'Verification ended.');
    }

    public function addNote(Request $request, Customer $customer): RedirectResponse
    {
        $this->mustBeVerified($request, $customer);
        $d = $request->validate(['type' => ['required', Rule::in(array_keys(CustomerNote::TYPES))], 'body' => ['required', 'string', 'min:2', 'max:4000'],
            'line_id' => ['nullable', 'integer', Rule::exists('lines', 'id')->where('customer_id', $customer->id)], 'pinned' => ['nullable', 'boolean']]);
        $customer->notes()->create($d + ['pinned' => (bool) ($d['pinned'] ?? false), 'by' => $this->by($request)]);

        return redirect()->route('staff.customers.show', [$customer, 'tab' => 'notes'])->with('ok', 'Note added.');
    }

    /** Notes are never deleted: voided with who and when (they stay in the archive). */
    public function voidNote(Request $request, Customer $customer, CustomerNote $note): RedirectResponse
    {
        abort_unless($note->customer_id === $customer->id, 404);
        $this->mustBeVerified($request, $customer);
        if ($note->voided_at === null) {
            $note->update(['voided_at' => now(), 'voided_by' => $this->by($request), 'pinned' => false]);
        }

        return redirect()->route('staff.customers.show', [$customer, 'tab' => 'notes'])->with('ok', 'Note voided (kept in the archive).');
    }

    public function notifications(Request $request, Customer $customer): RedirectResponse
    {
        $this->mustBeVerified($request, $customer);
        $d = [];
        foreach (array_keys(Customer::NOTIFY) as $k) {
            $d[$k] = $request->boolean($k);
        }
        $customer->update($d);

        return back()->with('ok', 'Notification settings saved.');
    }

    /** Date of birth and the Telgoo5 IDs (kept until Telgoo5 is retired). Admin. */
    public function identity(Request $request, Customer $customer): RedirectResponse
    {
        $this->mustBeVerified($request, $customer);
        $d = $request->validate(['dob' => ['nullable', 'date', 'before:-13 years', 'after:1900-01-01'],
            't5_account_number' => ['nullable', 'string', 'max:30'], 't5_enrollment_id' => ['nullable', 'string', 'max:20'], 't5_customer_id' => ['nullable', 'string', 'max:30']],
            ['dob.before' => 'Check the date of birth.']);
        $to = $request->boolean('telgoo5') ? 'telgoo5' : 'bss';
        $d['t5_enrollment_id'] = isset($d['t5_enrollment_id']) ? strtoupper(trim($d['t5_enrollment_id'])) : null;
        $customer->update($d);
        $moved = $customer->managed_by !== $to || $customer->lines()->where('managed_by', '!=', $to)->exists()
            ? \App\Lines\RunBy::switchAccount($customer, $to, $request->user()->name.' <'.$request->user()->email.'>') : 0;

        return back()->with('ok', 'Customer details saved.'.($moved ? ' '.$moved.' line(s) now run by '.($to === 'bss' ? 'the BSS' : 'Telgoo5').'.' : ''));
    }

    /** A line's device and its NetworkIP account ID. Admin. */
    public function lineDetails(Request $request, Customer $customer, Line $line): RedirectResponse
    {
        abort_unless($line->customer_id === $customer->id, 404);
        $this->mustBeVerified($request, $customer);
        $d = $request->validate(['imei' => ['nullable', 'digits_between:14,16'], 'make_model' => ['nullable', 'string', 'max:80'],
            'netip_account_id' => ['nullable', 'regex:/^\d{4,20}$/'], 't5_enrollment_id' => ['nullable', 'string', 'max:20'],
            'run_by' => ['nullable', 'in:telgoo5,bss']],
            ['netip_account_id.regex' => 'The NetIP account ID is digits only.']);
        $line->update(['imei' => $d['imei'] ?? null, 'make_model' => $d['make_model'] ?? null, 'is_esim' => $request->boolean('is_esim'),
            't5_enrollment_id' => isset($d['t5_enrollment_id']) ? strtoupper(trim($d['t5_enrollment_id'])) : $line->t5_enrollment_id]);
        if ($line->ildAccount && array_key_exists('netip_account_id', $d)) {
            $line->ildAccount->update(['netip_account_id' => $d['netip_account_id']]);
        }

        $note = '';
        if (! empty($d['run_by']) && $d['run_by'] !== ($line->managed_by ?? 'bss')) {
            $by = $request->user()->name.' <'.$request->user()->email.'>';
            if ($d['run_by'] === 'bss' && $customer->managed_by === 'telgoo5') {
                $customer->update(['managed_by' => 'bss']);   // otherwise the account keeps the line with Telgoo5
            }
            $missing = \App\Lines\RunBy::switchLine($line, $d['run_by'], $by);
            $note = $d['run_by'] === 'bss' ? ' Now run by the BSS: Live status and changes go straight to '.$line->carrier?->name.'.'.($missing ? ' Still to set: '.$missing.'.' : '')
                : ' Now run by Telgoo5.';
        }

        return redirect()->route('staff.customers.show', [$customer, 'tab' => 'lines', 'line' => $line->id])->with('ok', 'Line '.$line->number().' saved.'.$note);
    }

    /**
     * Force a resync of the whole account from wherever each part is kept (owner, Dec 12 2026): customer and line
     * details from Telgoo5 (lines it runs), payment (Telgoo5's autopay and cards), and NetworkIP (international
     * calling). Each step's outcome is listed on the profile.
     */
    public function resync(Request $request, Customer $customer, \App\Telgoo5\Bridge $bridge, \App\Telgoo5\Mirror $mirror, \App\Ild\IldService $ild): RedirectResponse
    {
        @set_time_limit(180);
        $by = $request->user()->name.' <'.$request->user()->email.'> (resync)';
        $out = [];
        $add = function (string $step, ?Line $l, bool $ok, string $text) use (&$out): void {
            $out[] = ['step' => $step, 'line' => $l?->numberLabel(), 'ok' => $ok, 'text' => mb_substr($text, 0, 220)];
        };
        $lines = $customer->lines()->orderBy('id')->get();
        $t5Lines = $lines->filter(fn (Line $l) => $l->byTelgoo5() && ($l->t5_enrollment_id || $l->msisdn))->take(10);

        // 1. customer and line details (Telgoo5 wins for the lines it runs)
        if ($t5Lines->isNotEmpty() && ! $bridge->on()) {
            $add('Customer info', null, false, 'The Telgoo5 bridge is off (Settings > Integrations > Telgoo5).');
        }
        if ($bridge->on()) {
            foreach ($t5Lines as $l) {
                try {
                    $d = $bridge->info($l->t5_enrollment_id ? ['enrollment_id' => $l->t5_enrollment_id] : ['mdn' => (string) $l->msisdn], 30, 30);
                    if ($d === null) {
                        $add('Customer info', $l, false, 'Not found in Telgoo5.');

                        continue;
                    }
                    $synced = $mirror->sync($d, $by);
                    $add('Customer info', $l, true, 'Read from Telgoo5: '.Fmt::label($synced->status).($synced->paid_through ? ', plan until '.Fmt::date($synced->paid_through) : '').'.');
                } catch (\App\Telgoo5\Unavailable $e) {
                    $add('Customer info', $l, false, 'Telgoo5 did not answer: '.$e->getMessage());
                } catch (\Throwable $e) {
                    report($e);
                    $add('Customer info', $l, false, 'Could not be saved: '.$e->getMessage());
                }
            }
            // 2. payment: Telgoo5's autopay on each line in service, and its cards on file
            $live = $customer->lines()->get()->filter(fn (Line $l) => $l->byTelgoo5() && $l->t5_enrollment_id && in_array($l->status, ['active', 'suspended'], true))->take(10);
            foreach ($live as $l) {
                try {
                    $a = $bridge->autopay($l->t5_enrollment_id, 30, 30);
                    $l->forceFill(['t5_data' => ['autopay' => $a] + (array) $l->fresh()->t5_data])->saveQuietly();
                    $add('Payment', $l, true, $a['on'] ? 'Autopay on'.($a['card'] ? ', card •'.$a['card'] : '').($a['next'] ? ', next '.$a['next'] : '').'.' : 'Autopay off'.($a['note'] ? ' ('.$a['note'].')' : '').'.');
                } catch (\App\Telgoo5\Unavailable $e) {
                    $add('Payment', $l, false, 'Telgoo5 did not answer the autopay check: '.$e->getMessage());
                }
            }
            try {
                $n = app(\App\Payments\Telgoo5Cards::class)->sync($customer, $by);
                $cards = \App\Models\CustomerCard::where('customer_id', $customer->id)->where('gateway', 'telgoo5')->where('status', 'active')->get();
                if (\App\Payments\Telgoo5Cards::holderLine($customer)) {
                    $add('Payment', null, true, $n.' card'.($n === 1 ? '' : 's').' on file in Telgoo5'.($n ? ': '.$cards->map(fn ($c) => '•'.($c->last4 ?? '????'))->implode(', ') : '').'.');
                }
            } catch (\App\Telgoo5\Unavailable $e) {
                $add('Payment', null, false, 'Telgoo5 did not answer the card list: '.$e->getMessage());
            }
        }

        // 3. NetworkIP: lines run by Telgoo5 are looked up again; lines the BSS runs are put right (account, number)
        foreach ($customer->lines()->get() as $l) {
            if ($l->byTelgoo5()) {
                if ($l->msisdn) {
                    \Illuminate\Support\Facades\Cache::forget('netip:'.$l->msisdn);
                }
                $n = CustomerController::netip($l);
                if ($n !== null) {
                    $add('NetworkIP', $l, (bool) $n['found'] || str_starts_with($n['message'], 'No NetworkIP account'), $n['message']);
                }
            } elseif ($l->status !== 'failed') {
                try {
                    $add('NetworkIP', $l, true, Fmt::label($ild->sync($l, $by)).'.');
                } catch (\Throwable $e) {
                    $add('NetworkIP', $l, false, $e->getMessage());
                }
            }
        }
        if ($out === []) {
            $add('Resync', null, true, 'Nothing to read: this account has no lines run by Telgoo5 and no NetworkIP set-up.');
        }
        \App\Models\CustomerNote::create(['customer_id' => $customer->id, 'type' => 'general', 'body' => 'Resync: '.collect($out)->map(fn ($o) => $o['step'].($o['line'] ? ' '.$o['line'] : '').': '.$o['text'])->implode(' | '),
            'by' => $request->user()->name.' <'.$request->user()->email.'>']);

        return redirect()->route('staff.customers.show', [$customer, 'tab' => $request->input('tab', 'overview')])->with('resync', $out);
    }

    /** Ask the carrier (or Telgoo5, for a line it still runs) for the line's live status, now. */
    public function live(Request $request, Customer $customer, Line $line, \App\Telgoo5\Bridge $bridge, \App\Suppliers\Suppliers $suppliers): RedirectResponse
    {
        abort_unless($line->customer_id === $customer->id, 404);
        $this->mustBeVerified($request, $customer);
        $back = redirect()->route('staff.customers.show', [$customer, 'tab' => 'lines', 'line' => $line->id]);
        try {
            if ($line->byTelgoo5()) {
                // as the dealer portal's Line Status (LineStatusRunner): no enrollment ID yet, so customer_info by number
                // (or SIM) finds it first, then line_inquiry asks the carrier. The IDs found are kept on the line / account.
                if (! $line->t5_enrollment_id) {
                    $d = $bridge->info($line->msisdn ? ['mdn' => \App\Telgoo5\Bridge::ten((string) $line->msisdn)] : ['sim' => (string) $line->iccid]);
                    if ($d === null) {
                        return $back->withErrors(['live' => 'Telgoo5 does not know this line (by its number or SIM).']);
                    }
                    $line->update(['t5_enrollment_id' => strtoupper((string) $d['enrollment_id'])]);
                    if (! $customer->t5_account_number && ! empty($d['account_no'])) {
                        $customer->update(['t5_account_number' => (string) $d['account_no']]);
                    }
                }
                $l = $bridge->live($line->t5_enrollment_id);
                $out = $l === null ? null : ['Status at the carrier' => \App\Telgoo5\Bridge::liveWord((string) $l['status']), 'Next renewal' => $l['renews'] ?? '–',
                    'Talk / text balance' => ($l['talk'] ?? '–').' / '.($l['text'] ?? '–'),
                    'Activated at the carrier' => $l['activated'] ?? '–',
                    'Carrier package balance' => $l['data_kb'] !== null ? number_format($l['data_kb'] / 1048576, 2).' GB' : '–', 'Source' => 'Telgoo5 Live Status (line_inquiry)'];
            } else {
                if (! $line->msisdn) {
                    return $back->withErrors(['live' => 'The line has no number yet.']);
                }
                // Everything the carrier holds on the line, as complete as its own portal (App\Lines\LiveStatus)
                try {
                    $full = app(\App\Lines\LiveStatus::class)->forLine($line);
                } catch (\App\Lines\LineProblem $e) {
                    return $back->withErrors(['live' => $e->getMessage()]);
                }

                return $back->with('live', ['line' => $line->id, 'at' => now()->format('g:i a'), 'source' => $line->carrier->name] + $full);
            }
        } catch (\Throwable $e) {
            report($e);

            return $back->withErrors(['live' => 'The carrier could not be reached: '.$e->getMessage()]);
        }
        if ($out === null) {
            return $back->withErrors(['live' => 'The carrier did not answer. Try again in a minute.']);
        }

        return $back->with('live', ['line' => $line->id, 'at' => now()->format('g:i a'), 'facts' => $out]);
    }

    /** Email the eSIM QR to the customer (to the account's email). Logged like every eSIM QR look. */
    public function sendQr(Request $request, Customer $customer, Line $line, \App\Inventory\EsimQr $qr, \App\Telgoo5\Bridge $bridge): RedirectResponse
    {
        abort_unless($line->customer_id === $customer->id, 404);
        $this->mustBeVerified($request, $customer);
        $back = redirect()->route('staff.customers.show', [$customer, 'tab' => 'lines', 'line' => $line->id]);
        if (! $customer->email) {
            return $back->withErrors(['live' => 'The account has no email address: add it first (Edit).']);
        }
        $reason = 'sent to the customer by email ('.$customer->email.')';
        try {
            $data = $line->byTelgoo5() && $line->msisdn && ! \App\Inventory\EsimQr::isEsim($line)
                ? $bridge->esim((string) $line->msisdn, $this->by($request), $reason)
                : $qr->forLine($line, $this->by($request), $reason);
        } catch (\InvalidArgumentException $e) {
            return $back->withErrors(['live' => $e->getMessage()]);
        } catch (\App\Telgoo5\Unavailable $e) {
            return $back->withErrors(['live' => 'Could not read the eSIM: '.$e->getMessage()]);
        }
        if (empty($data['code'])) {
            return $back->withErrors(['live' => 'No eSIM activation code was found for this line.']);
        }
        Mail::to($customer->email)->send(new \App\Mail\EsimQrMail($customer, $line, $data['code']));
        $line->events()->create(['event' => 'esim_qr_sent', 'summary' => 'eSIM QR emailed to the customer', 'detail' => ['to' => $customer->email], 'by' => $this->by($request)]);
        $note = in_array(config('mail.default'), ['log', 'array'], true) ? ' Email is not set up on the BSS yet (it went to the log, not to the customer).' : '';

        return $back->with('ok', 'eSIM QR sent to '.$customer->email.'.'.$note);
    }

    /** Personal details and actions need a verified caller (or a recorded look without one). */
    private function mustBeVerified(Request $request, Customer $customer): void
    {
        abort_unless(CallerVerification::current($customer, $request->user()) !== null, 403, 'Verify the caller first.');
    }

    private function ref(Customer $customer): string
    {
        return $customer->account_number ?? 'customer-'.$customer->id;
    }

    private function by(Request $request): string
    {
        return $request->user()->name.' <'.$request->user()->email.'>';
    }
}
