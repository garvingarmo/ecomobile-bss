<?php

namespace App\Http\Controllers\Staff;

use App\Lines\LineProblem;
use App\Lines\LineService;
use App\Models\Line;
use App\Models\Plan;
use App\Staff\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Line changes for lines the BSS runs, sent straight to the carrier (owner, Dec 14 2026): voicemail, network reset and
 * lookup, device swap, number change, cancel (authenticator code) and reconnect. CSR Manager and admin. SIM / eSIM swaps
 * go through the two-person request (LineRequestController). Telgoo5 lines use Telgoo5Controller::lineChange.
 */
class LineChangeController
{
    public const CHANGES = ['vm_reset', 'vm_language', 'network_reset', 'hlr', 'device', 'number', 'cancel', 'reconnect'];

    public function change(Request $request, Line $line, LineService $lines, TwoFactor $twoFactor): RedirectResponse
    {
        $request->merge(['imei' => preg_replace('/\D/', '', (string) $request->input('imei')), 'zip' => preg_replace('/\D/', '', (string) $request->input('zip'))]);
        $d = $request->validate([
            'change' => ['required', Rule::in(self::CHANGES)],
            'language' => ['nullable', 'required_if:change,vm_language', Rule::in(['en', 'es'])],
            'imei' => ['nullable', 'required_if:change,device', 'regex:/^\d{14,16}$/'],
            'zip' => ['nullable', 'required_if:change,number', 'regex:/^\d{5}$/'],
            'plan' => ['nullable', 'required_if:change,reconnect', 'integer'],
            'code' => ['nullable', 'required_if:change,cancel', 'string'],
            'reason' => ['nullable', 'required_if:change,number,cancel,device,reconnect', 'string', 'min:3', 'max:200'],
        ], ['imei.required_if' => 'Enter the new phone\'s IMEI.', 'imei.regex' => 'The IMEI is 15 digits (dial *#06#).',
            'zip.required_if' => 'Enter the ZIP for the new number.', 'zip.regex' => 'Enter a 5-digit ZIP.',
            'code.required_if' => 'Enter your authenticator code to cancel a line.', 'reason.required_if' => 'Say why.']);
        if ($line->byTelgoo5()) {
            return back()->withErrors(['line' => 'This line is run by Telgoo5: use the Telgoo5 line actions.']);
        }
        if ($d['change'] === 'cancel' && ! $twoFactor->check($request->user(), (string) $d['code'])) {
            return back()->withErrors(['code' => $twoFactor->whyRefused($request->user(), (string) $d['code'])]);
        }
        $by = $request->user()->name.' <'.$request->user()->email.'>';
        $why = trim((string) ($d['reason'] ?? ''));

        try {
            $msg = match ($d['change']) {
                'vm_reset' => $lines->resetVoicemail($line, $by),
                'vm_language' => $lines->voicemailLanguage($line, $d['language'], $by),
                'network_reset' => $lines->networkReset($line, $by),
                'hlr' => self::hlr($lines->queryHlr($line, $by)),
                'device' => $lines->changeDevice($line, $d['imei'], $by.($why !== '' ? " ({$why})" : '')),
                'number' => $lines->changeNumber($line, $d['zip'], $by, $why),
                'cancel' => $lines->cancel($line, $by, $why),
                'reconnect' => $lines->reconnect($line, $this->plan($line, (int) $d['plan']), $by.' ('.$why.')'),
            };
        } catch (LineProblem $e) {
            return back()->withErrors(['line' => $e->getMessage()]);
        }

        return back()->with('ok', $msg);
    }

    private function plan(Line $line, int $id): Plan
    {
        $plan = LineController::plans($line->carrier_id)->firstWhere('id', $id);

        return $plan ?? throw new LineProblem('Choose a plan this carrier has.');
    }

    private static function hlr(array $d): string
    {
        $parts = array_filter([
            'SIM status '.($d['sim_status'] ?? '?'),
            ! empty($d['imei']) ? 'IMEI '.$d['imei'] : 'no IMEI seen',
            ! empty($d['imsi']) ? 'IMSI '.$d['imsi'] : null,
            ! empty($d['features']) ? 'features '.implode(', ', (array) $d['features']) : null,
        ]);

        return 'Network lookup: '.implode(' · ', $parts).'.';
    }
}
