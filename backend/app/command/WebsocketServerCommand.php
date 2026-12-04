<?php

declare(strict_types=1);

namespace app\command;

use app\websocket\CartSyncServer;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\Output;

/**
 * 启动 Workerman WebSocket 实时同步服务: php think ws:serve start
 */
class WebsocketServerCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('ws:serve')
            ->addArgument('action', Argument::OPTIONAL, 'start|stop|restart|status', 'start')
            ->setDescription('启动 B2B 商城购物车与配货清单 WebSocket 实时同步服务');
    }

    protected function execute(Input $input, Output $output): int
    {
        global $argv;
        $action = (string) $input->getArgument('action');
        $argv = ['think', $action];

        $output->writeln("Starting B2B Mall WebSocket Server ({$action})...");
        (new CartSyncServer())->start();
        return 0;
    }
}
