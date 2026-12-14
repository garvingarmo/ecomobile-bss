<?php

namespace App\Lines;

use App\Carriers\Functions;
use App\Inventory\SimInventory;
use App\Models\Carrier;
use App\Models\CarrierBillingCode;
use App\Models\CarrierFunction;
use App\Models\CarrierPlan;
use App\Models\Customer;
use App\Models\Line;
use App\Models\PortIn;
use App\Models\LineEvent;
use App\Models\Plan;
use App\Models\ServiceZip;
use App\Suppliers\ActivationRequest;
use App\Suppliers\PortRequest;
use App\Suppliers\Address;
use App\Suppliers\Supplier;
use App\Suppliers\SupplierResult;
use App\Suppliers\Suppliers;
use App\Support\Settings;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What happens to a BSS line: activation, renewal, plan change, suspension on the carrier's suspend plan and return.
 *
 * Suspension (decision 33): the customer keeps their EcoMobile plan (plan_id) and the line moves, at the carrier, to the
 * carrier's suspend plan (PWG 888, hotlined). On a top-up the line goes back: billing code first and confirmed
 * (decision 32: the home code on the same plan, the new plan's default on another plan), then the carrier plan, then
 * the hotline is removed. Each step is skipped when already done, so a retry carries on where it stopped.
 *
 * Calls go one after the other as soon as the previous one answers (no pauses), straight to the carrier: a step that
 * fails stops the flow and leaves the line as it is, with the reason in `attention`.
 */
class LineService
{
    /** Checks already passed in this request (order pre-checks), so a line is not checked twice: iccid => note, msisdn => note. */
    private array $simChecked = [];

    private array $portChecked = [];

    public function __construct(private readonly Suppliers $suppliers, private readonly SimInventory $inventory) {}

    /** The carrier's device (IMEI) check, read-only: the neutral answer (supported, esim, wifi_calling, make, model, reason). */
    public function deviceCheck(Carrier $carrier, string $imei): array
    {
        $this->ready($carrier, 'device_check');
        try {
            $r = $this->suppliers->get($carrier->code)->queryDevice($imei);
        } catch (Throwable $e) {
            throw new LineProblem('Device check not sent: '.$e->getMessage(), 0, $e);
        }
        if ($r->unknown()) {
            throw new LineProblem("{$carrier->name} did not answer the device check: try again in a moment.");
        }
        if (! $r->ok()) {
            throw new LineProblem('Device check refused: '.rtrim($r->errorMessage ?? $r->errorCode ?? 'no reason given', '.').'.');
        }

        return $r->data;
    }

    /** The carrier's port-in check (read-only); the result is kept for this request. */
    public function portCheck(Carrier $carrier, string $msisdn, string $iccid): string
    {
        if (isset($this->portChecked[$msisdn])) {
            return $this->portChecked[$msisdn];
        }
        $this->ready($carrier, 'port_in');
        try {
            $check = $this->suppliers->get($carrier->code)->validatePort($msisdn, $iccid);
        } catch (Throwable $e) {
            throw new LineProblem('Port-in check not sent: '.$e->getMessage(), 0, $e);
        }
        if ($check->unknown()) {
            throw new LineProblem("{$carrier->name} did not answer the port-in check: try again in a moment.");
        }
        if (! $check->ok()) {
            throw new LineProblem('This number cannot be ported in: '.rtrim($check->errorMessage ?? $check->errorCode ?? 'no reason given', '.').'.');
        }

        return $this->portChecked[$msisdn] = (($check->data['description'] ?? '') ?: 'eligible');
    }

    /**
     * A new line on a SIM with an EcoMobile plan (staff; test lines first).
     *
     * Every new line waits for payment, held at the carrier (owner, Dec 14 2026): on the carrier's activation plan when
     * it has one (PWG 999 STARTER PLAN, hotlined), otherwise on its own plan (PWG holds new lines in Pending Activation).
     * Status pending_payment, no expiry. The payment starts it (topUpFromWallet → restore): the plan change from the
     * activation plan, then the hotline off; the plan period runs from then. $paid: the payment is already in the account
     * wallet, so the start follows at once (owner: activations top up the line itself).
     */
    public function activate(Customer $customer, Carrier $carrier, Plan $plan, string $iccid, string $zip, string $by, ?string $label = null, ?string $imei = null, bool $paid = true, ?array $port = null, bool $wifiCalling = true): Line
    {
        if ($port !== null) {
            return $this->portInLine($customer, $carrier, $plan, $iccid, $zip, $by, $label, $imei, $paid, $port, $wifiCalling);
        }
        if ($customer->status === 'closed') {
            throw new LineProblem("Account {$customer->account_number} is closed.");
        }
        $cp = $this->carrierPlan($plan, $carrier);
        $startPlan = $this->activationPlan($carrier) ?? $cp;
        $this->ready($carrier, 'activate');
        if (Line::where('iccid', $iccid)->whereIn('status', ['activating', 'pending_payment', 'active', 'hotlined', 'suspended'])->exists()) {
            throw new LineProblem("SIM {$iccid} already has a line in the BSS.");
        }
        $simCheck = $this->simCheck($carrier, $iccid);   // nothing is stored or sent when it fails

        $line = Line::create(['customer_id' => $customer->id, 'carrier_id' => $carrier->id, 'plan_id' => $plan->id, 'iccid' => $iccid, 'imei' => $imei, 'zip' => $zip,
            'status' => 'activating', 'label' => $label, 'created_by' => mb_substr($by, 0, 150)]);

        $this->event($line, 'call', 'SIM check: '.$simCheck, ['iccid' => $iccid], $by);

        $reservation = null;
        if ($this->inventory->find($iccid) !== null) {
            $r = $this->inventory->reserve($iccid, 'line-'.$line->id, $by);
            if (! $r->ok) {
                $line->update(['status' => 'failed', 'attention' => "SIM not available in inventory ({$r->reason})."]);
                $this->event($line, 'step_failed', 'SIM not available in inventory', ['reason' => $r->reason], $by);
                throw new LineProblem("SIM {$iccid} is not available in inventory ({$r->reason}).");
            }
            $reservation = $r->reservation;
        }

        $code = $cp->billingCode;
        $e911 = $wifiCalling ? $this->e911($customer) : null;   // Wi-Fi Calling OFF: no E911 address, so the carrier does not add it
        $state = ServiceZip::where('zip', $zip)->value('state') ?? $customer->state;
        // The billing code is the plan's own from the start, so starting the plan later is a plan change only.
        $result = $this->call($line, 'activate', 'Activate on plan '.$startPlan->code.($code ? ' with billing code '.$code->code : ''), $by,
            fn (Supplier $s) => $s->activate(new ActivationRequest($iccid, $zip, $startPlan->code, imei: $imei, label: 'line-'.$line->id,
                e911: $e911, billingCode: $code?->code, state: $state)));

        if ($result->ok()) {
            // Every new line waits, hotlined at the carrier, until it is paid (owner, Dec 14 2026: PWG holds new lines in
            // Pending Activation; 999 STARTER PLAN is the activation plan). The payment starts it: plan change when on the
            // activation plan, then the hotline off; the plan period runs from then.
            $msisdn = $result->data['msisdn'] ?? null;
            $waiting = $startPlan->id !== $cp->id;
            $line->update(['status' => 'pending_payment', 'msisdn' => $msisdn, 'carrier_plan_id' => $startPlan->id,
                'home_billing_code_id' => $code?->id, 'billing_code_id' => $code?->id, 'activated_at' => now(), 'hotlined' => true,
                'paid_through' => null,
                'attention' => $msisdn ? null : 'Activated, but the carrier did not send the number: check the call log and enter it.']);
            if ($reservation) {
                $this->inventory->markUsed($reservation, 'line-'.$line->id, $by);
            }
            $wifiCalling ? $this->wifiCalling($line, $result, $by) : $line->update(['wifi_calling' => 'off']);
            $this->event($line, 'activated', 'Activated'.($msisdn ? ' as '.$line->number() : '').($waiting ? ' on the activation plan '.$startPlan->code : ' on '.$cp->code)
                .', waiting for payment (held at the carrier)', ['plan' => $plan->code, 'carrier_plan' => $startPlan->code, 'billing_code' => $code?->code], $by);
            if ($paid && $msisdn) {
                try {
                    $this->topUpFromWallet($line->fresh(), $plan, $by);
                } catch (LineProblem) {
                    // The line keeps the reason in `attention` and waits; staff press Top up to carry on.
                }
            }
        } elseif ($result->unknown()) {
            $line->update(['attention' => 'No answer to the activation: check the SIM at the carrier before trying again.']);
        } else {
            $line->update(['status' => 'failed', 'attention' => 'Activation refused: '.($result->errorMessage ?? $result->errorCode)]);
            if ($reservation) {
                $this->inventory->markCheck($reservation, 'refused by the carrier: '.$result->errorCode, $by);
            }
        }

        return $line->fresh();
    }

    /**
     * Port-in (owner, Dec 8 2026): a new line with the customer's number from another carrier. Checked first (SIM,
     * then the carrier's port eligibility: nothing is stored when either fails), then sent on the activation plan with the
     * plan's billing code, like a new number. The line is "porting" until the carrier completes the port (checked by
     * `lines:check-ports`); then it waits for payment or is topped up, like any activation.
     *
     * $port: msisdn, account, pin, first_name, last_name, billing (Address), authorized_by.
     */
    private function portInLine(Customer $customer, Carrier $carrier, Plan $plan, string $iccid, string $zip, string $by, ?string $label, ?string $imei, bool $paid, array $port, bool $wifiCalling = true): Line
    {
        if ($customer->status === 'closed') {
            throw new LineProblem("Account {$customer->account_number} is closed.");
        }
        $msisdn = (string) $port['msisdn'];
        $cp = $this->carrierPlan($plan, $carrier);
        $startPlan = $this->activationPlan($carrier) ?? $cp;
        $this->ready($carrier, 'port_in');
        if (Line::where('iccid', $iccid)->whereIn('status', ['activating', 'porting', 'pending_payment', 'active', 'hotlined', 'suspended'])->exists()) {
            throw new LineProblem("SIM {$iccid} already has a line in the BSS.");
        }
        if (Line::where('msisdn', $msisdn)->whereIn('status', ['activating', 'porting', 'pending_payment', 'active', 'hotlined', 'suspended'])->exists()) {
            throw new LineProblem('The number '.self::formatNumber($msisdn).' is already on a BSS line.');
        }
        $simCheck = $this->simCheck($carrier, $iccid);
        $portNote = $this->portCheck($carrier, $msisdn, $iccid);

        $line = Line::create(['customer_id' => $customer->id, 'carrier_id' => $carrier->id, 'plan_id' => $plan->id, 'iccid' => $iccid, 'imei' => $imei, 'zip' => $zip,
            'msisdn' => $msisdn, 'status' => 'activating', 'label' => $label, 'created_by' => mb_substr($by, 0, 150)]);
        $this->event($line, 'call', 'SIM check: '.$simCheck.'; port-in check: '.$portNote, ['iccid' => $iccid, 'msisdn' => $msisdn], $by);

        $reservation = null;
        if ($this->inventory->find($iccid) !== null) {
            $r = $this->inventory->reserve($iccid, 'line-'.$line->id, $by);
            if (! $r->ok) {
                $line->update(['status' => 'failed', 'attention' => "SIM not available in inventory ({$r->reason})."]);
                throw new LineProblem("SIM {$iccid} is not available in inventory ({$r->reason}).");
            }
            $reservation = $r->reservation;
        }

        $code = $cp->billingCode;
        $e911 = $wifiCalling ? $this->e911($customer) : null;   // Wi-Fi Calling OFF: no E911 address, so the carrier does not add it
        $state = ServiceZip::where('zip', $zip)->value('state') ?? $customer->state;
        $request = new PortRequest(new ActivationRequest($iccid, $zip, $startPlan->code, imei: $imei, label: 'line-'.$line->id, e911: $e911,
            billingCode: $code?->code, state: $state), $msisdn, (string) $port['account'], (string) $port['pin'], (string) $port['first_name'],
            (string) $port['last_name'], $port['billing'], (string) $port['authorized_by']);
        $result = $this->call($line, 'port_in', 'Port-in of '.self::formatNumber($msisdn).' on plan '.$startPlan->code.($code ? ' with billing code '.$code->code : ''), $by,
            fn (Supplier $s) => $s->portIn($request));

        if ($result->ok() || $result->unknown()) {
            $line->update(['status' => 'porting', 'carrier_plan_id' => $startPlan->id, 'home_billing_code_id' => $code?->id, 'billing_code_id' => $code?->id,
                'hotlined' => true,
                'attention' => $result->unknown() ? 'No answer to the port-in: the port status check will tell whether it started.' : null]);
            if ($reservation) {
                $this->inventory->markUsed($reservation, 'line-'.$line->id, $by);
            }
            $b = $port['billing'];
            PortIn::create(['line_id' => $line->id, 'carrier_id' => $carrier->id, 'msisdn' => $msisdn,
                'status' => $result->ok() ? 'pending' : 'unknown', 'carrier_status' => mb_substr((string) ($result->data['description'] ?? ''), 0, 191) ?: null,
                'old_account' => (string) $port['account'], 'old_pin' => (string) $port['pin'], 'first_name' => $port['first_name'], 'last_name' => $port['last_name'],
                'billing' => ['street1' => $b->street1, 'street2' => $b->street2, 'city' => $b->city, 'state' => $b->state, 'zip' => $b->zip],
                'authorized_by' => $port['authorized_by'], 'pay_on_completion' => $paid, 'created_by' => mb_substr($by, 0, 150)]);
            $this->event($line, 'porting', 'Port-in of '.self::formatNumber($msisdn).' started; the line activates when the old carrier releases the number',
                ['carrier_plan' => $startPlan->code, 'billing_code' => $code?->code], $by);
        } else {
            $line->update(['status' => 'failed', 'msisdn' => null, 'attention' => 'Port-in refused: '.($result->errorMessage ?? $result->errorCode)]);
            if ($reservation) {
                $this->inventory->release($reservation, 'port-in refused', $by);
            }
        }

        return $line->fresh();
    }

    /**
     * An activation the carrier did not answer (line "activating"): asks for the SIM. In use → it was activated; the
     * line is completed as a normal activation, except that the number is unknown (staff enter it from the carrier's
     * portal; the order watch then tops it up). Still free → 'free' (the caller decides when to give up). Returns
     * 'activated', 'free' or 'unknown'.
     */
    public function recheckActivation(Line $line, string $by): string
    {
        if ($line->status !== 'activating') {
            return 'activated';
        }
        $r = $this->call($line, 'sim_status', 'SIM check after no answer', $by, fn (Supplier $s) => $s->querySim($line->iccid));
        if (! $r->ok()) {
            return 'unknown';
        }
        $status = strtolower((string) ($r->data['status'] ?? ''));
        $inUse = ($r->data['activation_eligible'] ?? null) === false || in_array($status, ['inuse', 'in_use', 'active', 'used'], true);
        if (! $inUse) {
            return 'free';
        }
        $cp = $this->carrierPlan($line->plan, $line->carrier);
        $startPlan = $this->activationPlan($line->carrier) ?? $cp;
        $line->update(['status' => 'pending_payment', 'carrier_plan_id' => $startPlan->id,
            'home_billing_code_id' => $cp->billing_code_id, 'billing_code_id' => $cp->billing_code_id, 'activated_at' => now(), 'hotlined' => true,
            'paid_through' => null,
            'attention' => 'Activated at '.$line->carrier->name.' (its answer was lost): enter the number from the carrier\'s portal.']);
        $reservation = \App\Models\Sim::where('iccid', $line->iccid)->value('reservation');
        if ($reservation) {
            $this->inventory->markUsed($reservation, 'line-'.$line->id, $by);
        }
        $this->event($line, 'activated', 'Activated (found by the SIM check after no answer); number unknown', ['sim_status' => $status], $by);

        return 'activated';
    }

    /** An unanswered activation that never went through: the line fails and its SIM goes back to stock. */
    public function abandonActivation(Line $line, string $by, string $why): void
    {
        if ($line->status !== 'activating') {
            return;
        }
        $line->update(['status' => 'failed', 'attention' => $why]);
        $reservation = \App\Models\Sim::where('iccid', $line->iccid)->value('reservation');
        if ($reservation) {
            $this->inventory->release($reservation, 'not activated: '.$why, $by);
        }
        $this->event($line, 'step_failed', 'Not activated: '.$why, [], $by);
    }

    /**
     * Asks the carrier where a port-in stands and acts on it: completed → the line activates (and is topped up when it was
     * paid); cancelled → the line fails; needs a fix → staff are told. Returns the status.
     */
    public function checkPort(PortIn $port, string $by): string
    {
        $line = $port->line;
        $r = $this->call($line, 'port_in', 'Port-in status', $by, fn (Supplier $s) => $s->queryPortIn($port->msisdn));
        $port->increment('checks');
        $port->update(['last_checked_at' => now()]);
        if (! $r->ok()) {
            return $port->status;
        }
        $status = (string) ($r->data['status'] ?? 'unknown');
        $said = mb_substr((string) ($r->data['description'] ?? ''), 0, 191);
        $changed = $status !== $port->status || $said !== (string) $port->carrier_status;
        $port->update(['status' => $status === 'completed' || $status === 'cancelled' ? $port->status : $status, 'carrier_status' => $said ?: $port->carrier_status]);

        if ($status === 'completed') {
            $this->completePort($port, $by);
        } elseif ($status === 'cancelled') {
            $this->closePort($port, 'cancelled', 'Port-in cancelled at the carrier'.($said ? " ({$said})" : '').'.', $by);
        } elseif ($status === 'resolution_required') {
            $line->update(['attention' => 'Port-in needs a fix: '.($said ?: 'check the account number, PIN, name and address with the customer').'. Use "Fix the port-in".']);
            if ($changed) {
                $this->event($line, 'port_status', 'Port-in needs a fix'.($said ? ": {$said}" : ''), [], $by);
            }
        } elseif ($changed) {
            $this->event($line, 'port_status', 'Port-in: '.(PortIn::LABELS[$status] ?? $status).($said ? " ({$said})" : ''), [], $by);
        }

        return $port->fresh()->status;
    }

    private function completePort(PortIn $port, string $by): void
    {
        $line = $port->line;
        $waiting = true;   // like every new line: held until paid (owner, Dec 14 2026)
        $port->update(['status' => 'completed', 'completed_at' => now(), 'old_account' => null, 'old_pin' => null]);
        $line->update(['status' => 'pending_payment', 'hotlined' => true, 'activated_at' => now(), 'attention' => null, 'paid_through' => null]);
        if ($line->customer && $line->customer->status === 'pending') {
            $line->customer->update(['status' => 'active']);
        }
        $this->event($line, 'activated', 'Port-in completed: '.$line->number().' is on the line'.($waiting ? ', waiting for payment' : ''), [], $by);
        if ($port->pay_on_completion) {
            try {
                $this->topUpFromWallet($line->fresh(), $line->plan, $by);
            } catch (LineProblem) {
                // The line keeps the reason in `attention`; staff press Top up to carry on.
            }
        }
    }

    private function closePort(PortIn $port, string $status, string $why, string $by): void
    {
        $line = $port->line;
        $port->update(['status' => $status, 'cancelled_at' => now(), 'old_account' => null, 'old_pin' => null]);
        $line->update(['status' => 'failed', 'msisdn' => null, 'attention' => $why.' Check the SIM before using it again.']);
        $this->event($line, 'port_cancelled', $why, [], $by);
    }

    /** New details for a port-in that needs a fix (account, PIN, name, address). $d: as for activate's $port. */
    public function fixPort(PortIn $port, array $d, string $by): void
    {
        if (! $port->open()) {
            throw new LineProblem('This port-in is '.(PortIn::LABELS[$port->status] ?? $port->status).'.');
        }
        $line = $port->line;
        $request = new PortRequest(new ActivationRequest($line->iccid, (string) $line->zip, (string) $line->carrierPlan?->code, e911: $this->lineE911($line)),
            $port->msisdn, (string) ($d['account'] ?? '') ?: (string) $port->old_account, (string) ($d['pin'] ?? '') ?: (string) $port->old_pin,
            $d['first_name'], $d['last_name'], $d['billing'], $d['authorized_by']);
        $this->step($line, 'port_in', 'Fix port-in details', $by, fn (Supplier $s) => $s->modifyPortIn($request, $port->order_id));
        $b = $d['billing'];
        $port->update(['status' => 'pending', 'old_account' => $request->accountNumber, 'old_pin' => $request->pin, 'first_name' => $d['first_name'],
            'last_name' => $d['last_name'], 'authorized_by' => $d['authorized_by'],
            'billing' => ['street1' => $b->street1, 'street2' => $b->street2, 'city' => $b->city, 'state' => $b->state, 'zip' => $b->zip]]);
        $line->update(['attention' => null]);
        $this->event($line, 'port_fixed', 'Port-in details corrected and sent again', [], $by);
    }

    public function cancelPort(PortIn $port, string $by, string $why = 'cancelled by staff'): void
    {
        if (! $port->open()) {
            throw new LineProblem('This port-in is '.(PortIn::LABELS[$port->status] ?? $port->status).'.');
        }
        $line = $port->line;
        $this->step($line, 'port_in', 'Cancel port-in', $by, fn (Supplier $s) => $s->cancelPortIn($port->msisdn, $line->iccid));
        $this->closePort($port, 'cancelled', 'Port-in '.$why.'.', $by);
    }

    /** Open port-ins: status check; auto-cancel after the carrier's port_cancel_days (default 30, owner Dec 3 2026). */
    public function checkPorts(string $by = 'lines:check-ports'): array
    {
        $counts = ['checked' => 0, 'completed' => 0, 'cancelled' => 0, 'needs_fix' => 0, 'errors' => 0];
        foreach (PortIn::whereIn('status', PortIn::OPEN)->with('line.carrier')->get() as $port) {
            try {
                $days = (int) ($port->carrier->setting('port_cancel_days') ?: 30);
                if ($port->created_at->lt(now()->subDays($days))) {
                    $this->cancelPort($port, $by, "cancelled automatically after {$days} days without completion");
                    $counts['cancelled']++;

                    continue;
                }
                $status = $this->checkPort($port, $by);
                $counts['checked']++;
                $counts['completed'] += $status === 'completed' ? 1 : 0;
                $counts['cancelled'] += $status === 'cancelled' ? 1 : 0;
                $counts['needs_fix'] += $status === 'resolution_required' ? 1 : 0;
            } catch (Throwable $e) {
                $counts['errors']++;
                \Illuminate\Support\Facades\Log::warning('Port-in check failed', ['port_in' => $port->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }

        return $counts;
    }

    public static function formatNumber(string $msisdn): string
    {
        return preg_replace('/^(\d{3})(\d{3})(\d{4})$/', '($1) $2-$3', $msisdn) ?? $msisdn;
    }

    /**
     * Before any activation (owner, Dec 4 2026, as the dealer portal does): the SIM in BSS inventory, when it is there,
     * must belong to the carrier and be free (and must be there when Settings → Activation says so); then the carrier
     * itself must say it can be activated. Returns a short note for the line's history.
     */
    public function simCheck(Carrier $carrier, string $iccid): string
    {
        if (isset($this->simChecked[$iccid])) {
            return $this->simChecked[$iccid];
        }
        $sim = $this->inventory->find($iccid);
        if ($sim !== null && $sim->supplier !== $carrier->code) {
            throw new LineProblem("This SIM belongs to another carrier in inventory, not {$carrier->name}.");
        }
        if ($sim !== null && $sim->status !== \App\Inventory\SimStatus::InStock) {
            throw new LineProblem("This SIM is not free in inventory (it is {$sim->status->value}).");
        }
        if ($sim === null && Settings::get('activation.sim_in_inventory')) {
            throw new LineProblem('This SIM is not in BSS inventory.');
        }

        $this->ready($carrier, 'sim_status');
        try {
            $r = $this->suppliers->get($carrier->code)->querySim($iccid);
        } catch (Throwable $e) {
            throw new LineProblem('SIM check not sent: '.$e->getMessage(), 0, $e);
        }
        if ($r->unknown()) {
            throw new LineProblem("{$carrier->name} did not answer the SIM check: try again in a moment.");
        }
        if (! $r->ok()) {
            throw new LineProblem("{$carrier->name} refused the SIM: ".rtrim($r->errorMessage ?? $r->errorCode ?? 'no reason given', '.').'.');
        }
        $status = (string) ($r->data['status'] ?? '');
        if (($r->data['activation_eligible'] ?? null) === false) {
            throw new LineProblem("{$carrier->name} says this SIM cannot be activated".($status !== '' ? " (status {$status})" : '').'.');
        }

        return $this->simChecked[$iccid] = 'eligible'.($status !== '' ? " (status {$status})" : '').($sim ? ', free in inventory' : ', not in BSS inventory');
    }

    public const HOTLINE_REASONS = ['lost' => 'Lost phone', 'stolen' => 'Stolen phone', 'customer_request' => 'Customer request', 'other' => 'Other'];

    /**
     * Suspension asked for by the customer (lost or stolen phone, owner Dec 4 2026): only the hotline is added. The plan,
     * balances, renewals and payments carry on; the BSS plan is not changed. Status "hotlined".
     */
    public function hotline(Line $line, string $by, string $reason): void
    {
        self::notTelgoo5($line);
        if ($line->status !== 'active') {
            throw new LineProblem("A {$line->status} line cannot be suspended this way.");
        }
        $this->step($line, 'suspend', 'Hotline', $by, fn (Supplier $s) => $s->suspend((string) $line->msisdn));
        $line->update(['status' => 'hotlined', 'hotlined' => true, 'attention' => null]);
        $this->event($line, 'hotlined', 'Suspended by request ('.(self::HOTLINE_REASONS[$reason] ?? $reason).'): hotline added; plan and renewals continue', [], $by);
    }

    /** The customer's suspension lifted: the hotline is removed. */
    public function removeHotline(Line $line, string $by): void
    {
        self::notTelgoo5($line);
        if ($line->status !== 'hotlined') {
            throw new LineProblem("A {$line->status} line has no customer suspension to lift.");
        }
        $this->step($line, 'restore', 'Remove hotline', $by, fn (Supplier $s) => $s->restore((string) $line->msisdn));
        $line->update(['status' => 'active', 'hotlined' => false, 'attention' => null]);
        $this->event($line, 'unhotlined', 'Suspension lifted: hotline removed', [], $by);
    }

    /**
     * Non-payment (decision 33): plan expired unpaid (prepaid), done by the expiry check. Moves the line to the carrier's
     * suspend plan; the customer keeps their plan in the BSS.
     */
    public function suspend(Line $line, string $by, string $why = 'plan expired unpaid'): void
    {
        self::notTelgoo5($line);
        if (! in_array($line->status, ['active', 'hotlined', 'suspended'], true)) {
            throw new LineProblem("A {$line->status} line cannot be suspended.");
        }
        $carrier = $line->carrier;
        $suspendPlan = $this->suspendPlan($carrier);

        if ($line->carrier_plan_id !== $suspendPlan->id) {
            $this->step($line, 'change_plan', "Change plan to the suspend plan {$suspendPlan->code}", $by,
                fn (Supplier $s) => $s->changePlan((string) $line->msisdn, $line->iccid, $suspendPlan->code));
            $line->update(['carrier_plan_id' => $suspendPlan->id, 'status' => 'suspended', 'suspended_at' => $line->suspended_at ?? now(),
                'hotlined' => ! $carrier->setting('suspend_hotline') || $line->hotlined]);
        }
        $line->update(['status' => 'suspended', 'suspended_at' => $line->suspended_at ?? now()]);

        if ($carrier->setting('suspend_hotline') && ! $line->hotlined) {
            $this->step($line, 'suspend', 'Hotline', $by, fn (Supplier $s) => $s->suspend((string) $line->msisdn));
            $line->update(['hotlined' => true]);
        }

        if ($carrier->setting('suspend_moves_code') && $suspendPlan->billing_code_id && $line->billing_code_id !== $suspendPlan->billing_code_id) {
            $this->step($line, 'billing_code', 'Change billing code to '.$suspendPlan->billingCode->code, $by,
                fn (Supplier $s) => $s->changeBillingCode((string) $line->msisdn, $suspendPlan->billingCode->code));
            $line->update(['billing_code_id' => $suspendPlan->billing_code_id]);
        }

        $line->update(['attention' => null]);
        $this->event($line, 'suspended', 'Suspended: '.$why, ['carrier_plan' => $suspendPlan->code, 'billing_code' => $line->billingCode?->code], $by);
        if ($why === 'plan expired unpaid') {
            app(\App\Notices\Notices::class)->suspended($line);
        }
    }

    /**
     * A top-up for $plan (payment is taken in the portal): a suspended line returns; an active line on the same plan
     * renews; an active line on another plan changes plan. Returns a summary for staff.
     */
    /**
     * Pays a top-up from the account wallet (docs/accounts-design.md): the period's price (multi-line discount, tax) is
     * debited first and given back (reversal) if the carrier refuses. Callers credit the payment to the wallet first.
     */
    public function topUpFromWallet(Line $line, Plan $plan, string $by, string $channel = 'system', bool $autopay = false): string
    {
        self::notTelgoo5($line);
        $customer = $line->customer ?? throw new LineProblem('This line has no account.');
        $type = match (true) { $line->status === 'pending_payment' => 'activation', $line->status === 'suspended' => 'restore', $plan->id === $line->plan_id => 'renewal', default => 'plan_change' };
        $price = app(\App\Billing\RenewalPrice::class)->forLine($line, $plan, $autopay && $type === 'renewal');
        $wallet = app(\App\Billing\Wallet::class);
        try {
            $wallet->debit($customer, $price['total'], $type, $by, $channel, null, $line->id, $plan->code.' for '.$line->number()
                .($price['discount'] ? ' (autopay discount '.\App\Support\Fmt::money($price['discount']).')' : ''));
        } catch (\App\Billing\InsufficientFunds $e) {
            throw new LineProblem($e->getMessage().' Add a payment first.');
        }
        try {
            $done = $this->topUp($line, $plan, $by);
            if (in_array($type, ['renewal', 'restore', 'activation'], true)) {
                $line->refresh();
                app(\App\Notices\Notices::class)->renewed($line, $price['total'], 'renewed-'.$line->id.'-'.$line->paid_through?->toDateString());
            }

            return $done;
        } catch (Throwable $e) {
            $wallet->credit($customer, $price['total'], 'reversal', $by, $channel, null, $line->id, null, 'Not done at the carrier: '.mb_substr($e->getMessage(), 0, 150));
            throw $e instanceof LineProblem ? $e : new LineProblem($e->getMessage(), 0, $e);
        }
    }

    public function topUp(Line $line, Plan $plan, string $by): string
    {
        self::notTelgoo5($line);
        return match ($line->status) {
            'suspended', 'pending_payment' => $this->restore($line, $plan, $by),
            'active', 'hotlined' => $plan->id === $line->plan_id ? $this->renew($line, $by) : $this->changePlan($line, $plan, $by),
            default => throw new LineProblem("A {$line->status} line cannot be topped up."),
        };
    }

    private function restore(Line $line, Plan $plan, string $by): string
    {
        $cp = $this->carrierPlan($plan, $line->carrier);
        $same = $plan->id === $line->plan_id;
        $first = $line->status === 'pending_payment';   // first payment after activation: the plan starts
        $codeId = $same ? ($line->home_billing_code_id ?? $cp->billing_code_id) : $cp->billing_code_id;

        // 1. Billing code back first, confirmed (decision 32). A refusal is urgent: the line stays suspended.
        $this->moveCode($line, $codeId, $by, urgent: true);

        // 2. The plan back at the carrier.
        if ($line->carrier_plan_id !== $cp->id) {
            $r = $this->step($line, 'change_plan', 'Change plan to '.$cp->code, $by,
                fn (Supplier $s) => $s->changePlan((string) $line->msisdn, $line->iccid, $cp->code, $this->lineE911($line)));
            $line->update(['carrier_plan_id' => $cp->id]);
        }

        // 3. The hotline off.
        if ($line->hotlined && ($first || $line->carrier->setting('restore_remove_hotline'))) {   // a new line's start always lifts it
            $this->step($line, 'restore', 'Remove hotline', $by, fn (Supplier $s) => $s->restore((string) $line->msisdn));
        }

        $line->update(['status' => 'active', 'hotlined' => false, 'plan_id' => $plan->id, 'home_billing_code_id' => $codeId,
            'paid_through' => $this->periodEnd($plan), 'suspended_at' => null, 'attention' => null]);
        if (isset($r)) {
            $this->wifiCalling($line, $r, $by);
        }
        $what = ($first ? 'Paid: '.$plan->name.' started' : 'Back in service on '.$plan->name).($same ? '' : ' (new plan)');
        $this->event($line, $first ? 'started' : 'restored', $what.' until '.$line->paid_through->format('M j, Y'),
            ['plan' => $plan->code, 'carrier_plan' => $cp->code, 'billing_code' => $line->billingCode?->code], $by);

        return $what.'.';
    }

    private function renew(Line $line, string $by): string
    {
        $cp = $line->carrierPlan ?? $this->carrierPlan($line->plan, $line->carrier);
        $r = $this->step($line, 'renew_plan', 'Buy plan '.$cp->code, $by, fn (Supplier $s) => $s->purchasePlan((string) $line->msisdn, $cp->code, $this->lineE911($line)));
        $from = $line->paid_through && $line->paid_through->isFuture() ? $line->paid_through : now();
        $line->update(['paid_through' => $this->periodEnd($line->plan, $from), 'attention' => null]);
        $this->wifiCalling($line, $r, $by);
        $this->event($line, 'renewed', 'Renewed until '.$line->paid_through->format('M j, Y'), ['carrier_plan' => $cp->code], $by);

        return 'Renewed until '.$line->paid_through->format('M j, Y').'.';
    }

    /** Any plan change: the new plan's default code (owner, Dec 4 2026), code first, then the plan. */
    private function changePlan(Line $line, Plan $plan, string $by): string
    {
        $cp = $this->carrierPlan($plan, $line->carrier);
        $this->moveCode($line, $cp->billing_code_id, $by, urgent: false);
        if ($line->carrier_plan_id !== $cp->id) {
            $r = $this->step($line, 'change_plan', 'Change plan to '.$cp->code, $by,
                fn (Supplier $s) => $s->changePlan((string) $line->msisdn, $line->iccid, $cp->code, $this->lineE911($line)));
        }
        $old = $line->plan->name;
        $line->update(['plan_id' => $plan->id, 'carrier_plan_id' => $cp->id, 'home_billing_code_id' => $cp->billing_code_id,
            'paid_through' => $this->periodEnd($plan), 'attention' => null]);
        if (isset($r)) {
            $this->wifiCalling($line, $r, $by);
        }
        $this->event($line, 'plan_changed', "Plan changed from {$old} to {$plan->name}", ['carrier_plan' => $cp->code, 'billing_code' => $line->billingCode?->code], $by);

        return "Plan changed to {$plan->name}.";
    }

    /** Every 15 minutes: suspend prepaid lines whose plan has expired unpaid. Returns [suspended, failed]. */
    public function suspendExpired(string $by = 'lines:suspend-expired'): array
    {
        $done = $failed = 0;
        $due = Line::with(['carrier', 'plan'])->whereIn('status', ['active', 'hotlined'])->whereNotNull('paid_through')->where('paid_through', '<', now())
            ->where('managed_by', '!=', 'telgoo5')->whereDoesntHave('customer', fn ($q) => $q->where('managed_by', 'telgoo5'))   // Telgoo5 renews its own
            ->get()->filter(fn (Line $l) => $l->plan->service_type !== 'postpaid' && $l->carrier->setting('suspend_plan') !== '');
        foreach ($due as $line) {
            try {
                // The account wallet pays the renewal when it holds the period's price (with the plan's autopay discount
                // when the account is on autopay); otherwise non-payment suspension.
                $autopay = \App\Billing\RenewalPrice::autopays($line);
                if ($line->customer && $line->customer->wallet_cents >= app(\App\Billing\RenewalPrice::class)->forLine($line, null, $autopay)['total']) {
                    try {
                        $this->topUpFromWallet($line, $line->plan, $by, 'system', $autopay);
                        $done++;

                        continue;
                    } catch (LineProblem) {
                        // carrier refused or did not answer: money given back; tried again on the next run, not suspended
                        $failed++;

                        continue;
                    }
                }
                $this->suspend($line, $by);
                $done++;
            } catch (LineProblem) {
                $failed++;
            }
        }

        return [$done, $failed];
    }

    /**
     * Daily safeguard (decision 32): a line on its carrier's suspend-plan code that is not suspended is urgent.
     * Returns the lines flagged.
     */
    public function checkSuspendCodes(): int
    {
        $flagged = 0;
        foreach (Carrier::all() as $carrier) {
            $code = $carrier->setting('suspend_plan') !== '' ? CarrierPlan::where('carrier_id', $carrier->id)
                ->where('code', $carrier->setting('suspend_plan'))->value('billing_code_id') : null;
            if ($code === null) {
                continue;
            }
            foreach (Line::where('carrier_id', $carrier->id)->where('billing_code_id', $code)->where('status', '!=', 'suspended')->get() as $line) {
                $line->update(['attention' => 'Urgent: on the suspend billing code but not suspended. Move it to its home code now.']);
                $this->event($line, 'alert', 'On the suspend billing code while not suspended', [], 'lines:check');
                Log::critical('Line on suspend billing code while not suspended', ['line' => $line->id]);
                $flagged++;
            }
        }

        return $flagged;
    }

    private function moveCode(Line $line, ?int $codeId, string $by, bool $urgent): void
    {
        if ($codeId === null || $line->billing_code_id === $codeId) {
            return;
        }
        $code = \App\Models\CarrierBillingCode::findOrFail($codeId);
        try {
            $this->step($line, 'billing_code', 'Change billing code to '.$code->code, $by,
                fn (Supplier $s) => $s->changeBillingCode((string) $line->msisdn, $code->code));
        } catch (LineProblem $e) {
            if ($urgent) {
                $line->update(['attention' => 'Urgent: billing code not moved back to '.$code->code.'; the line stays suspended. '.$e->getMessage()]);
                Log::critical('Billing code not moved back before return', ['line' => $line->id, 'code' => $code->code]);
            }
            throw $e;
        }
        $line->update(['billing_code_id' => $codeId]);
    }

    // ---- Line changes for lines the BSS runs (owner, Dec 14 2026: PWG line functions) ----

    /**
     * SIM or eSIM swap (after a CSR Manager approved the request): the number stays, the line moves to the new SIM.
     * An eSIM swap with no ICCID takes the next free eSIM of the carrier from inventory; its QR is then on the profile.
     * The new SIM is reserved first and marked used when the carrier confirms; the old one is voided in inventory.
     */
    public function swapSim(Line $line, ?string $newIccid, bool $esim, string $by, string $why): string
    {
        self::notTelgoo5($line);
        $this->inServiceOrSuspended($line);
        $carrier = $line->carrier;
        $ref = 'line-'.$line->id;
        $newIccid = preg_replace('/\D/', '', (string) $newIccid);
        $reservation = null;
        if ($newIccid === '') {
            if (! $esim) {
                throw new LineProblem('Enter the new SIM number (ICCID).');
            }
            $r = $this->inventory->reserveNextEsim($carrier->code, $ref, $by);
            if (! $r->ok) {
                throw new LineProblem($r->reason === 'pool_empty' ? "No free {$carrier->name} eSIM left in inventory." : "No eSIM could be taken from inventory ({$r->reason}): try again.");
            }
            [$newIccid, $reservation] = [$r->sim->iccid, $r->reservation];
        } else {
            if ($newIccid === $line->iccid) {
                throw new LineProblem('That is the SIM the line already has.');
            }
            if (Line::where('iccid', $newIccid)->where('id', '!=', $line->id)->whereNotIn('status', ['failed', 'deactivated'])->exists()) {
                throw new LineProblem("SIM {$newIccid} is already on another line.");
            }
            $check = $this->simCheck($carrier, $newIccid);
            $this->event($line, 'call', 'SIM check for the swap: '.$check, ['iccid' => $newIccid], $by);
            if ($this->inventory->find($newIccid) !== null) {
                $r = $this->inventory->reserve($newIccid, $ref, $by);
                if (! $r->ok) {
                    throw new LineProblem("SIM {$newIccid} is not available in inventory ({$r->reason}).");
                }
                $reservation = $r->reservation;
            }
        }

        $old = $line->iccid;
        try {
            $this->step($line, 'change_sim', 'SIM swap to …'.substr($newIccid, -6), $by,
                fn (Supplier $s) => $s->swapSim((string) $line->msisdn, $old, $newIccid));
        } catch (LineProblem $e) {
            if ($reservation) {
                $this->inventory->markCheck($reservation, 'SIM swap for '.$ref.' not done: '.mb_substr($e->getMessage(), 0, 150), $by);
            }
            throw $e;
        }
        if ($reservation) {
            $this->inventory->markUsed($reservation, $ref, $by);
        }
        \App\Models\Sim::where('iccid', $old)->where('status', \App\Inventory\SimStatus::Used)
            ->update(['status' => \App\Inventory\SimStatus::Void, 'note' => mb_substr("Swapped off {$ref}: {$why}", 0, 255)]);
        $isEsim = \App\Models\Sim::where('iccid', $newIccid)->value('type') === 'esim' || ($esim && $reservation !== null);
        $line->update(['iccid' => $newIccid, 'is_esim' => $isEsim, 'attention' => null]);
        $this->event($line, 'sim_swapped', ($isEsim ? 'eSIM' : 'SIM').' swap: now on …'.substr($newIccid, -6).' (was …'.substr($old, -6).')',
            ['old_iccid' => $old, 'new_iccid' => $newIccid, 'reason' => $why], $by);

        return ($isEsim ? 'eSIM' : 'SIM')." swap done: the line is now on {$newIccid}".($isEsim ? '; the eSIM QR is on the profile (eSIM QR).' : '.');
    }

    /** A new number for the line in the ZIP's area (the old number is given up). Returns the new number. */
    public function changeNumber(Line $line, string $zip, string $by, string $why): string
    {
        self::notTelgoo5($line);
        $this->inServiceOrSuspended($line);
        if (! preg_match('/^\d{5}$/', $zip)) {
            throw new LineProblem('Enter a 5-digit ZIP for the new number.');
        }
        $old = (string) $line->msisdn;
        $r = $this->step($line, 'change_number', 'Number change in ZIP '.$zip, $by,
            fn (Supplier $s) => $s->changeNumber($old, $line->iccid, $zip, $line->imei ?: null));
        $new = preg_replace('/\D/', '', (string) ($r->data['msisdn'] ?? ''));
        if (strlen($new) !== 10) {
            $line->update(['attention' => 'Number changed at the carrier, but the new number did not come back: check the line at the carrier and enter it.']);
            $this->event($line, 'alert', 'Number change: no new number in the answer', ['old_msisdn' => $old, 'transaction_id' => $r->transactionId], $by);
            throw new LineProblem('The carrier changed the number but did not send the new one: check the line at the carrier.');
        }
        if (Line::where('msisdn', $new)->where('id', '!=', $line->id)->exists()) {
            $line->update(['attention' => "New number {$new} is on another BSS line record: check both."]);
            throw new LineProblem("The new number {$new} is on another BSS line record: check both.");
        }
        $line->update(['msisdn' => $new, 'zip' => $zip, 'attention' => null]);
        $this->event($line, 'number_changed', 'Number changed from '.\App\Support\Fmt::phone($old).' to '.$line->number(), ['old_msisdn' => $old, 'new_msisdn' => $new, 'zip' => $zip, 'reason' => $why], $by);

        return 'New number: '.$line->number().'.';
    }

    /** A new phone on the line: the carrier's device check first (refused or unsupported stops), then the IMEI is kept. */
    public function changeDevice(Line $line, string $imei, string $by): string
    {
        self::notTelgoo5($line);
        $imei = preg_replace('/\D/', '', $imei);
        if (strlen($imei) < 14 || strlen($imei) > 16) {
            throw new LineProblem('Enter the 15-digit IMEI (dial *#06# on the phone).');
        }
        $d = $this->deviceCheck($line->carrier, $imei);
        if (($d['supported'] ?? true) === false) {
            throw new LineProblem('This phone does not work on the network'.(! empty($d['reason']) ? ': '.$d['reason'] : '').'.');
        }
        $model = trim(($d['make'] ?? '').' '.($d['model'] ?? '')) ?: null;
        $old = $line->imei;
        $line->update(['imei' => $imei, 'make_model' => $model ? mb_substr($model, 0, 100) : $line->make_model]);
        $this->event($line, 'device_changed', 'New phone'.($model ? ": {$model}" : '').' (IMEI …'.substr($imei, -4).')', ['old_imei' => $old, 'new_imei' => $imei,
            'esim' => $d['esim'] ?? null, 'wifi_calling' => $d['wifi_calling'] ?? null], $by);

        return 'New phone recorded'.($model ? ": {$model}" : '').(($d['esim'] ?? null) === true ? ' (eSIM capable)' : '').'.';
    }

    public function resetVoicemail(Line $line, string $by): string
    {
        self::notTelgoo5($line);
        $this->step($line, 'voicemail', 'Voicemail password reset', $by, fn (Supplier $s) => $s->resetVoicemail((string) $line->msisdn, $line->iccid));
        $line->update(['attention' => null]);
        $this->event($line, 'voicemail', 'Voicemail password reset', [], $by);

        return 'Voicemail password reset: the customer sets a new one when they next call voicemail.';
    }

    public function voicemailLanguage(Line $line, string $language, string $by): string
    {
        self::notTelgoo5($line);
        $language = $language === 'es' ? 'es' : 'en';
        $name = $language === 'es' ? 'Spanish' : 'English';
        $this->step($line, 'voicemail', 'Voicemail language '.$name, $by, fn (Supplier $s) => $s->voicemailLanguage((string) $line->msisdn, $line->iccid, $language));
        $line->update(['attention' => null]);
        $this->event($line, 'voicemail', 'Voicemail language set to '.$name, [], $by);

        return "Voicemail language set to {$name}.";
    }

    public const ADJUST_UNITS = ['minutes' => 'minutes', 'messages' => 'texts', 'data_mb' => 'MB of data'];

    /**
     * Adds (positive) or removes (negative) talk minutes, texts or data (MB) on the line's running plan at the carrier
     * (owner, Dec 14 2026). The BSS's own plan and expiry do not change. CSR Manager, authenticator code, reason.
     */
    public function adjustBalance(Line $line, string $unit, int $amount, string $by, string $why): string
    {
        self::notTelgoo5($line);
        if (! isset(self::ADJUST_UNITS[$unit]) || $amount === 0) {
            throw new LineProblem('Choose what to change and an amount other than 0.');
        }
        if (! in_array($line->status, ['active', 'hotlined'], true) || ! $line->msisdn) {
            throw new LineProblem('Balances can only be changed on a line in service (its plan running).');
        }
        $what = ($amount > 0 ? 'Add ' : 'Remove ').number_format(abs($amount)).' '.self::ADJUST_UNITS[$unit];
        $r = $this->step($line, 'adjust_balance', $what, $by, fn (Supplier $s) => $s->adjustBalance((string) $line->msisdn, $line->iccid, $unit, $amount));
        $line->update(['attention' => null]);
        $left = $r->data['remaining'] ?? null;
        $this->event($line, 'balance_adjusted', $what.($left !== null ? ' (about '.number_format((int) $left).' '.self::ADJUST_UNITS[$unit].' left)' : '').': '.$why,
            ['unit' => $unit, 'amount' => $amount, 'remaining' => $left, 'reason' => $why], $by);

        return $what.' done'.($left !== null ? ': about '.number_format((int) $left).' '.self::ADJUST_UNITS[$unit].' left.' : '.');
    }

    /**
     * The expiry date as PWG takes it (owner's test, Dec 14 2026): MM/DD/YYYY. 2027-01-20 was refused with "INVALID
     * EXPIRY DATE. MM/DD/YYYY FORMAT EXPECTED"; 01/20/2027 was taken.
     */
    public const EXPIRY_FORMAT = 'm/d/Y';

    /**
     * A new expiry date for the plan running at the carrier. The carrier's date is read back: when it is the date asked
     * for, the BSS's paid-through date follows it; otherwise nothing changes in the BSS and the answer says what the
     * carrier now holds (a wrong date format shows here).
     */
    public function adjustExpiry(Line $line, \Illuminate\Support\Carbon $date, string $by, string $why): string
    {
        self::notTelgoo5($line);
        if (! in_array($line->status, ['active', 'hotlined'], true) || ! $line->msisdn) {
            throw new LineProblem('The expiry can only be changed on a line in service (its plan running).');
        }
        $format = self::EXPIRY_FORMAT;
        if ($date->isPast() && ! $date->isToday()) {
            throw new LineProblem('Choose today or a later date.');
        }
        $sent = $date->format($format);
        $r = $this->step($line, 'adjust_balance', 'Expiry to '.$date->format('M j, Y').' (sent as '.$sent.')', $by,
            fn (Supplier $s) => $s->adjustExpiry((string) $line->msisdn, $date, $format));
        $validTo = $r->data['valid_to'] ?? null;
        $matches = $validTo !== null && str_starts_with((string) $validTo, $date->format('Y-m-d'));
        if ($matches) {
            $old = $line->paid_through;
            $line->update(['paid_through' => \Illuminate\Support\Carbon::parse($validTo), 'attention' => null]);
            $this->event($line, 'expiry_changed', 'Expiry changed to '.$line->paid_through->format('M j, Y').' at the carrier and in the BSS: '.$why,
                ['sent' => $sent, 'carrier_valid_to' => $validTo, 'old_paid_through' => $old?->toDateTimeString()], $by);

            return $line->carrier->name.' took the date as '.$sent.': the plan now ends '.$line->paid_through->format('M j, Y g:i a').', and the BSS follows it.';
        }
        $this->event($line, 'alert', 'Expiry sent as '.$sent.'; the carrier now shows '.($validTo ?? 'no date').': the BSS was not changed',
            ['sent' => $sent, 'carrier_valid_to' => $validTo], $by);
        throw new LineProblem($line->carrier->name.' accepted '.$sent.' but now shows the plan ending '.($validTo ?? 'with no date')
            .', not '.$date->format('M j, Y').'. The BSS was not changed: check the line at the carrier.');
    }

    /**
     * Take over from the carrier (owner, Dec 14 2026): for a line just moved from Telgoo5 to the BSS, read what the
     * carrier holds (GetServiceInfo) and set the line's carrier plan, billing code, paid-through date, hotline and
     * status from it, and the BSS plan when exactly one is linked to that carrier plan. What cannot be matched is
     * listed, not guessed. Nothing is sent to change the line at the carrier.
     */
    public function takeOverFromCarrier(Line $line, string $by): string
    {
        self::notTelgoo5($line);
        if (! $line->msisdn) {
            throw new LineProblem('The line has no number: enter it first.');
        }
        $r = $this->step($line, 'line_details', 'Line details (take over)', $by, fn (Supplier $s) => $s->lineInquiry((string) $line->msisdn));
        $d = $r->data;
        $carrier = $line->carrier;
        $set = [];
        $open = [];

        $cp = ! empty($d['plan_code']) ? CarrierPlan::where('carrier_id', $carrier->id)->where('code', $d['plan_code'])->first() : null;
        if ($cp) {
            $set['carrier_plan_id'] = $cp->id;
            $plans = Plan::where('kind', 'plan')->get()->filter(fn (Plan $p) => $p->activeMappings()->contains(fn ($m) => $m->carrier_plan_id === $cp->id));
            if (! $line->plan || ! $line->plan->activeMappings()->contains(fn ($m) => $m->carrier_plan_id === $cp->id)) {
                $plans->count() === 1 ? $set['plan_id'] = $plans->first()->id
                    : $open[] = ($plans->isEmpty() ? 'no BSS plan is linked to '.$carrier->name.' plan '.$cp->code : $plans->count().' BSS plans are linked to '.$cp->code.': choose one (Top up)');
            }
        } else {
            $open[] = empty($d['plan_code']) ? $carrier->name.' shows no running plan' : $carrier->name.' plan '.$d['plan_code'].' is not in its carrier plans (Carriers → '.$carrier->name.' → Plans)';
        }

        $bc = ! empty($d['billing_code']) ? CarrierBillingCode::where('carrier_id', $carrier->id)->where('code', $d['billing_code'])->first() : null;
        if ($bc) {
            $set['billing_code_id'] = $bc->id;
            $set['home_billing_code_id'] = $line->home_billing_code_id ?? $bc->id;
        } else {
            $open[] = empty($d['billing_code']) ? 'no billing code in '.$carrier->name.'\'s answer' : 'billing code '.$d['billing_code'].' is not in '.$carrier->name.'\'s codes';
        }

        $validTo = (string) ($d['plan_valid_to'] ?? '');
        if ($validTo !== '' && ! str_starts_with($validTo, '0000')) {
            $set['paid_through'] = \Illuminate\Support\Carbon::parse($validTo);
        } else {
            $open[] = 'no plan end date at '.$carrier->name;
        }

        $hotline = ! empty($d['hotline_number']);
        $ocs = strtoupper((string) ($d['ocs_status'] ?? ''));
        $set['hotlined'] = $hotline;
        if ($ocs === 'ACTIVE' && ! $hotline && isset($set['paid_through']) && $set['paid_through']->isFuture()) {
            $set['status'] = 'active';
            $set['suspended_at'] = null;
        } elseif ($ocs !== '' && $ocs !== 'ACTIVE') {
            $open[] = $carrier->name.'\'s billing status is '.ucfirst(strtolower($ocs)).': check the line before taking a payment';
        }
        // eSIM or physical: only the carrier's eSIM profile tells (owner, Dec 14 2026: lines from Telgoo5 are not in inventory)
        if (CarrierFunction::where('carrier_id', $carrier->id)->where('function', 'esim_profile')->value('enabled')) {
            try {
                $p = $this->suppliers->get($carrier->code)->esimProfile((string) $line->iccid);
                if ($p->ok() && ($p->data['esim'] ?? false)) {
                    $set['is_esim'] = true;
                }
            } catch (Throwable) {
                // not known: the line keeps what it has
            }
        }
        if (! empty($d['iccid']) && $d['iccid'] !== $line->iccid) {
            $open[] = 'the SIM at '.$carrier->name.' is '.$d['iccid'].', not '.$line->iccid.' (Edit line details)';
        }

        $before = array_intersect_key($line->only(array_keys($set)), $set);
        $line->update($set);
        $line->refresh();
        $missing = RunBy::missing($line);
        $line->update(['attention' => $open || $missing ? mb_substr('Taken over from '.$carrier->name.'; still to check: '.implode('; ', array_filter(array_merge($open, [$missing]))).'.', 0, 255) : null]);
        $this->event($line, 'taken_over', 'Taken over from '.$carrier->name.': '.($cp ? 'plan '.$cp->code : 'no plan').($bc ? ', code '.$bc->code : '')
            .(isset($set['paid_through']) ? ', paid through '.$set['paid_through']->format('M j, Y') : ''),
            ['before' => array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i') : $v, $before), 'open' => $open ?: null], $by);

        $done = array_filter([$cp ? 'plan '.$cp->code : null, $bc ? 'billing code '.$bc->code : null,
            isset($set['plan_id']) ? 'BSS plan '.$line->plan->name : null, isset($set['paid_through']) ? 'paid through '.$line->paid_through->format('M j, Y') : null,
            isset($set['status']) ? 'status active' : null, ! empty($set['is_esim']) ? 'eSIM' : null]);

        return 'Taken over from '.$carrier->name.': '.($done ? implode(', ', $done) : 'nothing could be set').'.'.($open ? ' Still to check: '.implode('; ', $open).'.' : '');
    }

    /** Network reset: the carrier forgets where the phone is registered; the customer restarts the phone. */
    public function networkReset(Line $line, string $by): string
    {
        self::notTelgoo5($line);
        $this->step($line, 'network_tools', 'Network reset', $by, fn (Supplier $s) => $s->cancelDeviceLocation((string) $line->msisdn, $line->iccid));
        $line->update(['attention' => null]);
        $this->event($line, 'network_reset', 'Network reset (device location cleared)', [], $by);

        return 'Network reset sent: ask the customer to turn the phone off and on.';
    }

    /** What the network holds for the line (read-only): IMEI, IMSI, SIM status and features. */
    public function queryHlr(Line $line, string $by): array
    {
        self::notTelgoo5($line);
        $r = $this->step($line, 'network_tools', 'Network lookup (HLR)', $by, fn (Supplier $s) => $s->queryHlr((string) $line->msisdn, $line->iccid));
        LiveStatus::rememberImei($line, $r->data['imei'] ?? null);

        return $r->data;
    }

    /** Cancels the line at the carrier (Disconnect). The number can come back within the plan's number retention days. */
    public function cancel(Line $line, string $by, string $why): string
    {
        self::notTelgoo5($line);
        if (! in_array($line->status, ['active', 'hotlined', 'suspended', 'pending_payment'], true)) {
            throw new LineProblem("A {$line->status} line cannot be cancelled.");
        }
        $this->step($line, 'deactivate', 'Disconnect', $by, fn (Supplier $s) => $s->deactivate((string) $line->msisdn, $line->iccid));
        $line->update(['status' => 'deactivated', 'attention' => null]);
        $days = $line->plan?->lifecycle()['number_retention_days']['value'] ?? 0;
        $this->event($line, 'deactivated', 'Line cancelled: '.$why.($days ? " (number kept {$days} days)" : ''), ['reason' => $why], $by);

        return 'Line cancelled at the carrier.'.($days ? " The number can be reconnected until ".now()->addDays($days)->format('M j, Y').'.' : '');
    }

    /** When a cancelled line was disconnected (its latest cancel event), or null. */
    public function deactivatedAt(Line $line): ?\Illuminate\Support\Carbon
    {
        $at = LineEvent::where('line_id', $line->id)->where('event', 'deactivated')->latest('id')->value('created_at');

        return $at ? \Illuminate\Support\Carbon::parse($at) : null;
    }

    /** The last day a cancelled line can be reconnected (plan's number retention days), or null when it cannot. */
    public function reconnectUntil(Line $line): ?\Illuminate\Support\Carbon
    {
        $at = $line->status === 'deactivated' ? $this->deactivatedAt($line) : null;
        $days = $line->plan?->lifecycle()['number_retention_days']['value'] ?? 0;

        return $at && $days > 0 ? $at->copy()->addDays($days) : null;
    }

    /**
     * Reconnects a cancelled line within the retention window, on $plan: the plan's price and the reactivation fee are
     * debited from the wallet first and given back if the carrier refuses.
     */
    public function reconnect(Line $line, Plan $plan, string $by, string $channel = 'staff'): string
    {
        self::notTelgoo5($line);
        $until = $this->reconnectUntil($line);
        if ($line->status !== 'deactivated') {
            throw new LineProblem("A {$line->status} line does not need a reconnect.");
        }
        if ($until === null || $until->isPast()) {
            throw new LineProblem('The number is past its retention window: it cannot be reconnected.');
        }
        $customer = $line->customer ?? throw new LineProblem('This line has no account.');
        $cp = $this->carrierPlan($plan, $line->carrier);
        $this->ready($line->carrier, 'reactivate');
        $price = app(\App\Billing\RenewalPrice::class)->forLine($line, $plan, false)['total'];
        $fee = (int) ($plan->lifecycle()['reactivation_fee_cents']['value'] ?? 0);
        $wallet = app(\App\Billing\Wallet::class);
        if ($wallet->balance($customer) < $price + $fee) {
            throw new LineProblem('The wallet has '.\App\Support\Fmt::money($wallet->balance($customer)).'; the reconnect needs '.\App\Support\Fmt::money($price + $fee)
                .($fee > 0 ? ' (plan '.\App\Support\Fmt::money($price).' + reactivation fee '.\App\Support\Fmt::money($fee).')' : '').'. Add a payment first.');
        }
        try {
            $wallet->debit($customer, $price, 'restore', $by, $channel, null, $line->id, 'Reconnect: '.$plan->code.' for '.$line->number());
        } catch (\App\Billing\InsufficientFunds $e) {
            throw new LineProblem($e->getMessage().' Add a payment first.');
        }
        if ($fee > 0) {
            try {
                $wallet->debit($customer, $fee, 'fee', $by, $channel, null, $line->id, 'Reactivation fee for '.$line->number());
            } catch (\App\Billing\InsufficientFunds $e) {
                $wallet->credit($customer, $price, 'reversal', $by, $channel, null, $line->id, null, 'Reconnect not done: fee not covered');
                throw new LineProblem($e->getMessage().' Add a payment first.');
            }
        }
        try {
            $state = ServiceZip::where('zip', $line->zip)->value('state') ?? $customer->state;
            $this->step($line, 'reactivate', 'Reconnect on plan '.$cp->code, $by, fn (Supplier $s) => $s->reconnect((string) $line->msisdn, $line->iccid,
                $cp->code, (string) $line->zip, $cp->billingCode?->code, $this->lineE911($line)));
        } catch (Throwable $e) {
            $wallet->credit($customer, $price + $fee, 'reversal', $by, $channel, null, $line->id, null, 'Reconnect not done: '.mb_substr($e->getMessage(), 0, 150));
            throw $e instanceof LineProblem ? $e : new LineProblem($e->getMessage(), 0, $e);
        }
        $line->update(['status' => 'active', 'hotlined' => false, 'plan_id' => $plan->id, 'carrier_plan_id' => $cp->id,
            'home_billing_code_id' => $cp->billing_code_id, 'billing_code_id' => $cp->billing_code_id,
            'paid_through' => $this->periodEnd($plan), 'suspended_at' => null, 'attention' => null]);
        $this->event($line, 'reconnected', 'Reconnected on '.$plan->name.' until '.$line->paid_through->format('M j, Y'),
            ['carrier_plan' => $cp->code, 'price' => $price, 'fee' => $fee], $by);

        return 'Reconnected on '.$plan->name.' until '.$line->paid_through->format('M j, Y').'.';
    }

    private function inServiceOrSuspended(Line $line): void
    {
        if (! in_array($line->status, ['active', 'hotlined', 'suspended', 'pending_payment'], true) || ! $line->msisdn) {
            throw new LineProblem("A {$line->status} line cannot be changed this way.");
        }
    }

    /** One carrier call that must succeed; otherwise the line keeps the reason and the flow stops. */
    private function step(Line $line, string $function, string $what, string $by, callable $fn): SupplierResult
    {
        $result = $this->call($line, $function, $what, $by, $fn);
        if (! $result->ok()) {
            $why = $result->unknown() ? 'no answer: check the line at the carrier, then retry' : ($result->errorMessage ?? $result->errorCode ?? 'refused');
            $line->update(['attention' => "{$what}: {$why}."]);
            throw new LineProblem("{$what}: {$why}.");
        }

        return $result;
    }

    private function call(Line $line, string $function, string $what, string $by, callable $fn): SupplierResult
    {
        $this->ready($line->carrier, $function);
        try {
            $result = $fn($this->suppliers->get($line->carrier->code));
        } catch (Throwable $e) {
            $this->event($line, 'step_failed', $what.': not sent', ['error' => mb_substr($e->getMessage(), 0, 300)], $by);
            $line->update(['attention' => "{$what}: ".mb_substr($e->getMessage(), 0, 200)]);
            throw new LineProblem("{$what}: ".$e->getMessage(), 0, $e);
        }
        $this->event($line, $result->ok() ? 'call' : 'step_failed', $what.($result->ok() ? '' : ': '.($result->unknown() ? 'no answer' : 'refused')), [
            'function' => $function, 'outcome' => $result->outcome->value, 'transaction_id' => $result->transactionId,
            'warnings' => $result->warnings ? implode(', ', array_map(fn ($w) => is_scalar($w) ? (string) $w : json_encode($w), $result->warnings)) : null,
            'error_code' => $result->errorCode, 'error' => $result->errorMessage,
        ], $by);

        return $result;
    }

    private function ready(Carrier $carrier, string $function): void
    {
        if (! $carrier->sending()) {
            throw new LineProblem("{$carrier->name} cannot take requests now ({$carrier->waitReason()}).");
        }
        if (! CarrierFunction::where('carrier_id', $carrier->id)->where('function', $function)->value('enabled')) {
            throw new LineProblem(Functions::label($function)." is switched off for {$carrier->name} (Carriers → {$carrier->name} → Functions).");
        }
    }

    private function carrierPlan(Plan $plan, Carrier $carrier): CarrierPlan
    {
        $mapping = $plan->activeMappings()->first(fn ($m) => $m->carrier_id === $carrier->id);
        if ($mapping === null || $mapping->carrierPlan === null) {
            throw new LineProblem("{$plan->name} has no {$carrier->name} plan.");
        }

        return $mapping->carrierPlan;
    }

    /**
     * The account's service address as an E911 address (as the dealer portal), when complete and Settings → Activation
     * sends it. Null otherwise.
     */
    public function e911(?Customer $customer): ?Address
    {
        if ($customer === null || ! Settings::get('activation.send_holder_to_carrier')
            || ! $customer->address1 || ! $customer->city || ! $customer->state || ! $customer->zip) {
            return null;
        }

        return new Address($customer->address1, $customer->address2, $customer->city, $customer->state, $customer->zip);
    }

    /**
     * A line's E911 address: its own when set, else the account's service address; in USPS form when USPS knows it
     * (T-Mobile Wi-Fi Calling refuses others). Unknown or USPS unavailable: as stored (staff accepted it).
     */
    public function lineE911(Line $line): ?Address
    {
        $a = $line->e911;
        $address = ($a && ($a['street1'] ?? null) && ($a['city'] ?? null) && ($a['state'] ?? null) && ($a['zip'] ?? null))
            ? new Address($a['street1'], $a['street2'] ?? null, $a['city'], $a['state'], $a['zip'])
            : $this->e911($line->customer);

        return $address === null ? null : self::uspsForm($address);
    }

    public static function uspsForm(Address $a): Address
    {
        $r = \App\Addresses\Usps::check(['address1' => $a->street1, 'address2' => $a->street2, 'city' => $a->city, 'state' => $a->state, 'zip' => $a->zip]);
        if ($r['status'] !== 'ok') {
            return $a;
        }
        $u = $r['address'];

        return new Address($u['address1'], $u['address2'] !== '' ? $u['address2'] : null, $u['city'], $u['state'], $u['zip']);
    }

    /**
     * After a carrier call that adds a plan (with the E911 address): when the carrier says Wi-Fi Calling was not added
     * (PWG warning "Failed To Add WFC..."), add it (AddWFC); otherwise it is on when the carrier plan has it. Never stops
     * the flow: a problem is noted on the line.
     */
    private function wifiCalling(Line $line, SupplierResult $result, string $by): void
    {
        $failed = collect($result->warnings)->first(fn ($w) => is_string($w) && stripos($w, 'WFC') !== false);
        if ($failed === null) {
            if (($line->fresh()->carrierPlan?->raw['values']['wifi_calling'] ?? false) && $this->lineE911($line)) {
                $this->rememberE911($line, $this->lineE911($line), 'on');
            }

            return;
        }
        try {
            $this->addWifiCalling($line, $by);
        } catch (LineProblem $e) {
            $line->update(['wifi_calling' => 'off', 'attention' => 'Wi-Fi Calling not added: '.$e->getMessage()]);
        }
    }

    /** Add Wi-Fi Calling, with $address (or the line's E911 address) as the E911 address. */
    public function addWifiCalling(Line $line, string $by, ?Address $address = null): void
    {
        self::notTelgoo5($line);
        $address ??= $this->lineE911($line);
        if ($address === null) {
            throw new LineProblem('no complete E911 address (street, city, state, ZIP) on the line or the account.');
        }
        $this->step($line, 'e911', 'Add Wi-Fi Calling (E911: '.self::addressText($address).')', $by,
            fn (Supplier $s) => $s->addWifiCalling((string) $line->msisdn, $line->iccid, $address));
        $this->rememberE911($line, $address, 'on');
        $this->event($line, 'wifi_calling', 'Wi-Fi Calling on', ['e911' => self::addressText($address)], $by);
    }

    /** A new E911 address for the line's Wi-Fi Calling (e.g. the customer moved). */
    public function updateE911(Line $line, string $by, Address $address): void
    {
        $this->step($line, 'e911', 'Update E911 address to '.self::addressText($address), $by,
            fn (Supplier $s) => $s->updateE911((string) $line->msisdn, $address, $line->iccid));
        $this->rememberE911($line, $address, $line->wifi_calling);
        $this->event($line, 'e911_updated', 'E911 address updated', ['e911' => self::addressText($address)], $by);
    }

    public function removeWifiCalling(Line $line, string $by): void
    {
        self::notTelgoo5($line);
        $this->step($line, 'e911', 'Remove Wi-Fi Calling', $by, fn (Supplier $s) => $s->removeWifiCalling((string) $line->msisdn, $line->iccid));
        $line->update(['wifi_calling' => 'off']);
        $this->event($line, 'wifi_calling', 'Wi-Fi Calling off', [], $by);
    }

    /** Reads the line's features at the carrier (line details) and notes whether Wi-Fi Calling is on. */
    public function checkWifiCalling(Line $line, string $by): string
    {
        self::notTelgoo5($line);
        $r = $this->step($line, 'line_details', 'Line details (features)', $by, fn (Supplier $s) => $s->lineInquiry((string) $line->msisdn));
        $features = array_values(array_filter((array) ($r->data['features'] ?? []), 'is_string'));
        $on = collect($features)->contains(fn ($f) => preg_match('/WFC|WIFI/i', $f) === 1);
        $line->update(['wifi_calling' => $on ? 'on' : 'off']);
        $this->event($line, 'wifi_calling', 'Checked at the carrier: Wi-Fi Calling '.($on ? 'on' : 'off'),
            ['features' => implode(', ', $features) ?: 'none', 'status' => $r->data['status'] ?? null], $by);

        return 'Wi-Fi Calling is '.($on ? 'on' : 'off').' at '.$line->carrier->name.'. Features: '.(implode(', ', $features) ?: 'none').'.';
    }

    private function rememberE911(Line $line, Address $a, ?string $wifiCalling): void
    {
        $line->update(['wifi_calling' => $wifiCalling, 'e911' => ['street1' => $a->street1, 'street2' => $a->street2, 'city' => $a->city,
            'state' => $a->state, 'zip' => $a->zip]]);
    }

    private static function addressText(Address $a): string
    {
        return implode(', ', array_filter([$a->street1, $a->street2, $a->city, $a->state.' '.$a->zip]));
    }

    /** The carrier's plan for new lines waiting for payment (PWG 999), or null to activate on the plan directly. */
    private function activationPlan(Carrier $carrier): ?CarrierPlan
    {
        $code = (string) $carrier->setting('activation_plan');
        if ($code === '') {
            return null;
        }

        return CarrierPlan::where('carrier_id', $carrier->id)->where('code', $code)->first()
            ?? throw new LineProblem("{$carrier->name}'s activation plan {$code} is not in its carrier plans (Carriers → {$carrier->name} → Plans).");
    }

    private function suspendPlan(Carrier $carrier): CarrierPlan
    {
        $code = (string) $carrier->setting('suspend_plan');
        if ($code === '') {
            throw new LineProblem("{$carrier->name} has no suspend plan (Carriers → {$carrier->name} → Settings).");
        }

        return CarrierPlan::where('carrier_id', $carrier->id)->where('code', $code)->first()
            ?? throw new LineProblem("{$carrier->name}'s suspend plan {$code} is not in its carrier plans.");
    }

    private function periodEnd(Plan $plan, ?\DateTimeInterface $from = null): \Illuminate\Support\Carbon
    {
        $from = \Illuminate\Support\Carbon::instance($from ?? now());

        return $plan->cycle_type === 'month' ? $from->copy()->addMonthNoOverflow() : $from->copy()->addDays(max(1, (int) $plan->cycle_days));
    }

    private function event(Line $line, string $event, string $summary, array $detail, string $by): void
    {
        LineEvent::create(['line_id' => $line->id, 'event' => $event, 'summary' => mb_substr($summary, 0, 255),
            'detail' => array_filter($detail, fn ($v) => $v !== null), 'by' => mb_substr($by, 0, 150)]);
    }

    /** A line still run by Telgoo5 is changed only through Telgoo5 (docs/telgoo5-bridge.md): never directly at the carrier. */
    private static function notTelgoo5(Line $line): void
    {
        if ($line->byTelgoo5()) {
            throw new LineProblem('This line is still run by Telgoo5: change it through Telgoo5 (or switch it over to the BSS first).');
        }
    }
}
