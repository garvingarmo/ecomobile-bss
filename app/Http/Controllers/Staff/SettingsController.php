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
            'history' => SettingChange::whereIn('key', array_keys($settings))->orderByDesc('id')->limit(50)->get(),
        ]);
    }

    public function save(Request $request, string $group): RedirectResponse
    {
        abort_unless(isset(SettingsRegistry::GROUPS[$group]), 404);
        $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);
        $by = $request->user()->name.' <'.$request->user()->email.'>';

        $changed = [];
        foreach (SettingsRegistry::group($group) as $key => $def) {
            $field = str_replace('.', '__', $key);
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
