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
    public const CHANGES = ['vm_reset', 'vm_language', 'network_reset', 'hlr', 'device', 'number', 'cancel', 'reconnect', 'adjust', 'expiry', 'device_check'];

    /** The box on the page each change belongs to (its answer is shown there). */
    private const BOX = ['vm_reset' => 'voicemail', 'vm_language' => 'voicemail', 'network_reset' => 'network', 'hlr' => 'network',
        'device' => 'device', 'number' => 'number', 'cancel' => 'cancel', 'reconnect' => 'cancel', 'adjust' => 'balance', 'expiry' => 'balance', 'device_check' => 'network'];

    public function change(Request $request, Line $line, LineService $lines, TwoFactor $twoFactor): RedirectResponse
    {
        $request->merge(['imei' => preg_replace('/\D/', '', (string) $request->input('imei')), 'zip' => preg_replace('/\D/', '', (string) $request->input('zip'))]);
        $change = in_array($request->input('change'), self::CHANGES, true) ? $request->input('change') : null;
        try {
            $d = $request->validate([
                'change' => ['required', Rule::in(self::CHANGES)],
                'language' => ['nullable', 'required_if:change,vm_language', Rule::in(['en', 'es'])],
                'imei' => ['nullable', 'required_if:change,device,device_check', 'regex:/^\d{14,16}$/'],
                'zip' => ['nullable', 'required_if:change,number', 'regex:/^\d{5}$/'],
                'plan' => ['nullable', 'required_if:change,reconnect', 'integer'],
                'code' => $twoFactor->actionCodeNeeded($request->user()) ? ['nullable', 'required_if:change,cancel,adjust,expiry', 'string'] : ['nullable', 'string'],
                'expiry_date' => ['nullable', 'required_if:change,expiry', 'date_format:Y-m-d'],
                'unit' => ['nullable', 'required_if:change,adjust', Rule::in(array_keys(LineService::ADJUST_UNITS))],
                'direction' => ['nullable', 'required_if:change,adjust', Rule::in(['add', 'remove'])],
                'amount' => ['nullable', 'required_if:change,adjust', 'integer', 'min:1', 'max:100000'],
                'reason' => ['nullable', 'required_if:change,number,cancel,device,reconnect,adjust,expiry', 'string', 'min:3', 'max:200'],
            ], ['imei.required_if' => 'Enter the new phone\'s IMEI.', 'imei.regex' => 'The IMEI is 15 digits (dial *#06#).',
                'zip.required_if' => 'Enter the ZIP for the new number.', 'zip.regex' => 'Enter a 5-digit ZIP.',
                'code.required_if' => 'Enter your authenticator code.', 'amount.required_if' => 'Enter how much.', 'amount.integer' => 'Enter a whole number.', 'expiry_date.required_if' => 'Choose the new expiry date.', 'reason.required_if' => 'Say why.']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            if ($change === null) {
                throw $e;
            }
            // What was typed is refused: say so under the form that sent it, with what was typed kept.
            return redirect()->to(url()->previous().'#lc-'.self::BOX[$change])->withInput($request->except('code'))
                ->with('line_change', ['line' => $line->id, 'box' => self::BOX[$change], 'change' => $change, 'tone' => 'bad',
                    'text' => collect($e->errors())->flatten()->first(), 'hlr' => null, 'at' => now()->toIso8601String()]);
        }
        $refuse = fn (string $why) => redirect()->to(url()->previous().'#lc-'.self::BOX[$d['change']])->withInput($request->except('code'))
            ->with('line_change', ['line' => $line->id, 'box' => self::BOX[$d['change']], 'change' => $d['change'], 'tone' => 'bad', 'text' => $why, 'hlr' => null, 'at' => now()->toIso8601String()]);
        if ($line->byTelgoo5()) {
            return $refuse('This line is run by Telgoo5: use the Telgoo5 line actions.');
        }
        if (in_array($d['change'], ['cancel', 'adjust', 'expiry'], true) && ! $twoFactor->confirmAction($request->user(), $d['code'] ?? null)) {
            return $refuse($twoFactor->whyRefused($request->user(), (string) $d['code']));
        }
        $by = $request->user()->name.' <'.$request->user()->email.'>';
        $why = trim((string) ($d['reason'] ?? ''));

        $box = self::BOX[$d['change']];
        $hlr = null;
        $device = null;
        try {
            $msg = match ($d['change']) {
                'vm_reset' => $lines->resetVoicemail($line, $by),
                'vm_language' => $lines->voicemailLanguage($line, $d['language'], $by),
                'network_reset' => $lines->networkReset($line, $by),
                'hlr' => ($hlr = $lines->queryHlr($line, $by)) !== [] ? 'Network lookup done.' : 'The network sent nothing back.',
                'device_check' => self::deviceSays($device = $lines->deviceCheck($line->carrier, $d['imei']), $d['imei']),
                'device' => $lines->changeDevice($line, $d['imei'], $by.($why !== '' ? " ({$why})" : '')),
                'number' => $lines->changeNumber($line, $d['zip'], $by, $why),
                'cancel' => $lines->cancel($line, $by, $why),
                'adjust' => $lines->adjustBalance($line, $d['unit'], ($d['direction'] === 'remove' ? -1 : 1) * (int) $d['amount'], $by, $why),
                'expiry' => $lines->adjustExpiry($line, \Illuminate\Support\Carbon::parse($d['expiry_date'].' '.now()->format('H:i:s')), $by, $why),
                'reconnect' => $lines->reconnect($line, $this->plan($line, (int) $d['plan']), $by.' ('.$why.')'),
            };
            $result = ['line' => $line->id, 'box' => $box, 'change' => $d['change'], 'tone' => 'ok', 'text' => $msg, 'hlr' => $hlr, 'device' => $device, 'at' => now()->toIso8601String()];
        } catch (LineProblem $e) {
            $result = ['line' => $line->id, 'box' => $box, 'change' => $d['change'], 'tone' => 'bad', 'text' => $e->getMessage(), 'hlr' => null, 'at' => now()->toIso8601String()];
        }

        // The answer is shown in the box that was used, and the page opens at it.
        return redirect()->to(url()->previous().'#lc-'.$box)->with('line_change', $result);
    }

    /** The phone check in one line: supported or why not, and the phone's name. */
    private static function deviceSays(array $d, string $imei): string
    {
        $name = trim(($d['make'] ?? '').' '.($d['model'] ?? '')) ?: 'This phone';

        return $name.' (IMEI …'.substr($imei, -4).'): '.(($d['supported'] ?? false) ? 'works on the network.' : ($d['reason'] ?? 'not supported.'));
    }

    private function plan(Line $line, int $id): Plan
    {
        $plan = LineController::plans($line->carrier_id)->firstWhere('id', $id);

        return $plan ?? throw new LineProblem('Choose a plan this carrier has.');
    }
}
