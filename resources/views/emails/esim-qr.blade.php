<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light dark"><title>Your EcoMobile eSIM</title></head>
<body style="margin:0;padding:0;background:#f3f5f9;font-family:Arial,Helvetica,sans-serif;color:#1d2433">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f5f9"><tr><td align="center" style="padding:24px 12px">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:12px;overflow:hidden">
        <tr><td style="background:#0b1424;padding:22px 28px;color:#ffffff;font-size:22px;font-weight:bold">Eco<span style="color:#00b2e3">Mobile</span></td></tr>
        <tr><td style="padding:28px">
            <h1 style="margin:0 0 12px;font-size:20px;color:#0f1a2b">Your eSIM is ready</h1>
            <p style="margin:0 0 16px;line-height:1.5">Hi {{ $name }}, here is the eSIM for your EcoMobile line{{ $number ? ' '.$number : '' }}. Install it over Wi-Fi. Each eSIM can be installed once, so do not delete it from your phone.</p>
            @if ($png)
                <p style="text-align:center;margin:0 0 16px"><img src="{{ $message->embedData($png, 'esim-qr.png', 'image/png') }}" width="240" height="240" alt="eSIM QR code" style="display:inline-block;border:1px solid #dfe4ec;border-radius:8px;background:#fff"></p>
            @endif
            <p style="margin:0 0 6px;font-weight:bold">iPhone</p>
            <p style="margin:0 0 14px;line-height:1.5">Settings → Cellular → Add eSIM → Use QR Code, then scan the code.</p>
            <p style="margin:0 0 6px;font-weight:bold">Android</p>
            <p style="margin:0 0 14px;line-height:1.5">Settings → Network &amp; internet (Connections) → SIMs → Add eSIM, then scan the code.</p>
            <p style="margin:0 0 6px;font-weight:bold">To enter it by hand</p>
            <table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;background:#f6f8fb;border-radius:8px"><tr><td style="padding:12px 14px;font-size:14px;line-height:1.6;word-break:break-all">
                @if ($smdp)SM-DP+ address: <b>{{ $smdp }}</b><br>@endif
                Activation code: <b>{{ $matching ?? $code }}</b>
            </td></tr></table>
            <p style="margin:18px 0 0;font-size:13px;color:#6b7489;line-height:1.5">Keep this email private: anyone with this code could install your eSIM. If you did not ask for it, contact EcoMobile.</p>
        </td></tr>
    </table>
</td></tr></table>
</body>
</html>
