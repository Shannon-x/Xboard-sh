<?php

/*
|--------------------------------------------------------------------------
| 自助退款：收款码存放位置（docs/self-service-refund.md「收款码」）
|--------------------------------------------------------------------------
|
| 用户申请退款时上传的支付宝 / 微信收款码放进一个私有的 S3 兼容桶（Cloudflare R2、AWS S3、MinIO…），
| 库里只留对象 key 和尺寸。面板和退款机器人都经后端取图，桶不用、也不应该开公开读。
|
| 凭据刻意只从环境变量读、不进后台设置：设置存在数据库里，库泄露时连桶的钥匙一起泄露，
| 把图搬出数据库就白搬了。改了要重启 web / horizon / scheduler。
|
| 四项（endpoint、bucket、access key、secret key）都填了才用 S3；没填全时照旧存数据库，
| `php artisan refund:qr-storage` 能看到现在用的是哪种。
|
*/

return [
    'qr' => [
        's3' => [
            // R2：https://<账户 ID>.r2.cloudflarestorage.com；AWS：https://s3.<region>.amazonaws.com
            'endpoint' => env('REFUND_QR_S3_ENDPOINT', ''),
            // R2 填 auto
            'region' => env('REFUND_QR_S3_REGION', 'auto'),
            'bucket' => env('REFUND_QR_S3_BUCKET', ''),
            'access_key' => env('REFUND_QR_S3_ACCESS_KEY', ''),
            'secret_key' => env('REFUND_QR_S3_SECRET_KEY', ''),
            'path_style' => (bool) env('REFUND_QR_S3_PATH_STYLE', true),
            'prefix' => env('REFUND_QR_S3_PREFIX', 'refund-qr'),
        ],

        // 退款结束（已退款 / 已拒绝）后收款码再留多少天，过了由 refund:prune-qr 删掉。
        // 留一阵是给支付商对账、管理员「撤回拒绝」后重新发卡片用；用户撤销的、账号已注销或已删除的不等这个期限。
        'retention_days' => (int) env('REFUND_QR_RETENTION_DAYS', 30),
    ],
];
