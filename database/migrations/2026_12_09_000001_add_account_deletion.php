<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 用户自助注销账号（见 docs/account-deletion.md）。
 *
 * v2_account_deletion：一次注销申请一行，从申请、冷静期、撤回 / 执行，到存档保留期满清除都记在这里。
 * 执行后 users 表那一行只剩匿名化后的外壳（邮箱换成占位值，释放唯一约束，可以用同一邮箱重新注册），
 * 原邮箱明文、订单 / 支付流水 / 退款 / 工单 / 封禁记录的快照都存在这张表的 evidence 里，供日后查证。
 *
 * v2_user 两列：
 *   deletion_due_at     冷静期中：预定执行注销的时间（撤回或执行后清空）。中间件据此只放行注销相关接口
 *   account_deleted_at  已注销（匿名化）的时间。后台据此把这一行显示成「已注销」、不让编辑
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_account_deletion')) {
            Schema::create('v2_account_deletion', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->integer('user_id')->index();
                // 申请时账号的邮箱（明文，小写）。保留期满清除时置空
                $table->string('email', 191)->nullable()->index();
                // pending 冷静期 / cancelled 用户撤回 / completed 已注销（存档保留中）/ purged 保留期满已清除
                $table->string('status', 16)->index();
                $table->integer('requested_at');
                $table->integer('due_at');
                $table->integer('cancelled_at')->nullable();
                $table->integer('completed_at')->nullable();
                $table->integer('purge_at')->nullable()->index();
                $table->integer('purged_at')->nullable();
                // password / email_code
                $table->string('verify_method', 16);
                $table->string('request_ip', 64)->nullable();
                $table->string('request_ua', 255)->nullable();
                // 用户勾选同意的注销须知版本（前端带上来的）
                $table->string('terms_version', 32)->nullable();
                $table->string('reason', 32)->nullable();
                $table->string('reason_text', 500)->nullable();
                // 申请前的套餐状态：冷静期内套餐停用，撤回时照它恢复
                $table->json('freeze_snapshot')->nullable();
                // 执行注销时整理的存档（账号信息、订单、支付流水号、退款、工单、封禁记录……）
                $table->longText('evidence')->nullable();
                // 执行注销时作废的余额 / 佣金（分）
                $table->integer('forfeited_balance')->default(0);
                $table->integer('forfeited_commission')->default(0);
                // 申请时的规则（冷静期、保留期）、处理记录、警告
                $table->json('meta')->nullable();
                $table->integer('created_at');
                $table->integer('updated_at');

                $table->index(['status', 'due_at']);
            });
        }

        Schema::table('v2_user', function (Blueprint $table) {
            if (!Schema::hasColumn('v2_user', 'deletion_due_at')) {
                $table->integer('deletion_due_at')->nullable();
            }
            if (!Schema::hasColumn('v2_user', 'account_deleted_at')) {
                $table->integer('account_deleted_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            foreach (['deletion_due_at', 'account_deleted_at'] as $column) {
                if (Schema::hasColumn('v2_user', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
        Schema::dropIfExists('v2_account_deletion');
    }
};
