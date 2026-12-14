<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 余额充值也开收据：v2_billing_document.recharge_id 指向那一张 v2_recharge_order。
 * 充值收据按收据存（kind = receipt，order_id 为空），这一列的唯一约束保证每张充值单至多一份收据（同收据的 order_id）。
 *
 * 纯新增可空列；老代码不读不写。
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('v2_billing_document', 'recharge_id')) {
            Schema::table('v2_billing_document', function (Blueprint $table) {
                $table->unsignedBigInteger('recharge_id')->nullable()->after('payg_log_id');
                $table->unique('recharge_id', 'uniq_billing_doc_recharge');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('v2_billing_document', 'recharge_id')) {
            Schema::table('v2_billing_document', function (Blueprint $table) {
                $table->dropUnique('uniq_billing_doc_recharge');
                $table->dropColumn('recharge_id');
            });
        }
    }
};
