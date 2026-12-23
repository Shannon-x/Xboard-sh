<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <!--[if !mso]><!-->
    <link href="https://fonts.googleapis.com/css2?family=Noto+Sans+SC:wght@400;500&family=Noto+Serif+SC:wght@400;600;700&display=swap" rel="stylesheet" />
    <!--<![endif]-->
    <title>{{ $title }} - {{ $name ?? 'XBoard' }}</title>
</head>
<body style="margin:0;padding:0;background-color:#f5f3ef;font-family:'Noto Sans SC','PingFang SC','Hiragino Sans GB','Microsoft YaHei',sans-serif;-webkit-font-smoothing:antialiased;">
    <table width="100%" border="0" cellspacing="0" cellpadding="0" style="background-color:#f5f3ef;">
        <tr>
            <td align="center" style="padding:56px 16px;">
                <table width="560" border="0" cellspacing="0" cellpadding="0" style="width:100%;max-width:560px;background-color:#f8f7f3;border:1px solid #e5e0d8;border-radius:6px;">
                    <tr>
                        <td style="padding:40px 44px 0 44px;">
                            <div style="font-family:'Noto Serif SC',Georgia,'Songti SC',serif;font-size:18px;font-weight:600;color:#716a65;letter-spacing:1.5px;">{{ $name ?? 'XBoard' }}</div>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:32px 44px 0 44px;">
                            <div style="font-family:'Noto Serif SC',Georgia,'Songti SC',serif;font-size:26px;font-weight:700;color:#2a2520;line-height:1.4;letter-spacing:0.5px;">{{ $title }}</div>
                            <div style="margin-top:12px;font-size:15px;color:#2a2520;line-height:1.8;">{{ $intro }}</div>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:24px 44px 0 44px;">
                            <div style="border-top:1px solid #e5e0d8;"></div>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:20px 44px 0 44px;">
                            @if($rows)
                            <table width="100%" border="0" cellspacing="0" cellpadding="0" style="font-size:14px;line-height:1.7;margin-bottom:16px;">
                                @foreach($rows as $label => $value)
                                <tr>
                                    <td style="padding:4px 0;color:#a09890;width:84px;vertical-align:top;">{{ $label }}</td>
                                    <td style="padding:4px 0;color:#2a2520;word-break:break-all;">{{ $value }}</td>
                                </tr>
                                @endforeach
                            </table>
                            @endif
                            @if($quote)
                            <div style="padding:14px 16px;background-color:#fbf3ea;border-left:3px solid {{ ($tone ?? '') === 'ok' ? '#6b7d4f' : '#c94f2e' }};font-size:15px;color:#2a2520;line-height:1.8;">{!! nl2br(e($quote)) !!}</div>
                            @endif
                            @foreach($paragraphs as $text)
                            <div style="margin-top:16px;font-size:14px;color:#4a443e;line-height:1.8;">{{ $text }}</div>
                            @endforeach
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:32px 44px 44px 44px;">
                            @if($action_label)
                            <table border="0" cellspacing="0" cellpadding="0">
                                <tr>
                                    <td style="border-radius:4px;background-color:#c94f2e;">
                                        <a href="{{ $action_url }}" target="_blank" style="font-family:'Noto Sans SC',sans-serif;display:inline-block;padding:11px 28px;font-size:14px;font-weight:500;color:#f8f7f3;text-decoration:none;letter-spacing:0.5px;">{{ $action_label }}</a>
                                    </td>
                                </tr>
                            </table>
                            @endif
                        </td>
                    </tr>
                </table>
                <table width="560" border="0" cellspacing="0" cellpadding="0" style="width:100%;max-width:560px;">
                    <tr>
                        <td style="padding:28px 0;text-align:center;">
                            <div style="font-family:'Noto Serif SC',Georgia,serif;font-size:13px;color:#a09890;line-height:2.0;">
                                <a href="{{ $url ?? '#' }}" style="color:#716a65;text-decoration:none;letter-spacing:1px;">{{ $name ?? 'XBoard' }}</a>
                            </div>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
