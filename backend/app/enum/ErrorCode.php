<?php

declare(strict_types=1);

namespace app\enum;

/**
 * 全局统一业务错误码枚举 (PHP 8.3 Backed Enum)
 */
enum ErrorCode: int
{
    case SUCCESS = 0;

    // 10xxx 通用与参数校验
    case BAD_REQUEST = 10001;
    case VALIDATION_FAILED = 10002;
    case NOT_FOUND = 10003;
    case TOO_MANY_REQUESTS = 10004;
    case DUPLICATE_REQUEST = 10005;
    case FILE_UPLOAD_INVALID = 10006;

    // 20xxx 认证、RBAC 权限与门店数据隔离
    case UNAUTHORIZED = 20001;
    case TOKEN_EXPIRED = 20002;
    case TOKEN_INVALID = 20003;
    case FORBIDDEN = 20004;
    case STORE_ISOLATION_DENIED = 20005;
    case STORE_NOT_AUDITED = 20006;

    // 30xxx 商品、库存与配货清单业务
    case STOCK_INSUFFICIENT = 30001;
    case PICKING_VERSION_CONFLICT = 30002;
    case PICKING_HAS_OUT_OF_STOCK = 30003;
    case PICKING_NEED_RECONFIRM = 30004;
    case PICKING_RULE_VIOLATION = 30005;

    // 40xxx 订单、支付与代付
    case ORDER_STATE_INVALID = 40001;
    case PAYMENT_FAILED = 40002;
    case PROXY_PAY_INVALID = 40003;

    // 50xxx 第三方集成与系统异常
    case ERP_API_ERROR = 50001;
    case INTERNAL_ERROR = 50000;

    public function defaultMessage(): string
    {
        return match ($this) {
            self::SUCCESS                  => 'ok',
            self::BAD_REQUEST              => '请求参数错误',
            self::VALIDATION_FAILED        => '参数校验失败',
            self::NOT_FOUND                => '资源不存在',
            self::TOO_MANY_REQUESTS        => '请求过于频繁，请稍后重试',
            self::DUPLICATE_REQUEST        => '请勿重复提交请求',
            self::FILE_UPLOAD_INVALID      => '上传文件格式或大小不合法',
            self::UNAUTHORIZED             => '未登录或登录状态已失效',
            self::TOKEN_EXPIRED            => '登录令牌已过期，请重新登录',
            self::TOKEN_INVALID            => '无效的身份令牌',
            self::FORBIDDEN                => '无权执行该操作',
            self::STORE_ISOLATION_DENIED   => '无权访问该门店数据',
            self::STORE_NOT_AUDITED        => '门店尚未审核通过，暂不可使用批发采购权限',
            self::STOCK_INSUFFICIENT       => '商品库存不足，禁止结算',
            self::PICKING_VERSION_CONFLICT => '配货清单已被更新，请刷新后重试',
            self::PICKING_HAS_OUT_OF_STOCK => '清单包含缺货商品，请等待总部替换后再结算',
            self::PICKING_NEED_RECONFIRM   => '总部已替换缺货商品，请先重新确认后再结算',
            self::PICKING_RULE_VIOLATION   => '违反起订量、整箱采购或有限度调整规则',
            self::ORDER_STATE_INVALID      => '当前订单状态不允许此操作',
            self::PAYMENT_FAILED           => '支付发起或回调校验失败',
            self::PROXY_PAY_INVALID        => '代付链接无效或已过期',
            self::ERP_API_ERROR            => '聚水潭ERP接口调用异常',
            self::INTERNAL_ERROR           => '系统内部异常，请稍后重试',
        };
    }
}
