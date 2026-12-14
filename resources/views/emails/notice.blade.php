<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light dark"><title>{{ $heading }}</title></head>
<body style="margin:0;padding:0;background:#f3f5f9;font-family:Arial,Helvetica,sans-serif;color:#1d2433">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f5f9"><tr><td align="center" style="padding:24px 12px">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:12px;overflow:hidden">
        <tr><td style="background:#0b1424;padding:22px 28px;color:#ffffff;font-size:22px;font-weight:bold">Eco<span style="color:#00b2e3">Mobile</span></td></tr>
        <tr><td style="padding:28px">
            <h1 style="margin:0 0 12px;font-size:20px;color:#0f1a2b">{{ $heading }}</h1>
            @if ($name)<p style="margin:0 0 14px;line-height:1.5">Hi {{ $name }},</p>@endif
            @foreach ($paragraphs as $p)<p style="margin:0 0 14px;line-height:1.5">{{ $p }}</p>@endforeach
            @if ($facts)
                <table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;background:#f6f8fb;border-radius:8px;margin:4px 0 14px">
                    @foreach ($facts as $label => $value)
                        <tr><td style="padding:9px 14px;font-size:14px;color:#6b7489;border-bottom:1px solid #e8ecf2">{{ $label }}</td><td style="padding:9px 14px;font-size:14px;text-align:right;font-weight:bold;border-bottom:1px solid #e8ecf2">{{ $value }}</td></tr>
                    @endforeach
                </table>
            @endif
            <p style="margin:18px 0 0;font-size:13px;color:#6b7489;line-height:1.5">Questions? Contact EcoMobile customer care. You get this message because it is about your EcoMobile account.</p>
        </td></tr>
    </table>
</td></tr></table>
</body>
</html>
