<?php

namespace App\Http\Controllers\Staff;

use App\Integrations\IntegrationTester;
use App\Integrations\Integrations;
use App\Models\Channel;
use App\Models\Integration;
use App\Models\SettingChange;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use App\Staff\TwoFactor;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Settings → Integrations (admin, owner Dec 6 2026): a list, then one page per integration with its keys (entered on
 * the page, stored encrypted, never shown again; the authenticator code is asked for each save), plain settings that
 * override .env, information, and API clients. Every change is logged with a reason, never with a key's value.
 */
class IntegrationController
{
    public function index(): View
    {
        return view('staff.settings-integrations', ['integrations' => Integrations::all()]);
    }

    public function show(string $key): View
    {
        $def = Integrations::get($key) ?? abort(404);

        return view('staff.settings-integration', [
            'key' => $key, 'i' => $def,
            'row' => Integration::where('key', $key)->first(),
            'channels' => $key === 'api_clients' ? Channel::orderBy('code')->get() : collect(),
            'history' => SettingChange::where('key', 'like', "integration.{$key}.%")->orderByDesc('id')->limit(50)->get(),
        ]);
    }

    /** The Test button: a read-only check; the result shows on the page and is kept 30 days. */
    public function test(Request $request, string $key, IntegrationTester $tester): RedirectResponse
    {
        Integrations::get($key) ?? abort(404);
        $by = $request->user()->name;
        if (in_array($key, IntegrationTester::IN_BROWSER, true)) {
            // Tested by the page itself (staff.js); it reports its result here.
            $data = $request->validate(['tone' => ['required', Rule::in(['ok', 'bad'])], 'detail' => ['required', 'string', 'max:300']]);
            $result = ['tone' => $data['tone'], 'title' => $data['tone'] === 'ok' ? 'Address search works' : 'Address search failed', 'detail' => $data['detail']];
        } else {
            abort_unless(IntegrationTester::testable($key), 404);
            $result = $tester->run($key);
        }
        IntegrationTester::remember($key, $result, $by);
        Log::info('Integration tested', ['integration' => $key, 'result' => $result['title'], 'by' => $request->user()->email]);

        if ($request->input('back') === 'list') {
            return redirect()->route('staff.integrations')->with($result['tone'] === 'bad' ? 'warn' : 'ok', Integrations::get($key)['name'].': '.$result['title'].'. '.$result['detail']);
        }

        return redirect()->route('staff.integrations.show', $key);
    }

    /** NetworkIP: look up an account by its ID (read-only), to see whether this login can reach it. */
    public function networkipAccount(Request $request, \App\Ild\NetworkIp $nip): RedirectResponse
    {
        $d = $request->validate(['account' => ['required', 'regex:/^\d{5,16}$/']], ['account.regex' => 'An account ID is 5 to 16 digits.']);
        $back = redirect()->route('staff.integrations.show', 'networkip');
        if (! $nip->configured()) {
            return $back->withErrors(['account' => 'Set the NetworkIP keys first.']);
        }
        $r = $nip->account($d['account']);
        $show = collect($r['data'])->only(['account', 'customer', 'subCustomer', 'dnisSet', 'accountStatus', 'retailPlan', 'ildBalance', 'ildExpire', 'promoBalance',
            'promoExpire', 'unlimitedEnabled', 'unlimitedExpire', 'lastUseDate', 'callCount'])->filter(fn ($v) => $v !== '')->all();

        return $back->with('networkip_account', ['account' => $d['account'], 'ok' => $r['ok'], 'message' => $r['message'], 'data' => $r['ok'] ? $show : []]);
    }

    /** Change the Telispire password now (normally automatic on the 1st): authenticator code and reason. */
    public function telispirePassword(Request $request, TwoFactor $twoFactor, \App\Integrations\TelispirePassword $rotation): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string'], 'reason' => ['required', 'string', 'min:3', 'max:255']]);
        if (! $twoFactor->check($request->user(), (string) $data['code'])) {
            return back()->withErrors(['code' => $twoFactor->whyRefused($request->user(), (string) $data['code'])]);
        }
        $r = $rotation->run(true, mb_substr($request->user()->name.' <'.$request->user()->email.'>', 0, 150).' ('.$data['reason'].')');

        return redirect()->route('staff.integrations.show', 'telispire')->with($r['tone'] === 'ok' ? 'ok' : 'warn', $r['title'].'. '.$r['detail']);
    }

    /** Keys entered on the page: encrypted, never shown again; needs the authenticator code and a reason. */
    public function keys(Request $request, string $key, TwoFactor $twoFactor): RedirectResponse
    {
        $def = Integrations::get($key) ?? abort(404);
        abort_if($def['secrets'] === [], 404);
        $envs = array_keys($def['secrets']);
        $data = $request->validate([
            'keys' => ['array'], 'keys.*' => ['nullable', 'string', 'max:4096', 'regex:/^\S+$/'],
            'remove' => ['array'], 'remove.*' => [Rule::in(['1'])],
            'code' => ['required', 'string'], 'reason' => ['required', 'string', 'min:3', 'max:255'],
        ], ['keys.*.regex' => 'A key has no spaces or line breaks.']);
        $keys = array_filter(array_intersect_key((array) ($data['keys'] ?? []), array_flip($envs)), fn ($v) => $v !== null && $v !== '');
        $remove = array_keys(array_intersect_key((array) ($data['remove'] ?? []), array_flip($envs)));
        if ($keys === [] && $remove === []) {
            return back()->withErrors(['keys' => 'Enter a key, or tick Remove.']);
        }
        if (! $twoFactor->check($request->user(), (string) $data['code'])) {
            Log::warning('Integration keys refused: wrong authenticator code', ['integration' => $key, 'by' => $request->user()->email]);

            return back()->withErrors(['code' => $twoFactor->whyRefused($request->user(), (string) $data['code'])]);
        }

        $row = Integration::firstOrNew(['key' => $key]);
        $secrets = (array) ($row->secrets ?? []);
        $meta = (array) ($row->secrets_meta ?? []);
        $by = mb_substr($request->user()->name.' <'.$request->user()->email.'>', 0, 150);
        $was = fn (string $env) => isset($meta[$env]) ? 'entered on the page ('.$meta[$env]['length'].' characters)'
            : ((string) env($env) !== '' ? 'in .env' : 'not set');
        foreach ($keys as $env => $value) {
            SettingChange::create(['key' => "integration.{$key}.{$env}", 'old_value' => $was($env),
                'new_value' => 'entered on the page ('.strlen($value).' characters)', 'by' => $by, 'reason' => $data['reason']]);
            $secrets[$env] = $value;
            $meta[$env] = ['length' => strlen($value), 'by' => $by, 'at' => now()->toIso8601String()];
        }
        foreach (array_diff($remove, array_keys($keys)) as $env) {
            if (isset($meta[$env])) {
                SettingChange::create(['key' => "integration.{$key}.{$env}", 'old_value' => $was($env),
                    'new_value' => 'removed from the page ('.((string) env($env) !== '' ? 'uses .env' : 'not set').')', 'by' => $by, 'reason' => $data['reason']]);
                unset($secrets[$env], $meta[$env]);
            }
        }
        $row->fill(['secrets' => $secrets ?: null, 'secrets_meta' => $meta ?: null, 'updated_by' => $by])->save();
        Integrations::forget();
        Integrations::apply();
        Log::warning('Integration keys changed', ['integration' => $key, 'keys' => array_merge(array_keys($keys), $remove), 'by' => $request->user()->email]);

        return redirect()->route('staff.integrations.show', $key)->with('ok', 'Keys saved for '.$def['name'].'.');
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
                'email' => ['nullable', 'email:rfc', 'max:150'],
                // names and numbers (e.g. "EcoMobile Portal", +18558258875): no quotes, angle brackets or backslashes
                'text' => ['nullable', 'string', 'max:255', 'regex:/^[^<>"\'\\\\]*$/'],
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
        Integrations::apply();
        Log::warning('Integration changed', ['integration' => $key, 'fields' => $changed, 'by' => $request->user()->email]);

        return redirect()->route('staff.integrations.show', $key)->with('ok', $def['name'].' saved.');
    }

    /** The IP addresses an API client's key may be used from (one per line; ranges as CIDR; empty = any). */
    public function channelIps(Request $request, Channel $channel): RedirectResponse
    {
        $data = $request->validate(['allowed_ips' => ['nullable', 'string', 'max:2000'], 'reason' => ['required', 'string', 'min:3', 'max:255']]);
        $list = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) ($data['allowed_ips'] ?? ''))))));
        foreach ($list as $ip) {
            [$addr, $bits] = array_pad(explode('/', $ip, 2), 2, null);
            $v4 = filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
            $v6 = filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
            if ((! $v4 && ! $v6) || ($bits !== null && (! ctype_digit($bits) || (int) $bits > ($v4 ? 32 : 128)))) {
                return back()->withErrors(['allowed_ips' => "Not an IP address or range: {$ip}"])->withInput();
            }
        }
        $old = implode(', ', (array) ($channel->allowed_ips ?? [])) ?: 'any';
        $channel->update(['allowed_ips' => $list ?: null]);
        SettingChange::create(['key' => "integration.api_clients.{$channel->code}.allowed_ips", 'old_value' => $old,
            'new_value' => implode(', ', $list) ?: 'any', 'by' => mb_substr($request->user()->name.' <'.$request->user()->email.'>', 0, 150), 'reason' => $data['reason']]);
        Log::warning('API client IP addresses changed', ['channel' => $channel->code, 'by' => $request->user()->email]);

        return redirect()->route('staff.integrations.show', 'api_clients')->with('ok', "API client {$channel->name}: ".($list ? 'allowed only from '.implode(', ', $list).'.' : 'allowed from any IP address.'));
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

        return redirect()->route('staff.integrations.show', 'api_clients')->with('ok', "API client {$channel->name} switched ".($channel->active ? 'on.' : 'off.'));
    }

    /**
     * A new API client, or a new secret for one (owner: no server login). The secret is shown once, on this answer
     * only (never stored in clear, never in the session or a log); the page is not cached.
     */
    public function newChannel(Request $request, TwoFactor $twoFactor): Response|RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{1,29}$/'], 'name' => ['required', 'string', 'max:100'],
            'auth_code' => ['required', 'string'], 'reason' => ['required', 'string', 'min:3', 'max:255'],
        ], ['code.regex' => 'Code: 2-30 lowercase letters, digits, _ or -, starting with a letter.']);
        if (! $twoFactor->check($request->user(), (string) $data['auth_code'])) {
            return back()->withInput($request->only('code', 'name'))->withErrors(['auth_code' => $twoFactor->whyRefused($request->user(), (string) $data['auth_code'])]);
        }
        $channel = Channel::where('code', $data['code'])->first();
        $rotate = $channel !== null;
        $secret = Str::random(64);
        $channel ??= new Channel(['code' => $data['code'], 'key_id' => 'bss_'.Str::lower(Str::random(24))]);
        $channel->fill(['name' => $data['name'], 'secret' => $secret, 'active' => true])->save();
        SettingChange::create(['key' => "integration.api_clients.{$channel->code}", 'old_value' => $rotate ? 'key '.$channel->key_id : null,
            'new_value' => $rotate ? 'new secret' : 'created, key '.$channel->key_id,
            'by' => mb_substr($request->user()->name.' <'.$request->user()->email.'>', 0, 150), 'reason' => $data['reason']]);
        Log::warning($rotate ? 'API client secret replaced' : 'API client created', ['channel' => $channel->code, 'by' => $request->user()->email]);

        return response()->view('staff.settings-integration-secret', ['channel' => $channel, 'secret' => $secret, 'rotate' => $rotate])
            ->header('Cache-Control', 'no-store, private');
    }
}
