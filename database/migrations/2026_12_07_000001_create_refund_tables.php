<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 自助退款（付款后 N 小时内、用量不超过阈值可申请全额退款），见 App\Services\Refund\RefundService。
 *
 * - v2_refund_request：退款单。状态 pending → processing → refunded，或 rejected / cancelled。
 *   Telegram 群里的卡片由独立的机器人进程（AirsufeRefundBot）发送，机器人自己不存状态：
 *   card_version 每次状态变化加一，机器人把比 card_synced_version 新的单发出去 / 编辑掉再回报。
 *   群是发给支付商的：cancel_until 之前（冷静期）申请只在后台可见、用户可以撤销；到点后卡片交给机器人，
 *   同一刻写入 locked_at，用户从此不能撤销（支付商看到订单号就可能去退款）。
 * - v2_order_open_state：订单开通那一刻的用户状态快照（开通前）与开通后的已用流量基线。
 *   退款要把账户恢复到「没买过这一单」的样子，也要算「付款之后用了多少流量」，两样都只有开通当时才知道。
 * - v2_billing_document.refund_id：退款凭证挂在退款单上（order_id 唯一，已被那张订单的收据占用）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('v2_refund_request')) {
            Schema::create('v2_refund_request', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('refund_no', 40)->unique('uniq_refund_no')->comment('RF-YYYYMMDD-XXXXXXXX');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('order_id');
                $table->string('trade_no', 64);
                $table->string('status', 16)->default('pending')->comment('pending/processing/refunded/rejected/cancelled');
                $table->integer('amount_total')->default(0)->comment('退款合计（分）= amount_cash + amount_balance');
                $table->integer('amount_cash')->default(0)->comment('原路退回网关的部分（分），含 amount_handling');
                $table->integer('amount_handling')->default(0)->comment('其中的支付手续费（分）');
                $table->integer('amount_balance')->default(0)->comment('退回账户余额的部分（分）');
                $table->unsignedInteger('payment_id')->nullable();
                $table->string('payment_name', 64)->nullable();
                $table->string('callback_no', 255)->nullable()->comment('网关交易号，工作人员据此到网关后台退款');
                $table->smallInteger('order_type')->default(0);
                $table->string('period', 32)->nullable();
                $table->unsignedInteger('plan_id')->nullable();
                $table->string('plan_name', 128)->nullable();
                $table->integer('paid_at')->default(0);
                $table->bigInteger('traffic_used')->default(0)->comment('申请那一刻付款后已用流量（字节）');
                $table->bigInteger('traffic_limit')->default(0)->comment('申请那一刻的阈值（字节）');
                $table->unsignedSmallInteger('window_hours')->default(0)->comment('申请那一刻的时间窗口');
                $table->string('reason', 32)->nullable()->comment('用户选的退款原因');
                $table->string('reason_text', 500)->nullable();
                $table->text('freeze_snapshot')->nullable()->comment('申请前的用户状态，拒绝 / 撤销时照此恢复');
                $table->text('meta')->nullable()->comment('佣金处理结果、未能自动恢复等提示');
                $table->text('timeline')->nullable();
                $table->unsignedBigInteger('handler_user_id')->nullable();
                $table->bigInteger('handler_tg_id')->nullable();
                $table->string('handler_name', 64)->nullable();
                $table->integer('claimed_at')->nullable();
                $table->string('reject_code', 32)->nullable();
                $table->string('reject_reason', 500)->nullable();
                $table->string('gateway_refund_no', 128)->nullable()->comment('网关退款流水号（选填）');
                $table->integer('resolved_at')->nullable()->comment('已退款 / 已拒绝 / 已撤销的时间');
                $table->integer('cancel_until')->nullable()->comment('冷静期截止：在这之前不发到群里，用户可以自己撤销');
                $table->integer('locked_at')->nullable()->comment('撤销通道关闭的时间：交给机器人发群或被认领的那一刻');
                $table->unsignedInteger('card_version')->default(1);
                $table->unsignedInteger('card_synced_version')->default(0);
                $table->bigInteger('tg_chat_id')->nullable();
                $table->bigInteger('tg_message_id')->nullable();
                $table->integer('reminded_at')->nullable();
                $table->unsignedSmallInteger('remind_count')->default(0);
                $table->integer('created_at');
                $table->integer('updated_at');

                $table->index(['order_id', 'status'], 'idx_refund_order_status');
                $table->index(['user_id', 'status'], 'idx_refund_user_status');
                $table->index(['status', 'id'], 'idx_refund_status');
                $table->index('trade_no', 'idx_refund_trade_no');
            });
        }

        // 表在加这两列之前就建过的环境（提前跑过这份迁移）补上
        foreach (['cancel_until' => '冷静期截止：在这之前不发到群里，用户可以自己撤销', 'locked_at' => '撤销通道关闭的时间：交给机器人发群或被认领的那一刻'] as $column => $comment) {
            if (!Schema::hasColumn('v2_refund_request', $column)) {
                Schema::table('v2_refund_request', function (Blueprint $table) use ($column, $comment) {
                    $table->integer($column)->nullable()->comment($comment);
                });
            }
        }

        if (!Schema::hasTable('v2_order_open_state')) {
            Schema::create('v2_order_open_state', function (Blueprint $table) {
                $table->unsignedBigInteger('order_id')->primary();
                $table->unsignedBigInteger('user_id');
                $table->text('before')->comment('开通前的用户状态（套餐、到期、额度、已用…）');
                $table->bigInteger('traffic_baseline')->default(0)->comment('开通后那一刻的已用流量 u + d（字节）');
                $table->unsignedBigInteger('reset_log_id')->default(0)->comment('开通后那一刻该用户最大的流量重置记录 id');
                $table->integer('opened_at');
                $table->index('user_id', 'idx_order_open_state_user');
            });
        }

        if (Schema::hasTable('v2_billing_document') && !Schema::hasColumn('v2_billing_document', 'refund_id')) {
            Schema::table('v2_billing_document', function (Blueprint $table) {
                $table->unsignedBigInteger('refund_id')->nullable()->unique('uniq_billing_doc_refund')->after('order_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('v2_billing_document') && Schema::hasColumn('v2_billing_document', 'refund_id')) {
            Schema::table('v2_billing_document', function (Blueprint $table) {
                $table->dropUnique('uniq_billing_doc_refund');
                $table->dropColumn('refund_id');
            });
        }
        Schema::dropIfExists('v2_order_open_state');
        Schema::dropIfExists('v2_refund_request');
    }
};
