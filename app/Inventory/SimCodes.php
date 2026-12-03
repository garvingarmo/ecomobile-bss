<?php

namespace App\Inventory;

use App\Models\SensitiveAccess;
use App\Models\Sim;
use App\Suppliers\Suppliers;
use InvalidArgumentException;

/**
 * Gives EcoMobile's team a SIM's codes (PIN1 / PUK1 / PIN2 / PUK2) when needed, for any carrier (owner, Dec 3 2026).
 *
 * From inventory first (stored encrypted at import); when the PUKs are missing there and the aggregator returns them,
 * asked live and saved on the SIM. Every read is recorded in sensitive_access_log (who, why, from where).
 */
class SimCodes
{
    public function __construct(private readonly SimInventory $inventory, private readonly Suppliers $suppliers) {}

    /**
     * @return array{found: bool, source?: string, iccid?: string, codes?: array<string, ?string>, message?: string}
     */
    public function get(string $iccid, string $by, string $reason): array
    {
        if (trim($by) === '' || mb_strlen(trim($reason)) < 5) {
            throw new InvalidArgumentException('Say who is asking and why (at least a few words).');
        }

        $sim = $this->inventory->find($iccid);
        $source = 'inventory';

        if ($sim === null || ($sim->puk1 === null && $sim->puk2 === null)) {
            $supplierCode = $sim?->supplier ?? null;
            if ($supplierCode === null || config("suppliers.{$supplierCode}.driver") !== 'live') {
                return ['found' => false, 'message' => $sim === null
                    ? 'This SIM is not in inventory; name the aggregator with --supplier to ask it live.'
                    : 'No codes in inventory, and this aggregator is not connected live.'];
            }

            $live = $this->suppliers->get($supplierCode)->querySim($sim->iccid);
            if (! $live->ok() || ($live->get('puk1') === null && $live->get('puk2') === null)) {
                return ['found' => false, 'message' => 'The aggregator did not return codes for this SIM'
                    .($live->errorCode ? " ({$live->errorCode}: {$live->errorMessage})" : '').'.'];
            }

            $sim->forceFill(['puk1' => $live->get('puk1'), 'puk2' => $live->get('puk2')])->save();
            $source = 'live';
        }

        SensitiveAccess::create([
            'subject_type' => 'sim', 'subject_ref' => '…'.substr($sim->iccid, -4), 'what' => 'sim_codes',
            'by' => mb_substr($by, 0, 100), 'reason' => mb_substr($reason, 0, 255), 'source' => $source,
        ]);

        return [
            'found' => true,
            'source' => $source,
            'iccid' => $sim->iccid,
            'codes' => ['pin1' => $sim->pin1, 'puk1' => $sim->puk1, 'pin2' => $sim->pin2, 'puk2' => $sim->puk2],
        ];
    }

    /** Ask an aggregator live for a SIM that is not in inventory (nothing is saved; the read is still recorded). */
    public function live(string $supplier, string $iccid, string $by, string $reason): array
    {
        if (trim($by) === '' || mb_strlen(trim($reason)) < 5) {
            throw new InvalidArgumentException('Say who is asking and why (at least a few words).');
        }

        $result = $this->suppliers->get($supplier)->querySim($iccid);
        if (! $result->ok()) {
            return ['found' => false, 'message' => "The aggregator refused: {$result->errorCode} {$result->errorMessage}"];
        }

        SensitiveAccess::create([
            'subject_type' => 'sim', 'subject_ref' => '…'.substr(preg_replace('/\D/', '', $iccid), -4), 'what' => 'sim_codes',
            'by' => mb_substr($by, 0, 100), 'reason' => mb_substr($reason, 0, 255), 'source' => 'live',
        ]);

        return ['found' => true, 'source' => 'live', 'iccid' => $result->get('iccid'),
            'codes' => ['pin1' => null, 'puk1' => $result->get('puk1'), 'pin2' => null, 'puk2' => $result->get('puk2')]];
    }
}
