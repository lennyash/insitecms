<?php
declare(strict_types=1);

namespace app\service;

use app\model\Category;

class CategoryService
{
    /** 全部分类（含未发布层级），按 sort 排序 */
    public static function all(): array
    {
        return Category::order('sort asc, id asc')->select()->toArray();
    }

    /**
     * 分类 + 各分类下的文章数（后台管理用）
     *
     * 【为什么不能直接用 nav() 那份计数】
     * nav() 只数 status=1 的已发布文章，那是给前台用的口径。
     * 后台看到「某分类 0 篇」时，真实情况可能是这个分类下压着 5 篇草稿——
     * 前台看不见但内容是写了的。这时候显示 0 会让人以为分类空了、
     * 该去删它，实际上内容都在，只是没发布。后台要的是「我一共写了多少」。
     *
     * 顺带把未发布的分类也带出来（不做层级过滤）：
     * 后台要看到全部可管理的分类，缺一个就等于有一栏管不到。
     */
    public static function allWithCounts(): array
    {
        return Category::withCount('articles')
            ->order('sort asc, id asc')
            ->select()
            ->toArray();
    }

    /** 顶栏导航用（附带已发布文章数） */
    public static function nav(): array
    {
        return Category::where('parent_id', 0)
            ->withCount(['articles' => fn($q) => $q->where('status', 1)])
            ->order('sort asc, id asc')
            ->select()->toArray();
    }

    public static function save(array $data, int $id = 0): int
    {
        validate([
            'name' => 'require|max:100',
            'slug' => 'require|max:100|alphaDash',
        ])->check($data);

        // slug 一律小写入库：URL 路径区分大小写是出了名的坑，
        // 后台手输「AI-practice」与用户手输「ai-practice」必须指向同一页面
        $data['slug'] = strtolower(trim((string)$data['slug']));

        // 唯一性预检（LOWER() 比较，兼容大小写敏感的 collation），提前给中文提示
        $taken = Category::whereRaw('LOWER(slug) = ?', [$data['slug']])
            ->where('id', '<>', $id)->find();
        if ($taken) {
            throw new \RuntimeException('URL 别名已被占用（不区分大小写），请换一个');
        }

        if ($id > 0) {
            Category::findOrFail($id)->save($data);
            return $id;
        }
        $cat = new Category();
        $cat->save($data);
        return (int)$cat->id;
    }

    /**
     * 按 slug 查分类（大小写不敏感、首尾空白不敏感）。
     * 先精确匹配走索引，未命中再兜底——
     * 兼容历史上手输大写 slug、带首尾空格的脏数据，无需清洗即可访问。
     */
    public static function findBySlug(string $slug): ?Category
    {
        $slug = trim($slug);
        if ($slug === '') {
            return null;
        }
        $cat = Category::where('slug', $slug)->find();
        if ($cat) {
            return $cat;
        }
        return Category::whereRaw('LOWER(TRIM(slug)) = ?', [strtolower($slug)])->find();
    }

    public static function delete(int $id): bool
    {
        // 保守策略：分类下有文章则拒绝删除
        $count = \app\model\Article::where('category_id', $id)->count();
        if ($count > 0) {
            throw new \RuntimeException('该分类下仍有文章，无法删除');
        }
        return (bool)Category::destroy($id);
    }
}
