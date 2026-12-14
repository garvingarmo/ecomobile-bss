<?php

namespace App\Http\Controllers\Staff;

use App\Models\SettingChange;
use App\Support\Settings;
use App\Support\SettingsRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

/** Back-office settings, one page per group (admin). Every change needs a reason and is kept in setting_changes. */
class SettingsController
{
    public function show(string $group): View
    {
        abort_unless(isset(SettingsRegistry::GROUPS[$group]), 404);
        $settings = SettingsRegistry::group($group);

        return view('staff.settings', [
            'group' => $group,
            'title' => SettingsRegistry::GROUPS[$group],
            'settings' => $settings,
            'values' => collect($settings)->mapWithKeys(fn ($d, $k) => [$k => Settings::get($k)]),
            'history' => SettingChange::where(fn ($q) => $q->whereIn('key', array_keys($settings))
                ->when($group === 'security', fn ($q) => $q->orWhere('key', 'like', 'security.action_code.user.%')))->orderByDesc('id')->limit(50)->get(),
            'people' => $group === 'security' ? \App\Models\User::where('active', true)->orderBy('name')->get(['id', 'name', 'email', 'role', 'action_code']) : collect(),
        ]);
    }

    /**
     * A person's own choice for the authenticator code on actions (owner, Dec 14 2026): as their role, always ask, or
     * don't ask. Kept in the Security history with the reason.
     */
    public function actionCode(Request $request, \App\Models\User $user): RedirectResponse
    {
        $d = $request->validate(['action_code' => ['nullable', 'in:ask,skip'], 'reason' => ['required', 'string', 'min:5', 'max:255']],
            ['reason.required' => 'Say why (at least 5 characters).', 'reason.min' => 'Say why (at least 5 characters).']);
        $new = $d['action_code'] ?? null;
        $old = $user->action_code;
        if ($old !== $new) {
            $user->update(['action_code' => $new]);
            SettingChange::create(['key' => 'security.action_code.user.'.$user->id, 'old_value' => $old ?? 'role', 'new_value' => $new ?? 'role',
                'by' => mb_substr($request->user()->name.' <'.$request->user()->email.'>', 0, 150), 'reason' => mb_substr($user->name.': '.$d['reason'], 0, 255)]);
        }

        return redirect()->route('staff.settings', 'security')->with('ok', $user->name.': '.($new === null ? 'as their role' : \App\Models\User::ACTION_CODE[$new]).'.');
    }

    public function save(Request $request, string $group): RedirectResponse
    {
        abort_unless(isset(SettingsRegistry::GROUPS[$group]), 404);
        $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);
        $by = $request->user()->name.' <'.$request->user()->email.'>';

        $changed = [];
        foreach (SettingsRegistry::group($group) as $key => $def) {
            $field = str_replace('.', '__', $key);
            if (! $request->has($field)) {
                continue;   // not on the form sent: unchanged (the page always sends every setting; switches send on or off)
            }
            $value = $def[2] === 'bool' ? $request->boolean($field) : $request->input($field);
            if ($def[2] === 'int' && ! preg_match('/^\d+$/', (string) $value)) {
                throw ValidationException::withMessages([$field => "{$def[1]}: a whole number."]);
            }
            if ($def[2] === 'money') {
                $value = trim(ltrim((string) $value, '$ '));
                if (! preg_match('/^\d+(\.\d{1,2})?$/', $value)) {
                    throw ValidationException::withMessages([$field => "{$def[1]}: an amount in dollars, e.g. 5.00."]);
                }
                $value = (int) round(((float) $value) * 100);   // stored in cents
            }
            try {
                if (Settings::set($key, $value, $by, $request->input('reason'))) {
                    $changed[] = $def[1];
                }
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages([$field => $e->getMessage()]);
            }
        }

        if ($changed) {
            Log::warning('Settings changed', ['group' => $group, 'settings' => $changed, 'by' => $request->user()->email]);
        }

        return back()->with('ok', $changed ? 'Saved: '.implode(', ', $changed).'.' : 'Nothing changed.');
    }
}
