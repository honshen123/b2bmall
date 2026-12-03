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
        $data = [
            'parent_id'  => (int) ($input['parent_id'] ?? 0),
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
