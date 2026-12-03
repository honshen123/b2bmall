<?php

declare(strict_types=1);

namespace app\command;

use app\service\payment\PaymentExceptionService;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * 定时任务: php think pay:reconcile (每2分钟扫描未收到回调的待付单并主动查单兜底)
 */
class ReconcilePaymentsCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('pay:reconcile')->setDescription('微信支付主动查单补单与超时关单核验');
    }

    protected function execute(Input $input, Output $output): int
    {
        $res = (new PaymentExceptionService())->reconcilePendingPayments(50);
        $output->writeln(json_encode($res, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
