<?php

declare(strict_types=1);

namespace app\service\cart;

use app\common\Context;
use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use app\service\product\PriceEngineService;
use app\websocket\CartSyncServer;
use think\facade\Db;

/**
 * 总部配货清单协同服务
 * - 规则2: 门店有限度自主调整（仅可增减已有商品数量、删除已有商品；禁止新增清单外商品、禁止改价与SKU；强校验MOQ/整箱/库存并同步H5留痕）
 * - 规则9: 缺货商品禁止结算，允许总部替换商品后递增 version 并通知门店重新确认方可结算
 */
final class PickingListService
{
    /**
     * H5 总部配货员提交当日配货清单（从目标门店购物车生成并锁定版本）
     */
    public function submitFromCart(int $storeId, array $input): array
    {
        $store = Db::name('stores')->where('id', $storeId)->whereNull('deleted_at')->find();
        if (!$store || (int) $store['status'] !== 1 || (int) $store['audit_status'] !== 1) {
            throw new BusinessException(ErrorCode::STORE_NOT_AUDITED, '目标门店未审核通过或已停用');
        }
        $warehouseId = max(1, (int) $store['default_warehouse_id']);
        $pickingDate = (string) ($input['picking_date'] ?? date('Y-m-d'));
        $remark = (string) ($input['remark'] ?? '');
        $selectedIds = array_values(array_filter(array_map('intval', (array) ($input['cart_item_ids'] ?? []))));
        $now = date('Y-m-d H:i:s');

        $pickingId = Db::transaction(function () use ($storeId, $warehouseId, $pickingDate, $remark, $selectedIds, $input, $now): int {
            $query = Db::name('cart_items')
                ->where('store_id', $storeId)
                ->where('status', 1);
            if (!empty($selectedIds)) {
                $query->whereIn('id', $selectedIds);
            } else {
                $query->where('is_checked', 1);
            }
            $cartRows = $query->lock(true)->select()->toArray();
            if (empty($cartRows)) {
                throw new BusinessException(ErrorCode::BAD_REQUEST, '当前门店购物车中无待提交的配货商品');
            }

            $skuIds = array_column($cartRows, 'sku_id');
            $skus = Db::name('product_skus')->whereIn('id', $skuIds)->column('*', 'id');
            $priceEngine = new PriceEngineService();
            $priceMap = $priceEngine->resolveSkuPrices($storeId, $skuIds);
            $stockRows = Db::name('sku_stocks')
                ->where('warehouse_id', $warehouseId)
                ->whereIn('sku_id', $skuIds)
                ->lock(true)
                ->select()
                ->toArray();
            $stockMap = [];
            foreach ($stockRows as $sr) {
                $stockMap[(int) $sr['sku_id']] = (int) $sr['available_qty'];
            }

            $pickingNo = 'PK' . date('YmdHis') . strtoupper(bin2hex(random_bytes(3)));
            $pickingListId = (int) Db::name('picking_lists')->insertGetId([
                'picking_no'            => $pickingNo,
                'store_id'              => $storeId,
                'picking_date'          => $pickingDate,
                'version'               => 1,
                'status'                => 'SUBMITTED',
                'allow_store_adjust'    => 1,
                'has_out_of_stock'      => 0,
                'need_reconfirm'        => 0,
                'total_sku_count'       => 0,
                'total_qty'             => 0,
                'total_amount'          => '0.00',
                'remark'                => $remark,
                'created_by_admin_id'   => Context::actorId(),
                'submitted_by_admin_id' => Context::actorId(),
                'submitted_at'          => $now,
                'created_at'            => $now,
                'updated_at'            => $now,
            ]);

            $hasOos = 0;
            $totalQty = 0;
            $totalAmount = '0.00';

            foreach ($cartRows as $row) {
                $skuId = (int) $row['sku_id'];
                $qty = (int) $row['qty'];
                $sku = $skus[$skuId] ?? null;
                if (!$sku) {
                    throw new BusinessException(ErrorCode::NOT_FOUND, "SKU({$skuId})不存在");
                }
                $priceEngine->validatePurchaseRule($sku, $qty);

                $unitPrice = $priceMap[$skuId]['unit_price'] ?? number_format((float) $sku['wholesale_price'], 2, '.', '');
                $avail = (int) ($stockMap[$skuId] ?? 0);
                $allowOosWarning = !empty($input['allow_oos_warning']);
                $itemStatus = $avail < $qty ? 'OUT_OF_STOCK' : 'NORMAL';
                if ($itemStatus === 'OUT_OF_STOCK') {
                    if (!$allowOosWarning) {
                        throw new BusinessException(
                            ErrorCode::STOCK_NOT_ENOUGH,
                            sprintf('SKU(%d)当前可配库存仅剩 %d，低于配货数量 %d，已阻止发布', $skuId, $avail, $qty)
                        );
                    }
                    $hasOos = 1;
                }

                Db::name('picking_list_items')->insert([
                    'picking_list_id'             => $pickingListId,
                    'store_id'                    => $storeId,
                    'product_id'                  => (int) $row['product_id'],
                    'sku_id'                      => $skuId,
                    'item_status'                 => $itemStatus,
                    'hq_original_qty'             => $qty,
                    'current_qty'                 => $qty,
                    'unit_price_snapshot'         => $unitPrice,
                    'min_order_qty_snapshot'      => (int) $sku['min_order_qty'],
                    'case_pack_qty_snapshot'      => (int) $sku['case_pack_qty'],
                    'is_whole_case_only_snapshot' => (int) $sku['is_whole_case_only'],
                    'is_removed_by_store'         => 0,
                    'created_at'                  => $now,
                    'updated_at'                  => $now,
                ]);

                $totalQty += $qty;
                $subtotal = PriceEngineService::mulAmount($unitPrice, $qty);
                $totalAmount = function_exists('bcadd') ? bcadd($totalAmount, $subtotal, 2) : number_format((float) $totalAmount + (float) $subtotal, 2, '.', '');

                $this->logChange($storeId, $pickingListId, $skuId, 0, 'SUBMIT', 0, $qty, 1, '总部提交当日配货清单');
            }

            Db::name('picking_lists')->where('id', $pickingListId)->update([
                'status'           => $hasOos === 1 ? 'OUT_OF_STOCK_PENDING' : 'SUBMITTED',
                'has_out_of_stock' => $hasOos,
                'total_sku_count'  => count($cartRows),
                'total_qty'        => $totalQty,
                'total_amount'     => $totalAmount,
                'updated_at'       => $now,
            ]);

            // 将已提交的购物车明细标记为已转配货单
            Db::name('cart_items')->whereIn('id', array_column($cartRows, 'id'))->update([
                'status'     => 2,
                'updated_at' => $now,
            ]);

            return $pickingListId;
        });

        (new CartService())->invalidateCache($storeId);
        $detail = $this->detail($storeId, $pickingId);

        CartSyncServer::publishToStore($storeId, 'picking.submitted', [
            'picking_list_id'  => $pickingId,
            'picking_no'       => $detail['picking_list']['picking_no'],
            'version'          => (int) $detail['picking_list']['version'],
            'has_out_of_stock' => (int) $detail['picking_list']['has_out_of_stock'],
            'operator_name'    => Context::actorName(),
        ]);

        return $detail;
    }

    public function listByStore(int $storeId, array $filters, int $page, int $pageSize): array
    {
        $query = Db::name('picking_lists')->where('store_id', $storeId);
        if (!empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        $total = (int) (clone $query)->count();
        $list = $query->order('id', 'desc')->page($page, $pageSize)->select()->toArray();
        return ['list' => $list, 'total' => $total];
    }

    public function detail(int $storeId, int $pickingListId): array
    {
        $list = Db::name('picking_lists')
            ->where('id', $pickingListId)
            ->where('store_id', $storeId)
            ->find();
        if (!$list) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '配货清单不存在');
        }

        $warehouseId = max(1, (int) Db::name('stores')->where('id', $storeId)->value('default_warehouse_id', 1));
        $items = Db::name('picking_list_items')
            ->alias('pli')
            ->join('product_skus sku', 'sku.id = pli.sku_id')
            ->join('products p', 'p.id = pli.product_id')
            ->where('pli.picking_list_id', $pickingListId)
            ->where('pli.store_id', $storeId)
            ->field('pli.*, p.name AS product_name, p.main_image, sku.sku_code, sku.spec_name, sku.image_url AS sku_image')
            ->order('pli.id', 'asc')
            ->select()
            ->toArray();

        $skuIds = array_column($items, 'sku_id');
        $stockMap = empty($skuIds) ? [] : Db::name('sku_stocks')
            ->where('warehouse_id', $warehouseId)
            ->whereIn('sku_id', $skuIds)
            ->column('available_qty', 'sku_id');

        foreach ($items as &$item) {
            $avail = (int) ($stockMap[(int) $item['sku_id']] ?? 0);
            $item['available_qty'] = $avail;
            $item['subtotal_amount'] = PriceEngineService::mulAmount((string) $item['unit_price_snapshot'], (int) $item['current_qty']);
        }
        unset($item);

        $logs = Db::name('picking_change_logs')
            ->where('picking_list_id', $pickingListId)
            ->where('store_id', $storeId)
            ->order('id', 'desc')
            ->limit(50)
            ->select()
            ->toArray();

        return [
            'picking_list' => $list,
            'items'        => $items,
            'change_logs'  => $logs,
        ];
    }

    /**
     * 门店有限度自主调整已有商品数量（禁止新增外品/改价/改SKU，强校验MOQ/整箱/库存并同步H5）
     */
    public function storeAdjustItemQty(int $storeId, int $pickingListId, int $itemId, int $newQty, int $expectedVersion): array
    {
        $warehouseId = max(1, (int) Db::name('stores')->where('id', $storeId)->value('default_warehouse_id', 1));

        Db::transaction(function () use ($storeId, $warehouseId, $pickingListId, $itemId, $newQty, $expectedVersion): void {
            $list = $this->lockEditableList($storeId, $pickingListId, $expectedVersion);

            $item = Db::name('picking_list_items')
                ->where('id', $itemId)
                ->where('picking_list_id', $pickingListId)
                ->where('store_id', $storeId)
                ->where('is_removed_by_store', 0)
                ->lock(true)
                ->find();

            if (!$item || in_array($item['item_status'], ['REPLACED_OUT'], true)) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '配货明细不存在或已被替换作废');
            }

            $sku = Db::name('product_skus')->where('id', (int) $item['sku_id'])->find();
            if (!$sku) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '商品SKU不存在');
            }

            (new PriceEngineService())->validatePurchaseRule((array) $sku, $newQty);

            $avail = (int) Db::name('sku_stocks')
                ->where('warehouse_id', $warehouseId)
                ->where('sku_id', (int) $item['sku_id'])
                ->value('available_qty', 0);

            if ($avail < $newQty) {
                throw new BusinessException(
                    ErrorCode::STOCK_INSUFFICIENT,
                    "{$sku['spec_name']} 实时可售库存不足(仅剩 {$avail}，请求 {$newQty})"
                );
            }

            $beforeQty = (int) $item['current_qty'];
            $newVersion = (int) $list['version'] + 1;
            $now = date('Y-m-d H:i:s');

            Db::name('picking_list_items')->where('id', $itemId)->update([
                'current_qty' => $newQty,
                'item_status' => $item['item_status'] === 'OUT_OF_STOCK' ? 'NORMAL' : $item['item_status'],
                'updated_at'  => $now,
            ]);

            $this->recalculateListTotals($pickingListId, $newVersion);
            $action = $newQty >= $beforeQty ? 'INC' : 'DEC';
            $this->logChange($storeId, $pickingListId, (int) $item['sku_id'], 0, $action, $beforeQty, $newQty, $newVersion, '门店有限度调整配货数量');
        });

        $detail = $this->detail($storeId, $pickingListId);
        CartSyncServer::publishToStore($storeId, 'picking.adjusted', [
            'picking_list_id'   => $pickingListId,
            'version'           => (int) $detail['picking_list']['version'],
            'operator_terminal' => 'MINIAPP',
            'operator_name'     => Context::actorName(),
        ]);

        return $detail;
    }

    /**
     * 门店删除总部配货清单中的某已有商品
     */
    public function storeRemoveItem(int $storeId, int $pickingListId, int $itemId, int $expectedVersion): array
    {
        Db::transaction(function () use ($storeId, $pickingListId, $itemId, $expectedVersion): void {
            $list = $this->lockEditableList($storeId, $pickingListId, $expectedVersion);

            $item = Db::name('picking_list_items')
                ->where('id', $itemId)
                ->where('picking_list_id', $pickingListId)
                ->where('store_id', $storeId)
                ->where('is_removed_by_store', 0)
                ->lock(true)
                ->find();

            if (!$item) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '配货明细不存在或已删除');
            }

            $newVersion = (int) $list['version'] + 1;
            Db::name('picking_list_items')->where('id', $itemId)->update([
                'is_removed_by_store' => 1,
                'updated_at'          => date('Y-m-d H:i:s'),
            ]);

            $this->recalculateListTotals($pickingListId, $newVersion);
            $this->logChange($storeId, $pickingListId, (int) $item['sku_id'], 0, 'REMOVE', (int) $item['current_qty'], 0, $newVersion, '门店从配货清单移除商品');
        });

        $detail = $this->detail($storeId, $pickingListId);
        CartSyncServer::publishToStore($storeId, 'picking.adjusted', [
            'picking_list_id'   => $pickingListId,
            'version'           => (int) $detail['picking_list']['version'],
            'operator_terminal' => 'MINIAPP',
            'operator_name'     => Context::actorName(),
        ]);

        return $detail;
    }

    /**
     * 规则9：总部替换配货清单中的缺货商品 -> 递增版本号 -> 置为待门店重新确认
     */
    public function hqReplaceOutOfStockItem(
        int $storeId,
        int $pickingListId,
        int $itemId,
        int $newSkuId,
        int $newQty,
        string $replaceReason,
        int $expectedVersion
    ): array {
        $warehouseId = max(1, (int) Db::name('stores')->where('id', $storeId)->value('default_warehouse_id', 1));

        Db::transaction(function () use ($storeId, $warehouseId, $pickingListId, $itemId, $newSkuId, $newQty, $replaceReason, $expectedVersion): void {
            $list = $this->lockEditableList($storeId, $pickingListId, $expectedVersion);

            $oldItem = Db::name('picking_list_items')
                ->where('id', $itemId)
                ->where('picking_list_id', $pickingListId)
                ->where('store_id', $storeId)
                ->lock(true)
                ->find();

            if (!$oldItem || $oldItem['item_status'] === 'REPLACED_OUT') {
                throw new BusinessException(ErrorCode::NOT_FOUND, '待替换的原明细不存在或已替换');
            }

            $newSku = Db::name('product_skus')
                ->alias('sku')
                ->join('products p', 'p.id = sku.product_id')
                ->where('sku.id', $newSkuId)
                ->whereNull('sku.deleted_at')
                ->where('sku.status', 1)
                ->where('p.status', 1)
                ->field('sku.*')
                ->find();

            if (!$newSku) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '替代商品SKU不存在或已下架');
            }

            $priceEngine = new PriceEngineService();
            $priceEngine->validatePurchaseRule((array) $newSku, $newQty);

            $avail = (int) Db::name('sku_stocks')
                ->where('warehouse_id', $warehouseId)
                ->where('sku_id', $newSkuId)
                ->value('available_qty', 0);

            if ($avail < $newQty) {
                throw new BusinessException(ErrorCode::STOCK_INSUFFICIENT, "替代商品可售库存不足(仅剩 {$avail})");
            }

            $priceMap = $priceEngine->resolveSkuPrices($storeId, [$newSkuId]);
            $unitPrice = $priceMap[$newSkuId]['unit_price'] ?? number_format((float) $newSku['wholesale_price'], 2, '.', '');
            $now = date('Y-m-d H:i:s');

            // 1. 原缺货明细置为 REPLACED_OUT
            Db::name('picking_list_items')->where('id', $itemId)->update([
                'item_status' => 'REPLACED_OUT',
                'updated_at'  => $now,
            ]);

            // 2. 插入替换后的新明细 REPLACED_IN
            Db::name('picking_list_items')->insert([
                'picking_list_id'             => $pickingListId,
                'store_id'                    => $storeId,
                'product_id'                  => (int) $newSku['product_id'],
                'sku_id'                      => $newSkuId,
                'item_status'                 => 'REPLACED_IN',
                'replaced_from_item_id'       => $itemId,
                'replaced_from_sku_id'        => (int) $oldItem['sku_id'],
                'replace_reason'              => $replaceReason,
                'hq_original_qty'             => $newQty,
                'current_qty'                 => $newQty,
                'unit_price_snapshot'         => $unitPrice,
                'min_order_qty_snapshot'      => (int) $newSku['min_order_qty'],
                'case_pack_qty_snapshot'      => (int) $newSku['case_pack_qty'],
                'is_whole_case_only_snapshot' => (int) $newSku['is_whole_case_only'],
                'is_removed_by_store'         => 0,
                'created_at'                  => $now,
                'updated_at'                  => $now,
            ]);

            $newVersion = (int) $list['version'] + 1;
            $this->recalculateListTotals($pickingListId, $newVersion, true);
            $this->logChange(
                $storeId,
                $pickingListId,
                (int) $oldItem['sku_id'],
                $newSkuId,
                'HQ_REPLACE',
                (int) $oldItem['current_qty'],
                $newQty,
                $newVersion,
                "总部替换缺货商品: {$replaceReason}"
            );
        });

        $detail = $this->detail($storeId, $pickingListId);
        CartSyncServer::publishToStore($storeId, 'picking.replaced', [
            'picking_list_id' => $pickingListId,
            'version'         => (int) $detail['picking_list']['version'],
            'need_reconfirm'  => 1,
            'replace_reason'  => $replaceReason,
            'operator_name'   => Context::actorName(),
        ]);

        return $detail;
    }

    /**
     * 规则9：门店重新确认总部替换后的配货清单（确认后方可进入订单结算）
     */
    public function storeConfirmReplacement(int $storeId, int $pickingListId, int $expectedVersion): array
    {
        $warehouseId = max(1, (int) Db::name('stores')->where('id', $storeId)->value('default_warehouse_id', 1));

        Db::transaction(function () use ($storeId, $warehouseId, $pickingListId, $expectedVersion): void {
            $list = $this->lockEditableList($storeId, $pickingListId, $expectedVersion);
            if ((int) $list['has_out_of_stock'] === 1) {
                throw new BusinessException(ErrorCode::PICKING_HAS_OUT_OF_STOCK, '清单仍有未处理的缺货商品，暂不可确认');
            }

            // 再次实时校验所有有效行库存均充足
            $activeItems = Db::name('picking_list_items')
                ->where('picking_list_id', $pickingListId)
                ->where('is_removed_by_store', 0)
                ->whereIn('item_status', ['NORMAL', 'REPLACED_IN'])
                ->select()
                ->toArray();

            foreach ($activeItems as $it) {
                $avail = (int) Db::name('sku_stocks')
                    ->where('warehouse_id', $warehouseId)
                    ->where('sku_id', (int) $it['sku_id'])
                    ->value('available_qty', 0);
                if ($avail < (int) $it['current_qty']) {
                    throw new BusinessException(ErrorCode::STOCK_INSUFFICIENT, "SKU#{$it['sku_id']} 库存不足，请刷新或联系总部替换");
                }
            }

            $newVersion = (int) $list['version'] + 1;
            $now = date('Y-m-d H:i:s');
            Db::name('picking_lists')->where('id', $pickingListId)->update([
                'status'                 => 'SUBMITTED',
                'need_reconfirm'         => 0,
                'reconfirmed_by_user_id' => Context::actorId(),
                'reconfirmed_at'         => $now,
                'version'                => $newVersion,
                'updated_at'             => $now,
            ]);

            $this->logChange($storeId, $pickingListId, 0, 0, 'STORE_RECONFIRM', 0, 0, $newVersion, '门店已重新确认总部替换后的配货清单');
        });

        $detail = $this->detail($storeId, $pickingListId);
        CartSyncServer::publishToStore($storeId, 'picking.reconfirmed', [
            'picking_list_id' => $pickingListId,
            'version'         => (int) $detail['picking_list']['version'],
            'operator_name'   => Context::actorName(),
        ]);

        return $detail;
    }

    /**
     * 供阶段八订单结算调用：严格校验配货清单准入条件（防缺货结算、防未重确认、防重复结算）
     */
    public function assertReadyForCheckout(int $storeId, int $pickingListId, int $expectedVersion): array
    {
        $list = Db::name('picking_lists')
            ->where('id', $pickingListId)
            ->where('store_id', $storeId)
            ->lock(true)
            ->find();

        if (!$list) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '配货清单不存在');
        }
        if ((int) $list['converted_order_id'] > 0 || $list['status'] === 'CONVERTED') {
            throw new BusinessException(ErrorCode::DUPLICATE_REQUEST, '该配货清单已转正式订单，禁止重复结算');
        }
        if ((int) $list['version'] !== $expectedVersion) {
            throw new BusinessException(ErrorCode::PICKING_VERSION_CONFLICT);
        }
        if ((int) $list['has_out_of_stock'] === 1 || $list['status'] === 'OUT_OF_STOCK_PENDING') {
            throw new BusinessException(ErrorCode::PICKING_HAS_OUT_OF_STOCK);
        }
        if ((int) $list['need_reconfirm'] === 1 || $list['status'] === 'REPLACED_WAIT_CONFIRM') {
            throw new BusinessException(ErrorCode::PICKING_NEED_RECONFIRM);
        }

        return (array) $list;
    }

    private function lockEditableList(int $storeId, int $pickingListId, int $expectedVersion): array
    {
        $list = Db::name('picking_lists')
            ->where('id', $pickingListId)
            ->where('store_id', $storeId)
            ->lock(true)
            ->find();

        if (!$list) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '配货清单不存在');
        }
        if (in_array($list['status'], ['CONVERTED', 'VOIDED'], true)) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, '该配货清单已锁定或已作废，不可修改');
        }
        if ((int) $list['version'] !== $expectedVersion) {
            throw new BusinessException(ErrorCode::PICKING_VERSION_CONFLICT);
        }

        return (array) $list;
    }

    private function recalculateListTotals(int $pickingListId, int $newVersion, bool $markReplacedWaitConfirm = false): void
    {
        $items = Db::name('picking_list_items')
            ->where('picking_list_id', $pickingListId)
            ->where('is_removed_by_store', 0)
            ->where('item_status', '<>', 'REPLACED_OUT')
            ->select()
            ->toArray();

        $totalQty = 0;
        $totalAmount = '0.00';
        $hasOos = 0;

        foreach ($items as $it) {
            if ($it['item_status'] === 'OUT_OF_STOCK') {
                $hasOos = 1;
            }
            $totalQty += (int) $it['current_qty'];
            $sub = PriceEngineService::mulAmount((string) $it['unit_price_snapshot'], (int) $it['current_qty']);
            $totalAmount = function_exists('bcadd') ? bcadd($totalAmount, $sub, 2) : number_format((float) $totalAmount + (float) $sub, 2, '.', '');
        }

        $update = [
            'version'          => $newVersion,
            'has_out_of_stock' => $hasOos,
            'total_sku_count'  => count($items),
            'total_qty'        => $totalQty,
            'total_amount'     => $totalAmount,
            'updated_at'       => date('Y-m-d H:i:s'),
        ];

        if ($hasOos === 1) {
            $update['status'] = 'OUT_OF_STOCK_PENDING';
        } elseif ($markReplacedWaitConfirm) {
            $update['status'] = 'REPLACED_WAIT_CONFIRM';
            $update['need_reconfirm'] = 1;
        } else {
            $update['status'] = 'SUBMITTED';
        }

        Db::name('picking_lists')->where('id', $pickingListId)->update($update);
    }

    private function logChange(
        int $storeId,
        int $pickingListId,
        int $skuId,
        int $relatedSkuId,
        string $action,
        int $beforeQty,
        int $afterQty,
        int $version,
        string $remark
    ): void {
        Db::name('picking_change_logs')->insert([
            'store_id'          => $storeId,
            'picking_list_id'   => $pickingListId,
            'sku_id'            => $skuId,
            'related_sku_id'    => $relatedSkuId,
            'action_type'       => $action,
            'before_qty'        => $beforeQty,
            'after_qty'         => $afterQty,
            'list_version'      => $version,
            'operator_terminal' => Context::terminal() ?: 'SYSTEM',
            'operator_type'     => Context::actorType() ?: 'SYSTEM',
            'operator_id'       => Context::actorId(),
            'operator_name'     => Context::actorName(),
            'remark'            => $remark,
            'created_at'        => date('Y-m-d H:i:s'),
        ]);
    }

    public function hqWithdrawPickingList(int $storeId, int $pickingListId, int $expectedVersion, string $reason = '总部撤回重新配货'): array
    {
        return Db::transaction(function () use ($storeId, $pickingListId, $expectedVersion, $reason): array {
            $list = $this->lockEditableList($storeId, $pickingListId, $expectedVersion);
            $status = strtoupper((string) ($list['status'] ?? ''));
            if (in_array($status, ['CONVERTED', 'PAID', 'COMPLETED', 'CANCELLED', 'CLOSED'], true)) {
                throw new \app\common\BusinessException('当前配货单状态不可撤回', 40009);
            }
            $newVersion = (int) $list['version'] + 1;
            $now = date('Y-m-d H:i:s');
            Db::name('picking_lists')->where('id', $pickingListId)->update([
                'status'     => 'CANCELLED',
                'version'    => $newVersion,
                'remark'     => trim($reason) !== '' ? trim($reason) : (string) ($list['remark'] ?? ''),
                'updated_at' => $now,
            ]);
            $this->logChange($pickingListId, $storeId, 'HQ_WITHDRAW', $newVersion, [
                'reason' => trim($reason) !== '' ? trim($reason) : '总部撤回重新配货',
            ]);
            return $this->detail($storeId, $pickingListId);
        });
    }

    public function listLogs(int $storeId, int $pickingListId): array
    {
        $list = Db::name('picking_lists')->where('id', $pickingListId)->where('store_id', $storeId)->find();
        if (!$list) {
            throw new \app\common\BusinessException('配货单不存在或无权访问', 40401);
        }
        return Db::name('picking_list_logs')
            ->where('picking_list_id', $pickingListId)
            ->where('store_id', $storeId)
            ->order('id', 'desc')
            ->limit(50)
            ->select()
            ->toArray();
    }
}
