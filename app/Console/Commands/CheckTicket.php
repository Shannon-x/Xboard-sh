<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use App\Services\TicketCategory\TicketCategories;
use Illuminate\Console\Command;

class CheckTicket extends Command
{
    /** 客服回复后一天没有下文就关单；封禁申诉多等几天：用户要去翻付款记录、截图，也未必天天看邮件 */
    private const APPEAL_DAYS = 7;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'check:ticket';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '工单检查任务';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        Ticket::where('status', 0)
            ->where('updated_at', '<=', time() - 24 * 3600)
            ->where('reply_status', Ticket::REPLY_STATUS_REPLIED)
            ->lazyById(200)
            ->each(function ($ticket) {
                if ($ticket->category === TicketCategories::APPEAL && $ticket->updated_at > time() - self::APPEAL_DAYS * 86400) return;
                $ticket->status = Ticket::STATUS_CLOSED;
                $ticket->save();
            });
    }
}
