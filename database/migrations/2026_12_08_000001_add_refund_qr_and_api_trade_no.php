<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 支付商（牛牛支付）退款要的两样东西，见 docs/self-service-refund.md「发到群里的卡片」：
 *
 * - v2_refund_request.api_trade_no：接口单号，支付宝 / 微信那边的交易号。回调里没有，申请后向网关查单拿
 *   （App\Jobs\FetchRefundApiTradeNoJob）。系统单号就是已有的 callback_no（牛牛支付自己的交易号）。
 * - v2_refund_qr：用户申请时上传的支付宝 / 微信收款码。有些退款原路退不回去，支付商要按收款码转账。
 *   图在入库前已重新编码成 JPEG（去掉 EXIF、限制尺寸），一张一般 100–300 KB。单独一张表，
 *   列表查询退款单时不会把图带出来。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('v2_refund_request', 'api_trade_no')) {
            Schema::table('v2_refund_request', function (Blueprint $table) {
                $table->string('api_trade_no', 64)->nullable()->after('callback_no')
                    ->comment('接口单号：支付宝 / 微信侧的交易号，申请后向网关查单得到');
            });
        }

        if (!Schema::hasTable('v2_refund_qr')) {
            Schema::create('v2_refund_qr', function (Blueprint $table) {
                $table->unsignedBigInteger('refund_id')->primary();
                $table->string('mime', 32)->default('image/jpeg');
                $table->unsignedSmallInteger('width');
                $table->unsignedSmallInteger('height');
                $table->unsignedInteger('bytes')->comment('图片本身的字节数（解码后）');
                $table->mediumText('data')->comment('base64');
                $table->integer('created_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_refund_qr');
        if (Schema::hasColumn('v2_refund_request', 'api_trade_no')) {
            Schema::table('v2_refund_request', function (Blueprint $table) {
                $table->dropColumn('api_trade_no');
            });
        }
    }
};
