<?php

declare(strict_types=1);

namespace app\service\product;

use app\common\exception\BusinessException;
use app\enum\ErrorCode;
use think\facade\Db;

final class CategoryService
{
    public function tree(bool $onlyActive = false): array
    {
        $query = Db::name('categories');
        if ($onlyActive) {
            $query->where('status', 1);
        }
        $rows = $query->order('sort', 'asc')->order('id', 'asc')->select()->toArray();
        return $this->buildTree($rows, 0);
    }

    public function save(array $input, int $id = 0): array
    {
        $now = date('Y-m-d H:i:s');
        $parentId = (int) ($input['parent_id'] ?? 0);
        if ($parentId < 0) {
            throw new BusinessException(ErrorCode::VALIDATION_FAILED, '父级分类 ID 不能为负数');
        }
        if ($id > 0 && $parentId === $id) {
            throw new BusinessException(ErrorCode::VALIDATION_FAILED, '分类父级不能指向自身');
        }
        if ($parentId > 0) {
            $parentRow = Db::name('categories')->where('id', $parentId)->find();
            if (!$parentRow) {
                throw new BusinessException(ErrorCode::NOT_FOUND, "指定的父级分类(#{$parentId})不存在");
            }
            // 沿祖先链向上检测，禁止将后代分类设为父级形成循环引用
            if ($id > 0) {
                $cursor = (int) ($parentRow['parent_id'] ?? 0);
                $visited = [$parentId => true];
                while ($cursor > 0) {
                    if ($cursor === $id) {
                        throw new BusinessException(ErrorCode::VALIDATION_FAILED, '禁止将当前分类的后代设为父级，防止形成循环引用');
                    }
                    if (isset($visited[$cursor])) {
                        throw new BusinessException(ErrorCode::VALIDATION_FAILED, '检测到历史分类树循环引用，请联系管理员修复');
                    }
                    $visited[$cursor] = true;
                    $ancestor = Db::name('categories')->where('id', $cursor)->find();
                    $cursor = $ancestor ? (int) ($ancestor['parent_id'] ?? 0) : 0;
                }
            }
        }
        $data = [
            'parent_id'  => $parentId,
            'name'       => trim((string) $input['name']),
            'icon_url'   => (string) ($input['icon_url'] ?? ''),
            'sort'       => (int) ($input['sort'] ?? 0),
            'status'     => (int) ($input['status'] ?? 1),
            'updated_at' => $now,
        ];

        if ($id > 0) {
            if (!Db::name('categories')->where('id', $id)->find()) {
                throw new BusinessException(ErrorCode::NOT_FOUND, '分类不存在');
            }
            Db::name('categories')->where('id', $id)->update($data);
        } else {
            $data['created_at'] = $now;
            $id = (int) Db::name('categories')->insertGetId($data);
        }

        return (array) Db::name('categories')->where('id', $id)->find();
    }

    /**
     * 启用/停用分类（停用前不影响历史订单数据，仅隐藏前台选品展示）
     */
    public function toggleStatus(int $id, int $status): array
    {
        $row = Db::name('categories')->where('id', $id)->find();
        if (!$row) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '分类不存在');
        }
        $target = $status === 1 ? 1 : 0;
        Db::name('categories')->where('id', $id)->update([
            'status'     => $target,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return (array) Db::name('categories')->where('id', $id)->find();
    }

    /**
     * 安全删除分类：存在子分类或仍关联未归档商品时禁止删除，提示先迁移或改用停用
     */
    public function deleteSafe(int $id): void
    {
        $row = Db::name('categories')->where('id', $id)->find();
        if (!$row) {
            throw new BusinessException(ErrorCode::NOT_FOUND, '分类不存在');
        }

        $childCount = (int) Db::name('categories')->where('parent_id', $id)->count();
        if ($childCount > 0) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, "该分类下存在 {$childCount} 个子分类，禁止删除，请先处理子分类或改用停用");
        }

        $productCount = (int) Db::name('products')
            ->where('category_id', $id)
            ->whereNull('deleted_at')
            ->count();
        if ($productCount > 0) {
            throw new BusinessException(ErrorCode::BAD_REQUEST, "该分类下仍关联 {$productCount} 个商品，禁止删除，请先迁移商品或改用停用");
        }

        Db::name('categories')->where('id', $id)->delete();
    }

    private function buildTree(array $rows, int $parentId): array
    {
        $tree = [];
        foreach ($rows as $row) {
            if ((int) $row['parent_id'] === $parentId) {
                $children = $this->buildTree($rows, (int) $row['id']);
                if (!empty($children)) {
                    $row['children'] = $children;
                }
                $tree[] = $row;
            }
        }
        return $tree;
    }
}
