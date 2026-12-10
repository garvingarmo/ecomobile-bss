<?php

namespace App\Plans;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Reads the staff plan form: dollars to cents, tick boxes to booleans, lists. */
final class PlanForm
{
    public static function rules(?Plan $plan = null): array
    {
        $int = ['nullable', 'integer', 'min:0', 'max:100000000'];
        $money = ['nullable', 'numeric', 'min:0', 'max:100000'];

        return [
            'code' => $plan ? ['prohibited'] : ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9-]+$/', function ($a, $v, $fail) { if (is_string($v) && \App\Models\Plan::where('code', strtoupper($v))->exists()) { $fail('This plan code is already used.'); } }],
            'internal_name' => ['required', 'string', 'max:150'],
            'kind' => ['nullable', Rule::in(array_keys(Plan::KINDS))],
            'addon_validity' => ['nullable', Rule::in(array_keys(Plan::ADDON_VALIDITY))],
            'ild_kind' => ['nullable', Rule::in(array_keys(Plan::ILD_KINDS))], 'addon_type' => ['nullable', Rule::in(array_keys(Plan::ADDON_TYPES))],
            't5_plan_code' => ['nullable', 'required_if:activate_via,telgoo5', 'string', 'max:40', 'regex:/^[A-Za-z0-9._-]+$/'],
            'portal_plan_id' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9-]+$/', Rule::unique('plans', 'portal_plan_id')->ignore($plan?->id)],
            'name' => ['required', 'string', 'max:150'],
            'badge' => ['nullable', 'string', 'max:40'],
            'description' => ['nullable', 'string', 'max:2000'],
            'plan_type' => ['required', Rule::in(array_keys(Plan::PLAN_TYPES))],
            'service_type' => ['required', 'in:prepaid,postpaid'],
            'account_type' => ['required', Rule::in(array_keys(Plan::ACCOUNT_TYPES))],
            'group' => ['required', Rule::in(array_keys(Plan::GROUPS))],
            'display_order' => ['required', 'integer', 'min:0', 'max:10000'],
            'max_lines' => ['required', 'integer', 'min:1', 'max:50'],
            'networks' => ['required', 'array', 'min:1'], 'networks.*' => [Rule::in(array_keys(Plan::NETWORKS))],
            'talk_minutes' => $int, 'texts' => $int, 'data_mb' => $int, 'high_speed_mb' => $int, 'hotspot_mb' => $int,
            // The form sends data as an amount + unit (MB or GB); files and older forms send *_mb.
            'data_amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'], 'high_speed_amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'hotspot_amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'data_unit' => ['nullable', 'in:MB,GB'], 'high_speed_unit' => ['nullable', 'in:MB,GB'], 'hotspot_unit' => ['nullable', 'in:MB,GB'],
            'after_high_speed' => ['nullable', 'string', 'max:40'],
            'cycle_type' => ['required', 'in:days,month'],
            'cycle_days' => ['required', 'integer', 'min:1', 'max:365'],
            'states_mode' => ['required', 'in:all,some'],
            'states' => ['nullable', 'array'], 'states.*' => ['string', 'size:2'],
            'activate_via' => ['nullable', Rule::in(array_keys(Plan::ACTIVATE_VIA))],
            'channels' => ['nullable', 'array'], 'channels.*' => [Rule::in(array_keys(Plan::CHANNELS))],
            'seller_roles' => ['nullable', 'array'], 'seller_roles.*' => [Rule::in(User::ROLES)],
            'grace_days' => ['nullable', 'integer', 'min:0', 'max:60'],
            'number_retention_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'reactivation_fee' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'fallback_plan_id' => ['nullable', 'integer', 'exists:plans,id'],
            'max_cycles_per_customer' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'advance_months_max' => ['required', 'integer', 'min:1', 'max:12'],
            'advance_discount_pct' => ['required', 'integer', 'min:0', 'max:50'],
            'autopay_discount_card' => $money, 'autopay_discount_bank' => $money,
            'tax_mode' => ['nullable', 'in:included,added'],
            'tax_product_code' => ['nullable', 'string', 'max:40'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ];
    }

    public static function data(Request $request): array
    {
        $d = $request->only(['code', 'kind', 'addon_validity', 'addon_type', 'ild_kind', 'internal_name', 'portal_plan_id', 't5_plan_code', 'activate_via', 'name', 'badge', 'description', 'plan_type', 'service_type', 'account_type',
            'group', 'display_order', 'max_lines', 'networks', 'talk_minutes', 'texts', 'data_mb', 'high_speed_mb',
            'after_high_speed', 'hotspot_mb', 'cycle_type', 'cycle_days', 'grace_days', 'number_retention_days',
            'fallback_plan_id', 'max_cycles_per_customer', 'advance_months_max', 'advance_discount_pct', 'tax_mode',
            'tax_product_code']);
        foreach (['unlimited_talk', 'unlimited_text', 'unlimited_data', 'international', 'roaming', 'in_activation_wizard',
            'esim_allowed', 'physical_allowed', 'byod_only', 'auto_renew_allowed', 'autopay_allowed', 'notifications', 'regulatory_fee'] as $b) {
            $d[$b] = $request->boolean($b);
        }
        $d['kind'] = in_array($d['kind'] ?? null, array_keys(Plan::KINDS), true) ? $d['kind'] : 'plan';
        $d['addon_validity'] = $d['kind'] === 'addon' ? ($d['addon_validity'] ?? 'period') : null;
        $d['addon_type'] = in_array($d['addon_type'] ?? null, array_keys(Plan::ADDON_TYPES), true) ? $d['addon_type'] : 'data';
        $d['ild_kind'] = $d['addon_type'] === 'ild' && in_array($d['ild_kind'] ?? null, array_keys(Plan::ILD_KINDS), true) ? $d['ild_kind'] : null;
        // sold for new numbers / port-ins: on unless switched off (the form sends 0 for an unticked box; a plan file may leave them out)
        $d['allow_new'] = $request->boolean('allow_new', true);
        $d['allow_port_in'] = $request->boolean('allow_port_in', true);
        foreach (['data' => 'data_mb', 'high_speed' => 'high_speed_mb', 'hotspot' => 'hotspot_mb'] as $f => $col) {
            if ($request->has($f.'_amount')) {
                $amount = $request->input($f.'_amount');
                $d[$col] = $amount === null || $amount === '' ? null : (int) round(((float) $amount) * ($request->input($f.'_unit') === 'MB' ? 1 : 1024));
            }
        }
        if ($request->has('data_amount') && ($d['data_mb'] ?? null) === null && ($d['high_speed_mb'] ?? null) !== null) {
            $d['data_mb'] = $d['high_speed_mb'];   // empty total = same as high speed
        }
        $d['reactivation_fee_cents'] = $request->has('reactivation_fee') ? self::centsOrNull($request->input('reactivation_fee')) : ($request->input('reactivation_fee_cents'));
        foreach (['talk_minutes', 'texts', 'data_mb', 'high_speed_mb', 'hotspot_mb', 'grace_days', 'number_retention_days', 'reactivation_fee_cents', 'fallback_plan_id', 'max_cycles_per_customer'] as $n) {
            $d[$n] = ($d[$n] ?? '') === '' || $d[$n] === null ? null : (int) $d[$n];
        }
        foreach (['display_order', 'max_lines', 'cycle_days', 'advance_months_max', 'advance_discount_pct'] as $n) {
            $d[$n] = (int) $d[$n];
        }
        foreach (['badge', 'description', 'after_high_speed', 'tax_mode', 'tax_product_code'] as $n) {
            $d[$n] = ($d[$n] ?? '') === '' ? null : $d[$n];
        }
        $d['states'] = $request->input('states_mode') === 'all' ? null : array_values(array_map('strtoupper', $request->input('states', [])));
        $d['channels'] = array_values($request->input('channels', []));
        $roles = array_values($request->input('seller_roles', []));
        $d['seller_roles'] = $roles === [] ? null : $roles;
        $d['autopay_discount_card_cents'] = self::cents($request->input('autopay_discount_card'));
        $d['autopay_discount_bank_cents'] = self::cents($request->input('autopay_discount_bank'));
        if (isset($d['code'])) {
            $d['code'] = strtoupper($d['code']);
        }

        return $d;
    }

    public static function cents(mixed $dollars): int
    {
        return $dollars === null || $dollars === '' ? 0 : (int) round(((float) $dollars) * 100);
    }

    public static function centsOrNull(mixed $dollars): ?int
    {
        return $dollars === null || $dollars === '' ? null : (int) round(((float) $dollars) * 100);
    }
}
