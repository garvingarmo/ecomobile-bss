<?php

namespace App\Http\Controllers\Api\V1;

use App\Inventory\SimInventory;
use Illuminate\Http\JsonResponse;

/**
 * SIM look-up for SIM validation: is it ours, which network, physical or eSIM, can it be used, and who activates it
 * ("handled_by": bss or current). The portal never shows "supplier" or "handled_by" to dealers.
 */
class SimController
{
    public function show(string $iccid, SimInventory $inventory): JsonResponse
    {
        $result = $inventory->lookup($iccid);

        return response()->json($result, $result['found'] ? 200 : ($result['reason'] === 'invalid' ? 422 : 404));
    }
}
