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
 * code in BSS inventory (LPA:1$<SM-DP+ address>$<matching ID>, encrypted), or, for an eSIM not from BSS inventory (e.g.
 * a line moved from Telgoo5, owner Dec 14 2026), asked from the carrier at that moment (PWG GetESIMProfile; not stored).
 * Every look is logged with who and why, like SIM codes.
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
        $source = 'inventory';
        if ($code === '') {
            $code = (string) ($this->fromCarrier($line) ?? '');
            $source = 'carrier';
        }
        if ($code === '') {
            throw new InvalidArgumentException('No eSIM activation code for this SIM (not in BSS inventory, and the carrier has no eSIM profile for it).');
        }
        SensitiveAccess::create(['subject_type' => 'sim', 'subject_ref' => '…'.substr((string) $line->iccid, -4), 'what' => 'esim_qr',
            'by' => mb_substr($by, 0, 100), 'reason' => mb_substr($reason, 0, 255), 'source' => $source]);
        $parts = explode('$', $code);

        return ['iccid' => (string) $line->iccid, 'code' => $code, 'smdp' => $parts[1] ?? null, 'matching_id' => $parts[2] ?? null,
            'svg' => (new Writer(new ImageRenderer(new RendererStyle(260, 2), new SvgImageBackEnd)))->writeString($code)];
    }

    /** The activation code from the carrier (lines the BSS runs, eSIM profile switched on), or null. */
    private function fromCarrier(Line $line): ?string
    {
        $carrier = $line->carrier;
        if ($carrier === null || $line->byTelgoo5() || ! $carrier->sending()
            || ! \App\Models\CarrierFunction::where('carrier_id', $carrier->id)->where('function', 'esim_profile')->value('enabled')) {
            return null;
        }
        try {
            $r = app(\App\Suppliers\Suppliers::class)->get($carrier->code)->esimProfile((string) $line->iccid);
        } catch (\Throwable) {
            return null;
        }

        return $r->ok() ? ($r->data['activation_code'] ?? null) : null;
    }
}
