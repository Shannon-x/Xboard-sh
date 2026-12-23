<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 封禁记录与申诉（见 docs/ban-appeal.md）。
 *
 * v2_user.banned 仍是「现在封没封」的唯一开关，这张表记每一次封禁的来龙去脉：谁封的、为什么、什么时候、
 * 通知了没有、用户申诉的工单、怎么解封的。一次封禁一行，lifted_at 为空的是还在生效的那一次。
 *
 * 已经封着的账号在这里补一行：付款异常自动封的认得出时间和原因，其余的记成 legacy（时间、原因不明）。
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_user_ban')) {
            Schema::create('v2_user_ban', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->integer('user_id');
                $table->string('source', 16)->comment('admin 后台 / payment 付款异常自动封 / legacy 有记录之前封的');
                $table->string('reason_code', 32)->comment('见 App\Services\Ban\BanReason');
                $table->string('reason', 1000)->nullable()->comment('给用户看的补充说明');
                $table->string('note', 1000)->nullable()->comment('内部备注，用户看不到');
                $table->integer('operator_id')->nullable()->comment('封禁的管理员；系统自动封的为空');
                $table->integer('banned_at')->nullable()->comment('空 = 有记录之前封的，时间不明');
                $table->integer('notified_at')->nullable()->comment('封禁通知邮件的发出时间');
                $table->boolean('allow_appeal')->default(true);
                $table->integer('appeal_count')->default(0);
                $table->integer('appeal_ticket_id')->nullable()->comment('最近一次申诉的工单');
                $table->string('appeal_state', 16)->nullable()->comment('pending / rejected / approved');
                $table->integer('appeal_at')->nullable();
                $table->integer('appeal_decided_at')->nullable();
                $table->integer('appeal_decided_by')->nullable();
                $table->integer('lifted_at')->nullable();
                $table->integer('lifted_by')->nullable();
                $table->string('lift_message', 1000)->nullable()->comment('解封时给用户的说明');
                $table->integer('created_at');
                $table->integer('updated_at');

                $table->index(['user_id', 'lifted_at']);
                $table->index(['lifted_at', 'banned_at']);
                $table->index('appeal_ticket_id');
            });
        }

        $this->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_user_ban');
    }

    private function backfill(): void
    {
        $enforced = [];
        if (Schema::hasTable('v2_payment_verification') && Schema::hasColumn('v2_payment_verification', 'enforce_snapshot')) {
            $enforced = DB::table('v2_payment_verification')
                ->whereNotNull('enforce_snapshot')->whereNotNull('user_id')
                ->groupBy('user_id')
                ->selectRaw('user_id, MAX(COALESCE(refunded_at, alerted_at, checked_at)) AS enforced_at')
                ->pluck('enforced_at', 'user_id')->all();
        }
        $now = time();
        DB::table('v2_user')->where('banned', 1)->whereNull('account_deleted_at')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('v2_user_ban')->whereColumn('v2_user_ban.user_id', 'v2_user.id'))
            ->select('id')
            ->chunkById(500, function ($users) use ($enforced, $now) {
                DB::table('v2_user_ban')->insert($users->map(function ($user) use ($enforced, $now) {
                    $at = (int) ($enforced[$user->id] ?? 0);
                    return [
                        'user_id' => (int) $user->id,
                        'source' => $at > 0 ? 'payment' : 'legacy',
                        'reason_code' => $at > 0 ? 'payment' : 'other',
                        'banned_at' => $at > 0 ? $at : null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                })->all());
            });
    }
};
