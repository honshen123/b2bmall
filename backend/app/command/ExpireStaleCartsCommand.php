<?php

declare(strict_types=1);

namespace app\command;

use app\service\cart\UnifiedCartService;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * 定时任务: php think cart:expire (归档超72小时未操作的门店购物车，保留批次号支持一键恢复)
 */
class ExpireStaleCartsCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('cart:expire')->setDescription('归档过期门店服务端购物车');
    }

    protected function execute(Input $input, Output $output): int
    {
        $count = (new UnifiedCartService())->expireStaleCarts();
        $output->writeln("Archived {$count} stale store cart(s).");
        return 0;
    }
}
