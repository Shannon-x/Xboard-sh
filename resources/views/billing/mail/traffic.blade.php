@extends('billing.mail.layout')

@section('summary')
                    <!-- Usage -->
                    <tr>
                        <td style="padding:26px 44px 0 44px;">
                            <table width="100%" border="0" cellspacing="0" cellpadding="0" style="background-color:#fbfaf7;border:1px solid #e5e0d8;border-radius:4px;">
                                <tr>
                                    <td style="padding:20px 22px 18px 22px;">
                                        <table width="100%" border="0" cellspacing="0" cellpadding="0">
                                            <tr>
                                                <td style="font-family:'Noto Serif SC',Georgia,'Songti SC',serif;font-size:18px;font-weight:600;color:#2a2520;line-height:1.4;">{{ $plan_name !== '' ? $plan_name : $app_name }}</td>
                                                <td align="right" valign="top" style="white-space:nowrap;padding-left:12px;"><span style="display:inline-block;font-family:'Noto Serif SC',Georgia,serif;font-size:11px;letter-spacing:2px;{{ $stamp_soft ? 'color:#716a65;border:1px solid #c5beb5;' : 'color:#c94f2e;border:1px solid #c94f2e;' }}border-radius:2px;padding:3px 8px 3px 10px;">{{ $stamp }}</span></td>
                                            </tr>
                                        </table>
                                        <table width="100%" border="0" cellspacing="0" cellpadding="0" style="margin-top:14px;">
                                            <tr>
                                                <td style="font-family:'Noto Sans SC',sans-serif;font-size:13px;color:#716a65;">{{ __('billing.traffic.used') }} {{ $used_fmt }} / {{ $quota_fmt }}</td>
                                                <td align="right" style="font-family:'SF Mono',SFMono-Regular,ui-monospace,Menlo,Consolas,monospace;font-size:13px;font-weight:600;color:{{ $exhausted ? '#c94f2e' : '#2a2520' }};">{{ $percent }}%</td>
                                            </tr>
                                        </table>
                                        <table width="100%" border="0" cellspacing="0" cellpadding="0" style="margin-top:8px;">
                                            <tr>
                                                <td>
                                                    <div style="background-color:#e5e0d8;border-radius:3px;height:5px;overflow:hidden;">
                                                        <div style="background-color:#c94f2e;width:{{ max(2, min(100, $percent)) }}%;height:5px;border-radius:3px;"></div>
                                                    </div>
                                                </td>
                                            </tr>
                                        </table>
                                        <div style="font-family:'Noto Sans SC',sans-serif;font-size:12px;color:#69635e;line-height:1.7;margin-top:12px;">{{ $usage_line }}</div>
                                        @if($today_fmt ?? null)
                                        <div style="font-family:'Noto Sans SC',sans-serif;font-size:12px;color:#c94f2e;line-height:1.7;margin-top:2px;">{{ __('billing.traffic.today') }} {{ $today_fmt }} · {{ __('billing.traffic.usual') }} {{ $baseline_fmt }}{{ __('billing.traffic.per_day') }}</div>
                                        @endif
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    @if($anomaly_extra ?? null)
                    <!-- 顺带提醒：今天的用量异常偏高 -->
                    <tr>
                        <td style="padding:14px 44px 0 44px;">
                            <div style="font-family:'Noto Sans SC',sans-serif;font-size:13px;color:#69635e;line-height:1.8;border-left:3px solid #c94f2e;padding:2px 0 2px 12px;">{{ $anomaly_extra }} <a href="{{ $settings_url }}" target="_blank" style="color:#c94f2e;text-decoration:underline;">{{ __('billing.traffic.cta_anomaly') }}</a></div>
                        </td>
                    </tr>
                    @endif
@endsection

@section('after_cta')
                    @include('billing.mail.partials.alternatives')
                    <tr>
                        <td style="padding:24px 44px 0 44px;">
                            <div style="font-family:'Noto Sans SC',sans-serif;font-size:12px;color:#a09890;line-height:1.7;">{{ $note ?? __('billing.traffic.note') }}</div>
                        </td>
                    </tr>
@endsection
