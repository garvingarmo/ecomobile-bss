<?php

namespace App\Inventory;

use App\Models\Sim;
use App\Models\SimEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * SIM and eSIM inventory: look-up and routing by ICCID, and every status change.
 *
 * Status changes are made by a conditional UPDATE ("... WHERE id = ? AND status = ?"), so two orders can never take the
 * same SIM, whatever database or number of servers: only one UPDATE can match. Each change is logged in sim_events.
 *
 *   in_stock ─reserve─► reserved ─markUsed─► used
 *                          │ └─markCheck─► check ─restock─► in_stock
 *                          └─release─► in_stock
 *   in_stock / check ─void─► void
 */
class SimInventory
{
    private const ESIM_ATTEMPTS = 5;

    public function find(string $iccid): ?Sim
    {
        $forms = Iccid::candidates($iccid);

        return $forms === [] ? null : Sim::whereIn('iccid', $forms)->first();
    }

    /**
     * What the portal needs to route a SIM. Neutral words; `supplier` is an internal code, never shown to dealers.
     *
     * @return array<string, mixed>
     */
    public function lookup(string $iccid): array
    {
        if (Iccid::clean($iccid) === null) {
            return ['found' => false, 'reason' => 'invalid'];
        }

        $sim = $this->find($iccid);
        if ($sim === null) {
            return ['found' => false, 'reason' => 'not_found'];
        }

        return [
            'found' => true,
            'iccid' => $sim->iccid,
            'network' => $sim->network,
            'type' => $sim->type,
            'status' => $sim->status->value,
            'usable' => $sim->status === SimStatus::InStock,
            'supplier' => $sim->supplier,
            // Neutral words (security standard, section 4): "bss" or "current" (today's activation system), never its name.
            'handled_by' => config("suppliers.{$sim->supplier}.handled_by", 'bss') === 'bss' ? 'bss' : 'current',
        ];
    }

    /** Hold a physical SIM (or a given eSIM) for an order. */
    public function reserve(string $iccid, string $orderRef, string $actor): ReserveResult
    {
        $sim = $this->find($iccid);
        if ($sim === null) {
            return ReserveResult::refused('not_found');
        }
        if ($sim->status !== SimStatus::InStock) {
            return ReserveResult::refused('not_available', $sim->status);
        }

        return $this->tryReserve($sim->id, $orderRef, $actor) ?? ReserveResult::refused('not_available', SimStatus::Reserved);
    }

    /** Take the next free eSIM of an aggregator for an order. Refused with "pool_empty" when none is left. */
    public function reserveNextEsim(string $supplier, string $orderRef, string $actor): ReserveResult
    {
        for ($attempt = 0; $attempt < self::ESIM_ATTEMPTS; $attempt++) {
            // A few candidates, one picked at random, so simultaneous orders rarely race for the same row.
            $ids = Sim::where('supplier', $supplier)->where('type', 'esim')->where('status', SimStatus::InStock)
                ->orderBy('id')->limit(10)->pluck('id');

            if ($ids->isEmpty()) {
                return ReserveResult::refused('pool_empty');
            }

            $won = $this->tryReserve($ids->random(), $orderRef, $actor);
            if ($won !== null) {
                return $won;
            }
        }

        return ReserveResult::refused('busy');
    }

    /** The order finished: the SIM is now on a line. */
    public function markUsed(string $reservation, string $usedBy, string $actor): bool
    {
        return $this->moveReserved($reservation, SimStatus::Used, $actor, null, [
            'used_by' => $usedBy, 'used_at' => now(),
        ]);
    }

    /** The order was given up and the SIM is fine: back to stock. */
    public function release(string $reservation, string $reason, string $actor): bool
    {
        return $this->moveReserved($reservation, SimStatus::InStock, $actor, $reason, [
            'reservation' => null, 'reserved_for' => null, 'reserved_at' => null,
        ]);
    }

    /** The aggregator refused this SIM, or the outcome is unclear: never hand it out again until staff check it. */
    public function markCheck(string $reservation, string $reason, string $actor): bool
    {
        return $this->moveReserved($reservation, SimStatus::Check, $actor, $reason, [
            'note' => mb_substr($reason, 0, 255),
        ]);
    }

    /** Staff: a checked SIM is fine after all. */
    public function restock(string $iccid, string $reason, string $actor): bool
    {
        return $this->staffMove($iccid, [SimStatus::Check], SimStatus::InStock, $reason, $actor);
    }

    /** Staff: damaged, lost or returned. */
    public function void(string $iccid, string $reason, string $actor): bool
    {
        return $this->staffMove($iccid, [SimStatus::InStock, SimStatus::Check], SimStatus::Void, $reason, $actor);
    }

    private function tryReserve(int $id, string $orderRef, string $actor): ?ReserveResult
    {
        $token = (string) Str::uuid();

        return DB::transaction(function () use ($id, $orderRef, $actor, $token) {
            $won = Sim::whereKey($id)->where('status', SimStatus::InStock)->update([
                'status' => SimStatus::Reserved, 'reservation' => $token,
                'reserved_for' => $orderRef, 'reserved_at' => now(), 'updated_at' => now(),
            ]);
            if ($won !== 1) {
                return null;
            }

            $this->log($id, SimStatus::InStock, SimStatus::Reserved, null, $orderRef, $actor);

            return ReserveResult::reserved(Sim::findOrFail($id), $token);
        });
    }

    /** @param  array<string, mixed>  $extra */
    private function moveReserved(string $reservation, SimStatus $to, string $actor, ?string $reason, array $extra): bool
    {
        return DB::transaction(function () use ($reservation, $to, $actor, $reason, $extra) {
            $sim = Sim::where('reservation', $reservation)->where('status', SimStatus::Reserved)->first();
            if ($sim === null) {
                return false;
            }

            $moved = Sim::whereKey($sim->id)->where('reservation', $reservation)->where('status', SimStatus::Reserved)
                ->update(['status' => $to, 'updated_at' => now()] + $extra);
            if ($moved !== 1) {
                return false;
            }

            $this->log($sim->id, SimStatus::Reserved, $to, $reason, $sim->reserved_for, $actor);

            return true;
        });
    }

    /** @param  list<SimStatus>  $from */
    private function staffMove(string $iccid, array $from, SimStatus $to, string $reason, string $actor): bool
    {
        $sim = $this->find($iccid);
        if ($sim === null || ! in_array($sim->status, $from, true)) {
            return false;
        }

        return DB::transaction(function () use ($sim, $to, $reason, $actor) {
            $moved = Sim::whereKey($sim->id)->where('status', $sim->status)
                ->update(['status' => $to, 'note' => mb_substr($reason, 0, 255), 'updated_at' => now()]);
            if ($moved !== 1) {
                return false;
            }

            $this->log($sim->id, $sim->status, $to, $reason, null, $actor);

            return true;
        });
    }

    private function log(int $simId, ?SimStatus $from, SimStatus $to, ?string $reason, ?string $ref, string $actor): void
    {
        SimEvent::create([
            'sim_id' => $simId,
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null,
            'reference' => $ref,
            'actor' => $actor,
        ]);
    }
}
