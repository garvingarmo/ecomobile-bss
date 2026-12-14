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
            $code = $this->fromCarrier($line);   // throws with the reason when the carrier cannot give it
            $source = 'carrier';
        }
        SensitiveAccess::create(['subject_type' => 'sim', 'subject_ref' => '…'.substr((string) $line->iccid, -4), 'what' => 'esim_qr',
            'by' => mb_substr($by, 0, 100), 'reason' => mb_substr($reason, 0, 255), 'source' => $source]);
        $parts = explode('$', $code);

        return ['iccid' => (string) $line->iccid, 'code' => $code, 'smdp' => $parts[1] ?? null, 'matching_id' => $parts[2] ?? null,
            'svg' => (new Writer(new ImageRenderer(new RendererStyle(260, 2), new SvgImageBackEnd)))->writeString($code)];
    }

    /** The activation code from the carrier; otherwise an error that says why (owner, Dec 14 2026: say the real reason). */
    private function fromCarrier(Line $line): string
    {
        $carrier = $line->carrier;
        $none = 'This SIM is not in BSS inventory, so its eSIM code comes from the carrier, but ';
        if ($carrier === null) {
            throw new InvalidArgumentException($none.'the line has no carrier.');
        }
        if ($line->byTelgoo5()) {
            throw new InvalidArgumentException($none.'the line is still run by Telgoo5 (move it to the BSS first: Edit line details → Run by).');
        }
        if (! $carrier->sending()) {
            throw new InvalidArgumentException($none.$carrier->name.' cannot take requests now ('.$carrier->waitReason().').');
        }
        if (! \App\Models\CarrierFunction::where('carrier_id', $carrier->id)->where('function', 'esim_profile')->value('enabled')) {
            throw new InvalidArgumentException($none.'"eSIM profile / QR" is switched off for '.$carrier->name.' (Carriers → '.$carrier->name.' → Functions).');
        }
        try {
            $r = app(\App\Suppliers\Suppliers::class)->get($carrier->code)->esimProfile((string) $line->iccid);
        } catch (\Throwable $e) {
            throw new InvalidArgumentException($none.'the request to '.$carrier->name.' failed: '.mb_substr($e->getMessage(), 0, 160));
        }
        if ($r->unknown()) {
            throw new InvalidArgumentException($none.$carrier->name.' did not answer: try again in a moment.');
        }
        if (! $r->ok() && ($r->errorCode === '8011' || str_contains(strtolower((string) $r->errorMessage), 'already completed'))) {
            // PWG 8011 (owner's line, Dec 14 2026): the eSIM is already installed on a phone, so its QR is not given again
            throw new InvalidArgumentException('This eSIM is already installed on a phone ('.$carrier->name.': "'.rtrim((string) $r->errorMessage, '.').'"), so its QR cannot be shown again. '
                .'For a new phone or a reinstall, use an eSIM swap (SIM / eSIM swap: New eSIM).');
        }
        if (! $r->ok()) {
            throw new InvalidArgumentException($none.$carrier->name.' refused: '.rtrim((string) ($r->errorMessage ?? $r->errorCode ?? 'no reason given'), '.')
                .($r->errorCode ? ' ('.$r->errorCode.')' : '').'. A physical SIM has no eSIM profile.');
        }
        $code = (string) ($r->data['activation_code'] ?? '');
        if ($code === '') {
            throw new InvalidArgumentException($none.$carrier->name.' answered without an activation code'.(! empty($r->data['state']) ? ' (profile state '.$r->data['state'].')' : '').'.');
        }

        return $code;
    }
}
