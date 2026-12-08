@extends('billing.mail.layout')

{{-- 自助退款通知：已收到申请 / 退款已完成 / 未通过。结构照 Stripe 的退款邮件：先看到金额和状态，再看退到哪里、对应哪张订单。 --}}
@section('summary')
                    <!-- Refund summary -->
                    <tr>
                        <td style="padding:26px 44px 0 44px;">
                            <table width="100%" border="0" cellspacing="0" cellpadding="0" style="background-color:#fbfaf7;border:1px solid #e5e0d8;border-radius:4px;">
                                <tr>
                                    <td style="padding:20px 22px 0 22px;">
                                        <table width="100%" border="0" cellspacing="0" cellpadding="0">
                                            <tr>
                                                <td style="font-family:'Noto Sans SC',sans-serif;font-size:12px;letter-spacing:1px;color:#a09890;line-height:1.6;">{{ __('billing.refund.field.amount') }}</td>
                                                <td align="right" valign="top" style="white-space:nowrap;padding-left:12px;"><span style="display:inline-block;font-family:'Noto Serif SC',Georgia,serif;font-size:11px;letter-spacing:2px;{{ $stamp_soft ? 'color:#716a65;border:1px solid #c5beb5;' : 'color:#c94f2e;border:1px solid #c94f2e;' }}border-radius:2px;padding:3px 8px 3px 10px;">{{ $stamp }}</span></td>
                                            </tr>
                                        </table>
                                        <div style="font-family:'Noto Serif SC',Georgia,'Songti SC',serif;font-size:30px;font-weight:700;color:{{ $refund_status === 'rejected' || $refund_status === 'cancelled' ? '#716a65' : '#2a2520' }};line-height:1.3;margin-top:2px;{{ $refund_status === 'rejected' || $refund_status === 'cancelled' ? 'text-decoration:line-through;' : '' }}">{{ $total_fmt }}</div>
                                        <div style="font-family:'Noto Sans SC',sans-serif;font-size:13px;color:#69635e;line-height:1.7;margin-top:4px;">{{ $plan_name }}<span style="color:#a09890;"> · {{ $plan_period }}</span></div>
                                    </td>
                                </tr>
                                @if($payments && $refund_status !== 'rejected' && $refund_status !== 'cancelled')
                                <tr>
                                    <td style="padding:16px 22px 0 22px;">
                                        <div style="border-top:1px solid #e5e0d8;"></div>
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:12px 22px 0 22px;">
                                        <table width="100%" border="0" cellspacing="0" cellpadding="0">
                                            @foreach($payments as $row)
                                            <tr>
                                                <td style="font-family:'Noto Sans SC',sans-serif;font-size:13px;color:#69635e;line-height:1.9;">{{ $row['label'] }}@if(($row['method'] ?? '') !== '')<span style="color:#a09890;"> · {{ $row['method'] }}</span>@endif</td>
                                                <td align="right" style="font-family:'Noto Sans SC',sans-serif;font-size:13px;color:#2a2520;line-height:1.9;white-space:nowrap;">{{ $row['amount_fmt'] }}</td>
                                            </tr>
                                            @endforeach
                                        </table>
                                    </td>
                                </tr>
                                @endif
                                <tr>
                                    <td style="padding:16px 22px 0 22px;">
                                        <div style="border-top:1px solid #e5e0d8;"></div>
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:12px 22px 16px 22px;">
                                        <table width="100%" border="0" cellspacing="0" cellpadding="0" style="font-family:'Noto Sans SC',sans-serif;font-size:13px;line-height:1.7;">
                                            @foreach($meta as $row)
                                            <tr>
                                                <td style="padding:5px 0;color:#a09890;width:96px;vertical-align:top;">{{ $row[0] }}</td>
                                                <td style="padding:5px 0;color:#2a2520;font-family:Menlo,Consolas,'Noto Sans SC',monospace;font-size:12px;word-break:break-all;">{{ $row[1] }}</td>
                                            </tr>
                                            @endforeach
                                            @if($reject_reason)
                                            <tr>
                                                <td style="padding:5px 0;color:#a09890;vertical-align:top;">{{ __('billing.refund.field.reason') }}</td>
                                                <td style="padding:5px 0;color:#c94f2e;">{{ $reject_reason }}</td>
                                            </tr>
                                            @endif
                                        </table>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    @foreach($notes as $note)
                    <tr>
                        <td style="padding:{{ $loop->first ? '16px' : '8px' }} 44px 0 44px;">
                            <table width="100%" border="0" cellspacing="0" cellpadding="0">
                                <tr>
                                    <td style="border-left:3px solid #c5beb5;padding:11px 18px;background-color:#f1efe9;border-radius:0 4px 4px 0;">
                                        <div style="font-family:'Noto Sans SC','PingFang SC','Microsoft YaHei',sans-serif;font-size:13px;color:#69635e;line-height:1.75;">{{ $note }}</div>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    @endforeach
@endsection
