<?php

namespace App\Inventory;

use App\Models\Line;
use App\Models\SensitiveAccess;
use App\Models\Sim;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use InvalidArgumentException;

/**
 * The eSIM QR for a line (dealer portal's QR pop-up, docs/portal-activation-spec.md step 4): from the eSIM's activation
 * code in BSS inventory (LPA:1$<SM-DP+ address>$<matching ID>, encrypted). Every look is logged with who and why, like
 * SIM codes.
 */
final class EsimQr
{
    public static function isEsim(Line $line): bool
    {
        return Sim::where('iccid', $line->iccid)->where('type', 'esim')->exists();
    }

    /** @return array{iccid: string, code: string, smdp: ?string, matching_id: ?string, svg: string} */
    public function forLine(Line $line, string $by, string $reason): array
    {
        if (mb_strlen(trim($reason)) < 5) {
            throw new InvalidArgumentException('Say why the eSIM QR is needed (at least a few words).');
        }
        $sim = Sim::where('iccid', $line->iccid)->where('type', 'esim')->first();
        $code = trim((string) $sim?->activation_code);
        if ($sim === null || $code === '') {
            throw new InvalidArgumentException('No eSIM activation code in BSS inventory for this SIM.');
        }
        SensitiveAccess::create(['subject_type' => 'sim', 'subject_ref' => '…'.substr($sim->iccid, -4), 'what' => 'esim_qr',
            'by' => mb_substr($by, 0, 100), 'reason' => mb_substr($reason, 0, 255), 'source' => 'inventory']);
        $parts = explode('$', $code);

        return ['iccid' => $sim->iccid, 'code' => $code, 'smdp' => $parts[1] ?? null, 'matching_id' => $parts[2] ?? null,
            'svg' => (new Writer(new ImageRenderer(new RendererStyle(260, 2), new SvgImageBackEnd)))->writeString($code)];
    }
}
