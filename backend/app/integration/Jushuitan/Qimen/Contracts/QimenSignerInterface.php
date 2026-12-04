<?php

declare(strict_types=1);

namespace app\integration\Jushuitan\Qimen\Contracts;

/**
 * 聚水潭奇门官方签名算法契约接口
 * 注意：在获取官方奇门签名规范前不预置任何虚构签名算法，待文档确认后实现本接口并注入网关。
 */
interface QimenSignerInterface
{
    /**
     * 生成出站请求签名
     *
     * @param array<string, string> $queryParams 公共/系统参数
     * @param string $rawBody 原始请求体(JSON/XML)
     * @param string $appSecret 奇门 AppSecret
     */
    public function signOutbound(array $queryParams, string $rawBody, string $appSecret): string;

    /**
     * 校验奇门入站回调签名
     *
     * @param array<string, string> $headers HTTP 请求头
     * @param array<string, string> $queryParams URL 查询参数
     * @param string $rawBody 原始回调报文
     * @param string $appSecret 奇门 AppSecret
     */
    public function verifyInbound(array $headers, array $queryParams, string $rawBody, string $appSecret): bool;
}
