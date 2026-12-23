<?php

namespace App\Services\Ban;

/**
 * 封禁原因。code 是前后端之间的契约：用户前端按 code 取多语言文案，上线后只增不改；
 * 这里的中文给后台、邮件和 Telegram 用。
 */
final class BanReason
{
    public const PAYMENT = 'payment';
    public const OTHER = 'other';

    /** code => [名称, 给用户看的说明] */
    public const ALL = [
        'sharing' => ['账号共享', '账号同时在多处使用，超出了套餐允许的范围。'],
        'abuse' => ['滥用网络', '账号有端口扫描、攻击、发送垃圾邮件等行为。'],
        'traffic' => ['流量异常', '账号的流量使用明显超出个人正常使用的范围。'],
        'p2p' => ['BT、P2P 下载', '账号在不允许的节点上使用了 BT 或 P2P 下载。'],
        'multi_account' => ['多账号', '账号与批量注册或重复领取优惠的行为有关。'],
        self::PAYMENT => ['付款异常', '账号有订单在支付渠道被退款、拒付，或付款核验没有通过。'],
        'security' => ['账号安全', '账号疑似被他人使用，为保护您的资产暂时冻结。'],
        'terms' => ['违反服务条款', '账号的使用方式违反了服务条款。'],
        self::OTHER => ['其他原因', ''],
    ];

    public static function label(?string $code): string
    {
        return self::ALL[$code][0] ?? self::ALL[self::OTHER][0];
    }

    public static function text(?string $code): string
    {
        return self::ALL[$code][1] ?? '';
    }

    /** @return list<array{code:string,label:string,text:string}> */
    public static function toArray(): array
    {
        $out = [];
        foreach (self::ALL as $code => [$label, $text]) {
            $out[] = ['code' => $code, 'label' => $label, 'text' => $text];
        }
        return $out;
    }
}
