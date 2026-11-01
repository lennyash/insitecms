<?php
declare(strict_types=1);

namespace app\service;

use app\model\Page;

/**
 * 单页业务层（关于我们、联系方式等固定页面）
 * 页面没有发布状态：编辑保存即前台生效（内容少、误操作成本低，
 * 需要审阅流程的场景用草稿先不保存即可）。
 */
class PageService
{
    /** 全部页面（按 sort 排序），后台用 */
    public static function all(): array
    {
        return Page::order('sort asc, id asc')->select()->toArray();
    }

    /**
     * 按 slug 取页面（大小写不敏感、首尾空白不敏感）。
     * 先精确匹配走索引，未命中再兜底——兼容历史脏数据。
     */
    public static function findBySlug(string $slug): ?Page
    {
        $slug = trim($slug);
        if ($slug === '') {
            return null;
        }
        $page = Page::where('slug', $slug)->find();
        if ($page) {
            return $page;
        }
        return Page::whereRaw('LOWER(TRIM(slug)) = ?', [strtolower($slug)])->find();
    }

    /** 页面是否存在（导航菜单渲染前检查，避免链接 404） */
    public static function exists(string $slug): bool
    {
        return self::findBySlug($slug) !== null;
    }

    /** 后台：按 id 取（编辑页用） */
    public static function findById(int $id): ?Page
    {
        return Page::find($id);
    }

    /** 保存（新建或更新）。数据校验在此层完成 */
    public static function save(array $data, int $id = 0): int
    {
        $rules = [
            'title' => 'require|max:200',
            'slug'  => 'require|max:100|alphaDash',
        ];
        validate($rules)->check($data);

        // 与文章分类/文章/产品一致：slug 一律小写入库
        $data['slug'] = strtolower(trim((string)$data['slug']));

        // 唯一性预检（LOWER() 比较）
        $taken = Page::whereRaw('LOWER(slug) = ?', [$data['slug']])
            ->where('id', '<>', $id)->find();
        if ($taken) {
            throw new \RuntimeException('URL 别名已被其他页面占用（不区分大小写），请换一个');
        }

        if ($id > 0) {
            Page::findOrFail($id)->save($data);
            return $id;
        }
        $page = new Page();
        $page->save($data);
        return (int)$page->id;
    }

    /** 删除 */
    public static function delete(int $id): bool
    {
        return (bool)Page::destroy($id);
    }
}
