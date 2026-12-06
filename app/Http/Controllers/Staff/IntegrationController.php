<?php

namespace App\Http\Controllers\Staff;

use App\Integrations\Integrations;
use App\Models\Channel;
use App\Models\Integration;
use App\Models\SettingChange;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Settings → Integrations (admin, owner Dec 6 2026): status, secrets (set / not set and the server command, never the
 * value), plain settings that override .env, and each integration's information. Every change is logged with a reason.
 */
class IntegrationController
{
    public function index(): View
    {
        return view('staff.settings-integrations', [
            'integrations' => Integrations::all(),
            'rows' => Integration::all()->keyBy('key'),
            'channels' => Channel::orderBy('code')->get(),
            'history' => SettingChange::where('key', 'like', 'integration.%')->orderByDesc('id')->limit(50)->get(),
        ]);
    }

    public function save(Request $request, string $key): RedirectResponse
    {
        $def = Integrations::get($key) ?? abort(404);
        $rules = ['reason' => ['required', 'string', 'min:3', 'max:255']];
        foreach ($def['plain'] as $field => [$path, $label, $type, $env, $choices]) {
            $rules["settings.{$field}"] = match ($type) {
                'int' => ['nullable', 'integer', 'min:1', 'max:600'],
                'bool' => ['nullable', Rule::in(['1', '0'])],
                'choice' => ['nullable', Rule::in(array_keys($choices))],
                'url' => ['nullable', 'url:https', 'max:255'],
                'digits8' => ['nullable', 'regex:/^\d{8}$/'],
                default => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9._:-]*$/'],
            };
        }
        $rules += ['info.account' => ['nullable', 'string', 'max:100'], 'info.support_name' => ['nullable', 'string', 'max:100'],
            'info.support_email' => ['nullable', 'email:rfc', 'max:150'], 'info.support_phone' => ['nullable', 'string', 'max:40'],
            'info.portal_url' => ['nullable', 'url:https', 'max:255'], 'info.notes' => ['nullable', 'string', 'max:2000']];
        $data = $request->validate($rules, ['settings.*.url' => 'Use an https:// address.', 'info.portal_url.url' => 'Use an https:// address.',
            'settings.fan.regex' => 'The FAN is 8 digits.']);

        $row = Integration::firstOrNew(['key' => $key]);
        $new = ['settings' => [], 'info' => []];
        foreach (array_keys($def['plain']) as $f) {
            $v = $data['settings'][$f] ?? null;
            $new['settings'][$f] = $v === null || $v === '' ? null : trim((string) $v);
        }
        foreach (array_keys(Integrations::INFO) as $f) {
            $v = $data['info'][$f] ?? null;
            $new['info'][$f] = $v === null || trim((string) $v) === '' ? null : trim((string) $v);
        }
        $by = $request->user()->name.' <'.$request->user()->email.'>';
        $changed = [];
        foreach (['settings', 'info'] as $part) {
            foreach ($new[$part] as $f => $v) {
                $old = ((array) $row->$part)[$f] ?? null;
                if ($old !== $v) {
                    SettingChange::create(['key' => "integration.{$key}.{$f}", 'old_value' => $old, 'new_value' => $v,
                        'by' => mb_substr($by, 0, 150), 'reason' => $data['reason']]);
                    $changed[] = $f;
                }
            }
        }
        if (! $changed) {
            return back()->with('ok', 'Nothing changed.');
        }
        $row->fill(['settings' => array_filter($new['settings'], fn ($v) => $v !== null),
            'info' => array_filter($new['info'], fn ($v) => $v !== null), 'updated_by' => mb_substr($by, 0, 150)])->save();
        Integrations::forget();
        Log::warning('Integration changed', ['integration' => $key, 'fields' => $changed, 'by' => $request->user()->email]);

        return redirect()->to(route('staff.integrations').'#'.$key)->with('ok', $def['name'].' saved.');
    }

    /** Switch an API client on or off (its key stays; creating a key is a server command). */
    public function channel(Request $request, Channel $channel): RedirectResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:3', 'max:255']]);
        $old = $channel->active;
        $channel->update(['active' => (bool) $data['active']]);
        SettingChange::create(['key' => "integration.api_clients.{$channel->code}", 'old_value' => $old ? 'on' : 'off',
            'new_value' => $channel->active ? 'on' : 'off', 'by' => mb_substr($request->user()->name.' <'.$request->user()->email.'>', 0, 150), 'reason' => $data['reason']]);
        Log::warning('API client switched', ['channel' => $channel->code, 'active' => $channel->active, 'by' => $request->user()->email]);

        return redirect()->to(route('staff.integrations').'#api_clients')->with('ok', "API client {$channel->name} switched ".($channel->active ? 'on.' : 'off.'));
    }
}
