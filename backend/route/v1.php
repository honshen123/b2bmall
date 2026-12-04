<?php

declare(strict_types=1);

use app\middleware\IdempotencyMiddleware;
use app\middleware\JwtAuthMiddleware;
use app\middleware\OperationLogMiddleware;
use app\middleware\RateLimitMiddleware;
use app\middleware\RbacPermissionMiddleware;
use app\middleware\StoreIsolationMiddleware;
use think\facade\Route;

/**
 * API v1 版本路由（累计包含阶段四~八全部接口）
 */
Route::group('api/v1', function (): void {
    Route::get('health', 'v1.common.HealthController/check');


    // ==================== H5 与小程序统一共享购物车 API (SHARED) ====================
    Route::group('shared', function (): void {
        Route::get('cart', 'v1.shared.UnifiedCartController/index');
        Route::get('cart/sync', 'v1.shared.UnifiedCartController/syncCheck');
        Route::post('cart/batch-add', 'v1.shared.UnifiedCartController/batchAdd')->middleware([[IdempotencyMiddleware::class, 5]]);
        Route::put('cart/items/:id', 'v1.shared.UnifiedCartController/updateItem');
        Route::delete('cart/items/:id', 'v1.shared.UnifiedCartController/removeItem');
        Route::post('cart/recover', 'v1.shared.UnifiedCartController/recover')->middleware([[IdempotencyMiddleware::class, 5]]);
        Route::post('picking-lists/:id/confirm', 'v1.shared.UnifiedCartController/confirmPickingList')->middleware([[IdempotencyMiddleware::class, 5]]);
        Route::get('cart/logs', 'v1.shared.UnifiedCartController/logs');
    })->middleware([\app\middleware\UnifiedStoreContextMiddleware::class]);

    // ==================== 微信小程序端 (MINIAPP) ====================
    Route::group('miniapp', function (): void {
        Route::post('auth/send-sms', 'v1.miniapp.AuthController/sendSms')->middleware([[RateLimitMiddleware::class, 10, 60]]);
        Route::post('auth/mobile-login', 'v1.miniapp.AuthController/mobileLogin')->middleware([[RateLimitMiddleware::class, 20, 60]]);
        Route::post('auth/wx-login', 'v1.miniapp.AuthController/wxLogin')->middleware([[RateLimitMiddleware::class, 30, 60]]);
        Route::post('auth/wx-bind-mobile', 'v1.miniapp.AuthController/wxBindMobile')->middleware([[RateLimitMiddleware::class, 20, 60]]);

        // 外部代付人免门店会员登录即可打开代付页并凭微信授权完成代付
        Route::get('proxy-pay/:token', 'v1.miniapp.ProxyPayController/inspect')->middleware([[RateLimitMiddleware::class, 60, 60]]);
        Route::post('proxy-pay/:token/pay', 'v1.miniapp.ProxyPayController/pay')->middleware([
            [RateLimitMiddleware::class, 20, 60],
            [IdempotencyMiddleware::class, 10],
        ]);

        Route::group('', function (): void {
            Route::post('auth/logout', 'v1.miniapp.AuthController/logout');
            Route::post('store/apply', 'v1.miniapp.StoreController/apply');
            Route::get('store/profile', 'v1.miniapp.StoreController/profile');
            Route::post('upload', 'v1.common.UploadController/upload')->middleware([[RateLimitMiddleware::class, 30, 60]]);
            Route::get('categories', 'v1.miniapp.CatalogController/categories');
            Route::get('products', 'v1.miniapp.CatalogController/products');
            Route::get('products/:id', 'v1.miniapp.CatalogController/detail');
        })->middleware([[JwtAuthMiddleware::class, 'MINIAPP']]);

        // 强制门店隔离业务域
        Route::group('', function (): void {
            Route::get('addresses', 'v1.miniapp.AddressController/index');
            Route::post('addresses', 'v1.miniapp.AddressController/create');
            Route::put('addresses/:id', 'v1.miniapp.AddressController/update');
            Route::delete('addresses/:id', 'v1.miniapp.AddressController/delete');

            Route::get('cart', 'v1.miniapp.CartController/index');
            Route::post('cart/items', 'v1.miniapp.CartController/addItem');
            Route::put('cart/items/:id', 'v1.miniapp.CartController/updateItem');
            Route::delete('cart/items/:id', 'v1.miniapp.CartController/removeItem');

            Route::get('picking-lists', 'v1.miniapp.PickingListController/index');
            Route::get('picking-lists/:id', 'v1.miniapp.PickingListController/detail');
            Route::put('picking-lists/:id/items/:itemId', 'v1.miniapp.PickingListController/adjustItem');
            Route::delete('picking-lists/:id/items/:itemId', 'v1.miniapp.PickingListController/removeItem');
            Route::post('picking-lists/:id/confirm-replacement', 'v1.miniapp.PickingListController/confirmReplacement')
                ->middleware([[IdempotencyMiddleware::class, 5]]);

            // 订单结算、查询、取消、微信支付与生成代付
            Route::post('orders/preview', 'v1.miniapp.OrderController/preview');
            Route::post('orders', 'v1.miniapp.OrderController/create')->middleware([[IdempotencyMiddleware::class, 10]]);
            Route::get('orders', 'v1.miniapp.OrderController/index');
            Route::get('orders/:id', 'v1.miniapp.OrderController/detail');
            Route::post('orders/:id/cancel', 'v1.miniapp.OrderController/cancel')->middleware([[IdempotencyMiddleware::class, 5]]);

            Route::post('payments/wx-miniapp', 'v1.miniapp.PaymentController/wxMiniappPay')->middleware([[IdempotencyMiddleware::class, 5]]);
            Route::get('payments/:outTradeNo/status', 'v1.miniapp.PaymentController/queryStatus');
            Route::get('payments', 'v1.miniapp.PaymentController/listStorePayments');
            Route::post('proxy-pay/create', 'v1.miniapp.ProxyPayController/create')->middleware([[IdempotencyMiddleware::class, 5]]);
            // 6表物流、本店扫码查件、单包裹签收、售后与线下运费补偿
            Route::get('logistics/scan', 'v1.miniapp.LogisticsController/scan');
            Route::get('orders/:id/shipments', 'v1.miniapp.LogisticsController/orderShipments');
            Route::get('packages/:packageId/traces', 'v1.miniapp.LogisticsController/packageTraces');
            Route::post('packages/:packageId/confirm-receive', 'v1.miniapp.LogisticsController/confirmPackageReceive');

            Route::get('after-sales', 'v1.miniapp.AfterSaleController/index');
            Route::get('after-sales/:id', 'v1.miniapp.AfterSaleController/detail');
            Route::post('after-sales', 'v1.miniapp.AfterSaleController/apply')->middleware([[IdempotencyMiddleware::class, 5]]);
            Route::post('after-sales/:id/return-express', 'v1.miniapp.AfterSaleController/submitReturnExpress');

            Route::get('freight-compensations', 'v1.miniapp.FreightCompController/index');
            Route::post('freight-compensations', 'v1.miniapp.FreightCompController/apply')->middleware([[IdempotencyMiddleware::class, 5]]);
        })->middleware([
            [JwtAuthMiddleware::class, 'MINIAPP'],
            [StoreIsolationMiddleware::class, 'MINIAPP'],
        ]);
    });

    // ==================== H5 总部配货端 (H5) ====================
    Route::group('h5', function (): void {
        Route::post('auth/login', 'v1.h5.AuthController/login')->middleware([[RateLimitMiddleware::class, 20, 60]]);

        Route::group('', function (): void {
            Route::post('auth/logout', 'v1.h5.AuthController/logout');
            Route::get('stores', 'v1.h5.StoreController/index')->middleware([[RbacPermissionMiddleware::class, 'h5:store:view']]);
            Route::get('categories', 'v1.h5.CatalogController/categories')->middleware([[RbacPermissionMiddleware::class, 'h5:product:view']]);
            Route::post('upload', 'v1.common.UploadController/upload')->middleware([[RateLimitMiddleware::class, 30, 60]]);

            Route::group('stores/:storeId', function (): void {
                Route::get('products', 'v1.h5.CatalogController/products')->middleware([[RbacPermissionMiddleware::class, 'h5:product:view']]);
                Route::get('cart', 'v1.h5.CartController/index')->middleware([[RbacPermissionMiddleware::class, 'h5:cart:edit']]);
                Route::post('cart/items', 'v1.h5.CartController/addItem')->middleware([[RbacPermissionMiddleware::class, 'h5:cart:edit']]);
                Route::put('cart/items/:id', 'v1.h5.CartController/updateItem')->middleware([[RbacPermissionMiddleware::class, 'h5:cart:edit']]);
                Route::delete('cart/items/:id', 'v1.h5.CartController/removeItem')->middleware([[RbacPermissionMiddleware::class, 'h5:cart:edit']]);

                Route::get('picking-lists', 'v1.h5.PickingListController/index')->middleware([[RbacPermissionMiddleware::class, 'h5:picking:history']]);
                Route::get('picking-lists/:id', 'v1.h5.PickingListController/detail')->middleware([[RbacPermissionMiddleware::class, 'h5:picking:history']]);
                Route::post('picking-lists', 'v1.h5.PickingListController/submit')->middleware([[RbacPermissionMiddleware::class, 'h5:picking:publish'], [IdempotencyMiddleware::class, 10], [OperationLogMiddleware::class, 'picking']]);
                Route::post('picking-lists/:id/items/:itemId/replace', 'v1.h5.PickingListController/replaceItem')->middleware([[RbacPermissionMiddleware::class, 'h5:picking:replace'], [IdempotencyMiddleware::class, 5], [OperationLogMiddleware::class, 'picking']]);
                Route::post('picking-lists/:id/withdraw', 'v1.h5.PickingListController/withdraw')->middleware([[RbacPermissionMiddleware::class, 'h5:picking:withdraw'], [IdempotencyMiddleware::class, 5], [OperationLogMiddleware::class, 'picking']]);
                Route::get('picking-lists/:id/logs', 'v1.h5.PickingListController/logs')->middleware([[RbacPermissionMiddleware::class, 'h5:picking:history']]);
                // 门店历史订单、售后记录与采购统计看板
                Route::get('orders', 'v1.h5.StoreBoardController/orders')->middleware([[RbacPermissionMiddleware::class, 'h5:order:view']]);
                Route::get('after-sales', 'v1.h5.StoreBoardController/afterSales')->middleware([[RbacPermissionMiddleware::class, 'h5:aftersale:view']]);
                Route::get('stats', 'v1.h5.StoreBoardController/stats')->middleware([[RbacPermissionMiddleware::class, 'h5:stats:view']]);
            })->middleware([[StoreIsolationMiddleware::class, 'H5']]);
        })->middleware([[JwtAuthMiddleware::class, 'H5']]);
    });

    // ==================== PC 管理后台 (ADMIN) ====================
    Route::group('admin', function (): void {
        Route::post('auth/login', 'v1.admin.AuthController/login')->middleware([[RateLimitMiddleware::class, 20, 60]]);

        Route::group('', function (): void {
            Route::get('auth/profile', 'v1.admin.AuthController/profile');
            Route::post('auth/logout', 'v1.admin.AuthController/logout');
            Route::post('upload', 'v1.common.UploadController/upload')->middleware([[OperationLogMiddleware::class, 'upload']]);

            // 门店与审核
            Route::get('stores', 'v1.admin.StoreController/index')->middleware([[RbacPermissionMiddleware::class, 'store:list']]);
            Route::get('stores/:id', 'v1.admin.StoreController/detail')->middleware([[RbacPermissionMiddleware::class, 'store:view']]);
            Route::post('stores/:id/audit', 'v1.admin.StoreController/audit')->middleware([[RbacPermissionMiddleware::class, 'store:audit'], [OperationLogMiddleware::class, 'store_audit']]);
            Route::post('stores', 'v1.admin.StoreController/create')->middleware([[RbacPermissionMiddleware::class, 'store:create'], [OperationLogMiddleware::class, 'store']]);
            Route::put('stores/:id', 'v1.admin.StoreController/update')->middleware([[RbacPermissionMiddleware::class, 'store:edit'], [OperationLogMiddleware::class, 'store']]);
            Route::post('stores/batch-status', 'v1.admin.StoreController/batchStatus')->middleware([[RbacPermissionMiddleware::class, 'store:toggle'], [OperationLogMiddleware::class, 'store']]);
            Route::delete('stores/:id', 'v1.admin.StoreController/archive')->middleware([[RbacPermissionMiddleware::class, 'store:delete'], [OperationLogMiddleware::class, 'store']]);
            Route::get('store-levels', 'v1.admin.StoreController/levels')->middleware([[RbacPermissionMiddleware::class, 'store:level']]);

            // 分类、商品、协议价、库存、截单日历
            Route::get('categories', 'v1.admin.CategoryController/tree')->middleware([[RbacPermissionMiddleware::class, 'product:category']]);
            Route::post('categories', 'v1.admin.CategoryController/create')->middleware([[RbacPermissionMiddleware::class, 'product:category'], [OperationLogMiddleware::class, 'category']]);
            Route::put('categories/:id', 'v1.admin.CategoryController/update')->middleware([[RbacPermissionMiddleware::class, 'product:category'], [OperationLogMiddleware::class, 'category']]);
            Route::post('categories/:id/status', 'v1.admin.CategoryController/toggleStatus')->middleware([[RbacPermissionMiddleware::class, 'product:category'], [OperationLogMiddleware::class, 'category']]);
            Route::delete('categories/:id', 'v1.admin.CategoryController/delete')->middleware([[RbacPermissionMiddleware::class, 'product:category'], [OperationLogMiddleware::class, 'category']]);

            Route::get('products', 'v1.admin.ProductController/index')->middleware([[RbacPermissionMiddleware::class, 'product:list']]);
            Route::get('products/:id', 'v1.admin.ProductController/detail')->middleware([[RbacPermissionMiddleware::class, 'product:view']]);
            Route::post('products', 'v1.admin.ProductController/create')->middleware([[RbacPermissionMiddleware::class, 'product:create'], [OperationLogMiddleware::class, 'product']]);
            Route::put('products/:id', 'v1.admin.ProductController/update')->middleware([[RbacPermissionMiddleware::class, 'product:update'], [OperationLogMiddleware::class, 'product']]);
            Route::post('products/:id/status', 'v1.admin.ProductController/toggleStatus')->middleware([[RbacPermissionMiddleware::class, 'product:publish'], [OperationLogMiddleware::class, 'product']]);
            Route::delete('products/:id', 'v1.admin.ProductController/archive')->middleware([[RbacPermissionMiddleware::class, 'product:delete'], [OperationLogMiddleware::class, 'product']]);
            Route::get('skus', 'v1.admin.ProductController/listSkus')->middleware([[RbacPermissionMiddleware::class, 'product:list']]);
            Route::post('skus', 'v1.admin.ProductController/createSku')->middleware([[RbacPermissionMiddleware::class, 'product:create'], [OperationLogMiddleware::class, 'sku']]);
            Route::put('skus/:id', 'v1.admin.ProductController/updateSku')->middleware([[RbacPermissionMiddleware::class, 'product:update'], [OperationLogMiddleware::class, 'sku']]);
            Route::post('skus/:id/status', 'v1.admin.ProductController/toggleSkuStatus')->middleware([[RbacPermissionMiddleware::class, 'product:update'], [OperationLogMiddleware::class, 'sku']]);
            Route::post('erp/sku-mappings', 'v1.admin.ProductController/bindErpMapping')->middleware([[RbacPermissionMiddleware::class, 'erp:mappings'], [OperationLogMiddleware::class, 'erp_mapping']]);

            Route::get('store-prices', 'v1.admin.StorePriceController/index')->middleware([[RbacPermissionMiddleware::class, 'product:agreement_price']]);
            Route::post('store-prices', 'v1.admin.StorePriceController/upsert')->middleware([[RbacPermissionMiddleware::class, 'product:agreement_price'], [OperationLogMiddleware::class, 'store_price']]);
            Route::delete('store-prices/:id', 'v1.admin.StorePriceController/delete')->middleware([[RbacPermissionMiddleware::class, 'product:agreement_price'], [OperationLogMiddleware::class, 'store_price']]);

            Route::get('warehouses', 'v1.admin.StockController/warehouses')->middleware([[RbacPermissionMiddleware::class, 'stock:warehouse']]);
            Route::get('stocks', 'v1.admin.StockController/index')->middleware([[RbacPermissionMiddleware::class, 'stock:list']]);
            Route::post('stocks/adjust', 'v1.admin.StockController/adjust')->middleware([[RbacPermissionMiddleware::class, 'inventory:adjust'], [OperationLogMiddleware::class, 'stock_adjust']]);
            Route::post('stocks/safety-stock', 'v1.admin.StockController/updateSafetyStock')->middleware([[RbacPermissionMiddleware::class, 'inventory:adjust'], [OperationLogMiddleware::class, 'stock_safety']]);
            Route::get('stock-logs', 'v1.admin.StockController/logs')->middleware([[RbacPermissionMiddleware::class, 'stock:logs']]);
            Route::get('stock-reconciliations', 'v1.admin.StockController/reconciliations')->middleware([[RbacPermissionMiddleware::class, 'stock:reconcile']]);

            Route::get('dispatch-rules', 'v1.admin.DispatchRuleController/listRules')->middleware([[RbacPermissionMiddleware::class, 'stock:warehouse']]);
            Route::post('dispatch-rules', 'v1.admin.DispatchRuleController/saveRule')->middleware([[RbacPermissionMiddleware::class, 'stock:warehouse'], [OperationLogMiddleware::class, 'dispatch_rule']]);
            Route::get('dispatch-calendar', 'v1.admin.DispatchRuleController/listCalendar')->middleware([[RbacPermissionMiddleware::class, 'stock:dispatch_calendar']]);
            Route::post('dispatch-calendar', 'v1.admin.DispatchRuleController/saveCalendar')->middleware([[RbacPermissionMiddleware::class, 'stock:dispatch_calendar'], [OperationLogMiddleware::class, 'dispatch_calendar']]);

            // 订单管理
            Route::get('orders', 'v1.admin.OrderController/index')->middleware([[RbacPermissionMiddleware::class, 'order:list']]);
            Route::get('orders/:id', 'v1.admin.OrderController/detail')->middleware([[RbacPermissionMiddleware::class, 'order:view']]);
            Route::post('orders/:id/remark', 'v1.admin.OrderController/updateRemark')->middleware([[RbacPermissionMiddleware::class, 'order:remark'], [OperationLogMiddleware::class, 'order']]);
            Route::post('orders/:id/cancel', 'v1.admin.OrderController/cancel')->middleware([[RbacPermissionMiddleware::class, 'order:cancel'], [OperationLogMiddleware::class, 'order_cancel']]);



            // 6表多包裹发货、售后审核/签收/微信退款与财务线下运费补偿
            Route::get('orders/:id/shipments', 'v1.admin.FulfillmentAfterSaleAdminController/orderShipments')->middleware([[RbacPermissionMiddleware::class, 'order:view']]);
            Route::post('orders/:id/shipments', 'v1.admin.FulfillmentAfterSaleAdminController/manualShip')->middleware([[RbacPermissionMiddleware::class, 'order:ship'], [OperationLogMiddleware::class, 'order_ship']]);

            Route::get('after-sales', 'v1.admin.FulfillmentAfterSaleAdminController/listAfterSales')->middleware([[RbacPermissionMiddleware::class, 'aftersale:list']]);
            Route::get('after-sales/:id', 'v1.admin.FulfillmentAfterSaleAdminController/afterSaleDetail')->middleware([[RbacPermissionMiddleware::class, 'aftersale:view']]);
            Route::post('after-sales/:id/audit', 'v1.admin.FulfillmentAfterSaleAdminController/auditAfterSale')->middleware([[RbacPermissionMiddleware::class, 'aftersale:audit'], [OperationLogMiddleware::class, 'aftersale']]);
            Route::post('after-sales/:id/receive', 'v1.admin.FulfillmentAfterSaleAdminController/warehouseReceive')->middleware([[RbacPermissionMiddleware::class, 'aftersale:warehouse_receive'], [OperationLogMiddleware::class, 'aftersale']]);
            Route::post('after-sales/:id/refund', 'v1.admin.FulfillmentAfterSaleAdminController/triggerRefund')->middleware([[RbacPermissionMiddleware::class, 'aftersale:refund'], [OperationLogMiddleware::class, 'refund']]);

            Route::get('freight-compensations', 'v1.admin.FulfillmentAfterSaleAdminController/listFreightComps')->middleware([[RbacPermissionMiddleware::class, 'aftersale:freight_comp']]);
            Route::post('freight-compensations/:id/audit', 'v1.admin.FulfillmentAfterSaleAdminController/auditFreightComp')->middleware([[RbacPermissionMiddleware::class, 'aftersale:audit'], [OperationLogMiddleware::class, 'freight_comp']]);
            Route::post('freight-compensations/:id/payout', 'v1.admin.FulfillmentAfterSaleAdminController/payoutFreightComp')->middleware([[RbacPermissionMiddleware::class, 'aftersale:freight_payout'], [OperationLogMiddleware::class, 'freight_payout']]);

            // 财务、数据统计、配置中心与操作日志
            Route::get('stats/overview', 'v1.admin.FinanceStatsController/overview')->middleware([[RbacPermissionMiddleware::class, 'dashboard']]);
            Route::get('finance/reports', 'v1.admin.FinanceStatsController/report')->middleware([[RbacPermissionMiddleware::class, 'finance:reports']]);
            Route::get('finance/payments', 'v1.admin.FinanceStatsController/paymentLogs')->middleware([[RbacPermissionMiddleware::class, 'finance:payments']]);
            Route::get('finance/refunds', 'v1.admin.FinanceStatsController/refundLogs')->middleware([[RbacPermissionMiddleware::class, 'finance:refunds']]);
            // 支付管理 -> 微信支付（动态配置、证书上传与一键自检）
            Route::get('payment/wechat-config', 'v1.admin.PaymentConfigController/getWechatConfig')->middleware([[RbacPermissionMiddleware::class, 'payment:wechat']]);
            Route::put('payment/wechat-config', 'v1.admin.PaymentConfigController/saveWechatConfig')->middleware([[RbacPermissionMiddleware::class, 'payment:wechat:edit'], [OperationLogMiddleware::class, 'wechat_pay_config']]);
            Route::post('payment/wechat-config/upload-pem', 'v1.admin.PaymentConfigController/uploadPem')->middleware([[RbacPermissionMiddleware::class, 'payment:wechat:cert'], [OperationLogMiddleware::class, 'wechat_pay_cert']]);
            Route::post('payment/wechat-config/test', 'v1.admin.PaymentConfigController/testWechatConfig')->middleware([[RbacPermissionMiddleware::class, 'payment:wechat:test']]);

            // 系统设置 -> 全局动态配置中心
            Route::get('configs/groups', 'v1.admin.SystemConfigController/groups')->middleware([[RbacPermissionMiddleware::class, 'system:configs']]);
            Route::get('configs', 'v1.admin.SystemConfigController/index')->middleware([[RbacPermissionMiddleware::class, 'system:configs']]);
            Route::put('configs/batch', 'v1.admin.SystemConfigController/batchUpdate')->middleware([[RbacPermissionMiddleware::class, 'system:configs'], [OperationLogMiddleware::class, 'sys_config']]);
            Route::post('configs/cache/clear', 'v1.admin.SystemConfigController/clearCache')->middleware([[RbacPermissionMiddleware::class, 'system:configs'], [OperationLogMiddleware::class, 'sys_config_cache']]);
            Route::post('configs', 'v1.admin.FinanceStatsController/updateConfig')->middleware([[RbacPermissionMiddleware::class, 'system:configs'], [OperationLogMiddleware::class, 'sys_config']]);
            Route::get('operation-logs', 'v1.admin.FinanceStatsController/operationLogs')->middleware([[RbacPermissionMiddleware::class, 'system:logs']]);

            // 聚水潭 ERP 授权、监控、补推与对账
            Route::post('erp/auth/credentials', 'v1.admin.ErpAdminController/saveAuth')->middleware([[RbacPermissionMiddleware::class, 'erp:config'], [OperationLogMiddleware::class, 'erp_auth']]);
            Route::post('erp/auth/init-token', 'v1.admin.ErpAdminController/initToken')->middleware([[RbacPermissionMiddleware::class, 'erp:config'], [OperationLogMiddleware::class, 'erp_auth']]);
            Route::post('erp/auth/refresh-token', 'v1.admin.ErpAdminController/refreshToken')->middleware([[RbacPermissionMiddleware::class, 'erp:config'], [OperationLogMiddleware::class, 'erp_auth']]);

            // 聚水潭新版 OpenAPI 后台管理中心（jst_driver=openapi，一期正式主通道）
            Route::get('erp/openapi/overview', 'v1.admin.ErpOpenApiAdminController/overview')->middleware([[RbacPermissionMiddleware::class, 'erp:logs']]);
            Route::get('erp/openapi/integrations', 'v1.admin.ErpOpenApiAdminController/listIntegrations')->middleware([[RbacPermissionMiddleware::class, 'erp:config']]);
            Route::put('erp/openapi/integrations', 'v1.admin.ErpOpenApiAdminController/saveIntegration')->middleware([[RbacPermissionMiddleware::class, 'erp:config'], [OperationLogMiddleware::class, 'erp_integration']]);
            Route::put('erp/openapi/credentials', 'v1.admin.ErpOpenApiAdminController/saveCredentials')->middleware([[RbacPermissionMiddleware::class, 'erp:config'], [OperationLogMiddleware::class, 'erp_credentials']]);
            Route::get('erp/openapi/token-status', 'v1.admin.ErpOpenApiAdminController/tokenStatus')->middleware([[RbacPermissionMiddleware::class, 'erp:config']]);
            Route::post('erp/openapi/init-token', 'v1.admin.ErpOpenApiAdminController/initToken')->middleware([[RbacPermissionMiddleware::class, 'erp:config'], [OperationLogMiddleware::class, 'erp_init_token']]);
            Route::post('erp/openapi/test-connection', 'v1.admin.ErpOpenApiAdminController/testConnection')->middleware([[RbacPermissionMiddleware::class, 'erp:config']]);
            Route::get('erp/openapi/warehouse-mappings', 'v1.admin.ErpOpenApiAdminController/listWarehouseMappings')->middleware([[RbacPermissionMiddleware::class, 'erp:mappings']]);
            Route::post('erp/openapi/warehouse-mappings', 'v1.admin.ErpOpenApiAdminController/saveWarehouseMapping')->middleware([[RbacPermissionMiddleware::class, 'erp:mappings'], [OperationLogMiddleware::class, 'erp_wh_map']]);
            Route::get('erp/openapi/sku-mappings', 'v1.admin.ErpOpenApiAdminController/listSkuMappings')->middleware([[RbacPermissionMiddleware::class, 'erp:mappings']]);
            Route::post('erp/openapi/sku-mappings', 'v1.admin.ErpOpenApiAdminController/saveSkuMapping')->middleware([[RbacPermissionMiddleware::class, 'erp:mappings'], [OperationLogMiddleware::class, 'erp_sku_map']]);
            Route::put('erp/openapi/sku-mappings/:id', 'v1.admin.ErpOpenApiAdminController/updateSkuMapping')->middleware([[RbacPermissionMiddleware::class, 'erp:mappings'], [OperationLogMiddleware::class, 'erp_sku_map']]);
            Route::post('erp/openapi/sku-mappings/:id/status', 'v1.admin.ErpOpenApiAdminController/toggleSkuMappingStatus')->middleware([[RbacPermissionMiddleware::class, 'erp:mappings'], [OperationLogMiddleware::class, 'erp_sku_map']]);
            Route::delete('erp/openapi/sku-mappings/:id', 'v1.admin.ErpOpenApiAdminController/deleteSkuMapping')->middleware([[RbacPermissionMiddleware::class, 'erp:mappings'], [OperationLogMiddleware::class, 'erp_sku_map']]);
            Route::get('erp/openapi/logistics-mappings', 'v1.admin.ErpOpenApiAdminController/listLogisticsMappings')->middleware([[RbacPermissionMiddleware::class, 'erp:mappings']]);
            Route::post('erp/openapi/logistics-mappings', 'v1.admin.ErpOpenApiAdminController/saveLogisticsMapping')->middleware([[RbacPermissionMiddleware::class, 'erp:mappings'], [OperationLogMiddleware::class, 'erp_lc_map']]);
            Route::get('erp/openapi/logs', 'v1.admin.ErpOpenApiAdminController/listSyncLogs')->middleware([[RbacPermissionMiddleware::class, 'erp:logs']]);
            Route::get('erp/openapi/webhook-inbox', 'v1.admin.ErpOpenApiAdminController/listWebhookInbox')->middleware([[RbacPermissionMiddleware::class, 'erp:logs']]);
            Route::get('erp/openapi/inventory-snapshots', 'v1.admin.ErpOpenApiAdminController/listInventorySnapshots')->middleware([[RbacPermissionMiddleware::class, 'erp:logs']]);
            Route::get('erp/openapi/tasks', 'v1.admin.ErpOpenApiAdminController/listTasks')->middleware([[RbacPermissionMiddleware::class, 'erp:logs']]);
            Route::get('erp/openapi/tasks/:id', 'v1.admin.ErpOpenApiAdminController/taskDetail')->middleware([[RbacPermissionMiddleware::class, 'erp:logs']]);
            Route::post('erp/openapi/tasks/:id/retry', 'v1.admin.ErpOpenApiAdminController/retryTask')->middleware([[RbacPermissionMiddleware::class, 'erp:orders'], [OperationLogMiddleware::class, 'erp_task_retry']]);
            Route::post('erp/openapi/webhook-inbox/:id/replay', 'v1.admin.ErpOpenApiAdminController/replayWebhook')->middleware([[RbacPermissionMiddleware::class, 'erp:orders'], [OperationLogMiddleware::class, 'erp_webhook_replay']]);
            Route::post('erp/openapi/inventory/sync', 'v1.admin.ErpOpenApiAdminController/triggerInventoryReconcile')->middleware([[RbacPermissionMiddleware::class, 'inventory:sync'], [OperationLogMiddleware::class, 'erp_inv_sync']]);
            Route::post('erp/openapi/outbound/reconcile', 'v1.admin.ErpOpenApiAdminController/triggerOutboundReconcile')->middleware([[RbacPermissionMiddleware::class, 'erp:orders'], [OperationLogMiddleware::class, 'erp_out_reconcile']]);
            Route::get('erp/openapi/alerts', 'v1.admin.ErpOpenApiAdminController/listAlerts')->middleware([[RbacPermissionMiddleware::class, 'erp:logs']]);
            Route::post('erp/openapi/alerts/:id/resolve', 'v1.admin.ErpOpenApiAdminController/resolveAlert')->middleware([[RbacPermissionMiddleware::class, 'erp:orders'], [OperationLogMiddleware::class, 'erp_alert_resolve']]);

            // 聚水潭奇门 ERP 适配运维、SKU映射与异常监控
            // [DISABLED_PHASE1_OPENAPI] Route::get('erp/qimen/health', 'v1.admin.ErpQimenMonitorController/health')->middleware([[RbacPermissionMiddleware::class, 'erp:logs']]);
            // [DISABLED_PHASE1_OPENAPI] Route::get('erp/qimen/alerts', 'v1.admin.ErpQimenMonitorController/alerts')->middleware([[RbacPermissionMiddleware::class, 'erp:logs']]);
            // [DISABLED_PHASE1_OPENAPI] Route::post('erp/qimen/alerts/:id/resolve', 'v1.admin.ErpQimenMonitorController/resolveAlert')->middleware([[RbacPermissionMiddleware::class, 'erp:orders'], [OperationLogMiddleware::class, 'erp_alert_resolve']]);
            // [DISABLED_PHASE1_OPENAPI] Route::post('erp/qimen/sku-mappings', 'v1.admin.ErpQimenMonitorController/saveSkuMapping')->middleware([[RbacPermissionMiddleware::class, 'erp:mappings'], [OperationLogMiddleware::class, 'erp_sku_mapping']]);
            // [DISABLED_PHASE1_OPENAPI] Route::post('erp/qimen/orders/:orderId/retry', 'v1.admin.ErpQimenMonitorController/manualRetryOrder')->middleware([[RbacPermissionMiddleware::class, 'erp:orders'], [OperationLogMiddleware::class, 'erp_order_retry']]);
            Route::get('erp/shops', 'v1.admin.ErpAdminController/queryShops')->middleware([[RbacPermissionMiddleware::class, 'erp:mappings']]);
            Route::get('erp/orders', 'v1.admin.ErpAdminController/listOrderSyncs')->middleware([[RbacPermissionMiddleware::class, 'erp:orders']]);
            Route::post('erp/orders/:orderId/push', 'v1.admin.ErpAdminController/manualPushOrder')->middleware([[RbacPermissionMiddleware::class, 'erp:orders'], [OperationLogMiddleware::class, 'erp_push']]);
            Route::post('erp/after-sales/:afterSaleId/push', 'v1.admin.ErpAdminController/manualPushAfterSale')->middleware([[RbacPermissionMiddleware::class, 'erp:aftersale_retry'], [OperationLogMiddleware::class, 'erp_as_push']]);
            Route::post('erp/inventory/sync', 'v1.admin.ErpAdminController/syncInventory')->middleware([[RbacPermissionMiddleware::class, 'inventory:sync'], [OperationLogMiddleware::class, 'erp_inv_sync']]);
            Route::post('erp/outbound/pull', 'v1.admin.ErpAdminController/pullOutbound')->middleware([[RbacPermissionMiddleware::class, 'erp:orders'], [OperationLogMiddleware::class, 'erp_out_pull']]);
            Route::get('erp/logs', 'v1.admin.ErpAdminController/listApiLogs')->middleware([[RbacPermissionMiddleware::class, 'erp:logs']]);

            // RBAC 系统权限
            Route::get('admins', 'v1.admin.RbacController/listAdmins')->middleware([[RbacPermissionMiddleware::class, 'system:admins']]);
            Route::post('admins', 'v1.admin.RbacController/createAdmin')->middleware([[RbacPermissionMiddleware::class, 'system:admins'], [OperationLogMiddleware::class, 'rbac_admin']]);
            Route::put('admins/:id', 'v1.admin.RbacController/updateAdmin')->middleware([[RbacPermissionMiddleware::class, 'system:admins'], [OperationLogMiddleware::class, 'rbac_admin']]);
            Route::post('admins/:id/reset-password', 'v1.admin.RbacController/resetPassword')->middleware([[RbacPermissionMiddleware::class, 'system:admins'], [OperationLogMiddleware::class, 'rbac_admin']]);
            Route::get('roles', 'v1.admin.RbacController/listRoles')->middleware([[RbacPermissionMiddleware::class, 'system:roles']]);
            Route::post('roles', 'v1.admin.RbacController/createRole')->middleware([[RbacPermissionMiddleware::class, 'system:roles'], [OperationLogMiddleware::class, 'rbac_role']]);
            Route::put('roles/:id', 'v1.admin.RbacController/updateRole')->middleware([[RbacPermissionMiddleware::class, 'system:roles'], [OperationLogMiddleware::class, 'rbac_role']]);
            Route::post('roles/:id/copy', 'v1.admin.RbacController/copyRole')->middleware([[RbacPermissionMiddleware::class, 'system:roles'], [OperationLogMiddleware::class, 'rbac_role']]);
            Route::delete('roles/:id', 'v1.admin.RbacController/deleteRole')->middleware([[RbacPermissionMiddleware::class, 'system:roles'], [OperationLogMiddleware::class, 'rbac_role']]);
            Route::put('roles/:id/permissions', 'v1.admin.RbacController/assignRolePermissions')->middleware([[RbacPermissionMiddleware::class, 'system:roles'], [OperationLogMiddleware::class, 'rbac_role']]);
            Route::get('permissions', 'v1.admin.RbacController/listPermissions')->middleware([[RbacPermissionMiddleware::class, 'system:roles']]);
        })->middleware([[JwtAuthMiddleware::class, 'ADMIN']]);
    });

    // ==================== 第三方异步回调 (CALLBACK) ====================
    Route::group('callback', function (): void {
        Route::post('wechat/pay-notify', 'v1.callback.WechatPayCallbackController/payNotify');
        Route::post('wechat/refund-notify', 'v1.callback.WechatPayCallbackController/refundNotify');
        // 一期正式 OpenAPI 唯一消息推送入口（POST /api/v1/callback/jushuitan/message-push）
        Route::post('jushuitan/message-push', '\\app\\integration\\Jushuitan\\Webhook\\JushuitanMessagePushController@receive')->middleware([[RateLimitMiddleware::class, 120, 60]]);
            // [DISABLED_PHASE1_OPENAPI] Route::post('jushuitan/qimen/outbound', 'v1.callback.JushuitanQimenCallbackController/outboundNotify');
        // [DISABLED_V14_7_LEGACY_BLOCKED] Route::post('jushuitan/message', '\app\integration\Jushuitan\Legacy\JushuitanWebhookController@handle');
    });
});
