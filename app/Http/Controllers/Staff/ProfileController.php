<?php

namespace App\Http\Controllers\Staff;

use App\Models\CallerVerification;
use App\Models\Customer;
use App\Models\CustomerNote;
use App\Models\Line;
use App\Models\SensitiveAccess;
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
        $d['managed_by'] = $request->boolean('telgoo5') ? 'telgoo5' : 'bss';
        $d['t5_enrollment_id'] = isset($d['t5_enrollment_id']) ? strtoupper(trim($d['t5_enrollment_id'])) : null;
        $customer->update($d);

        return back()->with('ok', 'Customer details saved.');
    }

    /** A line's device and its NetworkIP account ID. Admin. */
    public function lineDetails(Request $request, Customer $customer, Line $line): RedirectResponse
    {
        abort_unless($line->customer_id === $customer->id, 404);
        $this->mustBeVerified($request, $customer);
        $d = $request->validate(['imei' => ['nullable', 'digits_between:14,16'], 'make_model' => ['nullable', 'string', 'max:80'],
            'netip_account_id' => ['nullable', 'regex:/^\d{4,20}$/'], 't5_enrollment_id' => ['nullable', 'string', 'max:20']],
            ['netip_account_id.regex' => 'The NetIP account ID is digits only.']);
        $line->update(['imei' => $d['imei'] ?? null, 'make_model' => $d['make_model'] ?? null, 'is_esim' => $request->boolean('is_esim'),
            't5_enrollment_id' => isset($d['t5_enrollment_id']) ? strtoupper(trim($d['t5_enrollment_id'])) : $line->t5_enrollment_id]);
        if ($line->ildAccount && array_key_exists('netip_account_id', $d)) {
            $line->ildAccount->update(['netip_account_id' => $d['netip_account_id']]);
        }

        return redirect()->route('staff.customers.show', [$customer, 'tab' => 'lines', 'line' => $line->id])->with('ok', 'Line '.$line->number().' saved.');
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
                $r = $suppliers->get((string) $line->carrier->code)->lineInquiry((string) $line->msisdn);
                $out = $r->ok() ? collect($r->data)->reject(fn ($v) => is_array($v) || $v === null || $v === '')
                    ->mapWithKeys(fn ($v, $k) => [ucfirst(str_replace('_', ' ', (string) $k)) => is_bool($v) ? ($v ? 'Yes' : 'No') : (string) $v])
                    ->put('Source', $line->carrier->name)->all() : null;
                if ($out === null) {
                    return $back->withErrors(['live' => 'The carrier did not answer: '.($r->errorMessage ?? 'no reason given').'.']);
                }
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
