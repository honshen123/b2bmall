<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Webhook;

/**
 * 聚水潭 ERP 消息推送官方回执构造器
 * 官方文档参考：https://openweb.jushuitan.com/message-doc?docType=shipped&docId=sync_shipped
 * 说明：按实际启用的消息推送文档返回对应成功/失败格式，默认符合 {{"code":"0","msg":"执行成功"}}
 */
final class JushuitanMessagePushAck
{
    public function success(string $method = '', string $message = '执行成功'): array
    {
        return [
            'code' => '0',
            'msg'  => $message,
        ];
    }

    public function failure(string $code, string $message): array
    {
        return [
            'code' => $code !== '' ? $code : '-1',
            'msg'  => $message,
        ];
    }
}
