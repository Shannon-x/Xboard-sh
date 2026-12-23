@php($accent = ['warn' => '#b7791f', 'ok' => '#2f855a'][$tone ?? ''] ?? '#415A94')
<div style="background: #eee">
    <table width="600" border="0" align="center" cellpadding="0" cellspacing="0">
        <tbody>
        <tr>
            <td>
                <div style="background:#fff">
                    <table width="100%" border="0" cellspacing="0" cellpadding="0">
                        <thead>
                        <tr>
                            <td valign="middle" style="padding-left:30px;background-color:{{ $accent }};color:#fff;padding:20px 40px;font-size: 21px;">{{$name}}</td>
                        </tr>
                        </thead>
                        <tbody>
                        <tr style="padding:40px 40px 0 40px;display:table-cell">
                            <td style="font-size:24px;line-height:1.5;color:#000;margin-top:40px">{{ $title }}</td>
                        </tr>
                        <tr>
                            <td style="font-size:14px;color:#333;padding:24px 40px 0 40px;line-height:1.8">
                                尊敬的用户您好！
                                <br /><br />
                                {{ $intro }}
                                @if($rows)
                                <table border="0" cellspacing="0" cellpadding="0" style="margin-top:14px;font-size:14px;line-height:1.8">
                                    @foreach($rows as $label => $value)
                                    <tr>
                                        <td style="color:#999;padding-right:18px;white-space:nowrap;vertical-align:top">{{ $label }}</td>
                                        <td style="color:#333;word-break:break-all">{{ $value }}</td>
                                    </tr>
                                    @endforeach
                                </table>
                                @endif
                                @if($quote)
                                <div style="margin:14px 0;padding:12px 14px;background:#f7f7f7;border-left:3px solid {{ $accent }};color:#333">{!! nl2br(e($quote)) !!}</div>
                                @endif
                                @foreach($paragraphs as $text)
                                <div style="margin-top:12px">{{ $text }}</div>
                                @endforeach
                                @if($action_label)
                                <div style="margin-top:24px"><a href="{{ $action_url }}" style="display:inline-block;padding:9px 24px;background:{{ $accent }};color:#fff;text-decoration:none;border-radius:3px">{{ $action_label }}</a></div>
                                @endif
                            </td>
                        </tr>
                        <tr style="padding:40px;display:table-cell">
                        </tr>
                        </tbody>
                    </table>
                </div>
                <div>
                    <table width="100%" border="0" cellspacing="0" cellpadding="0">
                        <tbody>
                        <tr>
                            <td style="padding:20px 40px;font-size:12px;color:#999;line-height:20px;background:#f7f7f7"><a href="{{$url}}" style="font-size:14px;color:#929292">返回{{$name}}</a></td>
                        </tr>
                        </tbody>
                    </table>
                </div></td>
        </tr>
        </tbody>
    </table>
</div>
