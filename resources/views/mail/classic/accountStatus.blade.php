@php($accent = ['warn' => '#b7791f', 'ok' => '#2f855a'][$tone ?? ''] ?? '#415A94')
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }}</title>
</head>
<body style="font-family: 'Helvetica Neue',Helvetica,Arial,sans-serif; font-size: 14px; line-height: 1.6em; background-color: #f6f6f6; margin: 0; padding: 20px;" bgcolor="#f6f6f6">
    <table width="100%" cellpadding="0" cellspacing="0" style="max-width: 600px; margin: 0 auto; background-color: #fff; border: 1px solid #e9e9e9; border-radius: 3px;">
        <tr>
            <td align="center" style="font-size: 22px; font-weight: bold; color: #fff; background-color: {{ $accent }}; padding: 20px; border-radius: 3px 3px 0 0;">{{ $title }}</td>
        </tr>
        <tr>
            <td style="padding: 24px 28px; color: #4a4a4a; font-size: 15px;">
                <p style="margin: 0 0 12px; font-size: 22px; color: #111;">Dear Customer</p>
                <p style="margin: 0 0 12px;">{{ $intro }}</p>
                @if($rows)
                <table border="0" cellspacing="0" cellpadding="0" style="margin: 0 0 14px; font-size: 14px; line-height: 1.8;">
                    @foreach($rows as $label => $value)
                    <tr>
                        <td style="color: #757575; padding-right: 18px; white-space: nowrap; vertical-align: top;">{{ $label }}</td>
                        <td style="word-break: break-all;">{{ $value }}</td>
                    </tr>
                    @endforeach
                </table>
                @endif
                @if($quote)
                <div style="margin: 0 0 16px; padding: 12px 14px; background: #f7f7f7; border-left: 3px solid {{ $accent }};">{!! nl2br(e($quote)) !!}</div>
                @endif
                @foreach($paragraphs as $text)
                <p style="margin: 0 0 12px;">{{ $text }}</p>
                @endforeach
                <p style="margin: 8px 0 20px; font-size: 12px; color: #757575;">(本邮件由系统自动发出，请勿直接回复)</p>
                @if($action_label)
                <p style="margin: 0; text-align: center;">
                    <a href="{{ $action_url }}" style="color: #fff; text-decoration: none; font-weight: bold; display: inline-block; border-radius: 5px; background-color: {{ $accent }}; padding: 8px 20px;">{{ $action_label }}</a>
                </p>
                @endif
            </td>
        </tr>
    </table>
    <p style="text-align: center; font-size: 12px; color: #999; margin: 20px 0 0;">&copy; {{$name}}. All Rights Reserved.</p>
</body>
</html>
