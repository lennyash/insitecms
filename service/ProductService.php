<?php
declare(strict_types=1);

namespace app\service;

use app\model\Product;
use app\model\ProductCategory;

/**
 * 产品业务层 —— 前台/后台/API 共用
 * 规则：参数进、数据出；不出现 Request，不返回 view
 *
 * 与文章保持同一套约定：
 * - 前台可见性靠查询层过滤（status=1 且发布时间已到），零 cron
 * - slug 一律小写入库、LOWER() 唯一性预检、大小写不敏感兜底
 */
class ProductService
{
    /** 列表页取字段（避开大字段 content/gallery/specs） */
    public const LIST_FIELD = 'id,cat,name,slug,summary,cover,model_no,price,status,is_top,sort,views,published_at,created_at';

    /**
     * 前台可见性查询：已发布且发布时间已到。
     * now 取 PHP 侧时间，避开 MySQL 服务器时区偏差（与 ArticleService 一致）。
     */
    public static function visibleQuery()
    {
        $now = date('Y-m-d H:i:s');
        return Product::where('status', 1)
            ->where(fn($q) => $q->whereNull('published_at')->whereOr('published_at', '<=', $now));
    }

    /** 分页列表（已发布且发布时间已到），cat 为空取全部 */
    public static function publishedList(int $page = 1, int $limit = 12, string $cat = ''): array
    {
        // 注意：这里用 ->field() 而不是模型的 scopeListField()——
        // think-orm 的静态转发 Model::where() 落到 think\db\Query，Query 的 __call 不解析 scope
        $query = self::visibleQuery()->field(self::LIST_FIELD)
            ->order('is_top desc, sort desc, published_at desc');
        if ($cat !== '') {
            $query->where('cat', $cat);
        }
        $paginator = $query->paginate(['list_rows' => $limit, 'page' => $page]);
        return ['list' => $paginator->items(), 'total' => $paginator->total(), 'page' => $page, 'limit' => $limit];
    }

    /** 已发布产品总数（不含定时中） */
    public static function publishedCount(): int
    {
        return (int)self::visibleQuery()->count();
    }

    /** 按 slug 取详情（仅已发布且发布时间已到，大小写不敏感、首尾空白不敏感） */
    public static function publishedDetail(string $slug): ?Product
    {
        $slug = trim($slug);
        $product = self::visibleQuery()->where('slug', $slug)->find();
        if (!$product) {
            // 兜底：历史上手输大写 slug、带首尾空格的脏数据（仅兜底路径付出索引代价）
            $product = self::visibleQuery()
                ->whereRaw('LOWER(TRIM(slug)) = ?', [strtolower($slug)])
                ->find();
        }
        if ($product) {
            // 浏览量 +1（低频写入，可接受）
            Product::where('id', $product->id)->inc('views')->update();
        }
        return $product;
    }

    /**
     * 上一款 / 下一款产品：按发布时间前后取邻接项（与 ArticleService::neighbors 同约定）
     * @return array{prev:?array,next:?array}
     */
    public static function neighbors(Product $product): array
    {
        $field = 'id,name,slug,published_at';
        $prev = self::visibleQuery()
            ->where('published_at', '<', $product->published_at)
            ->order('published_at desc')
            ->field($field)->find();
        $next = self::visibleQuery()
            ->where('published_at', '>', $product->published_at)
            ->order('published_at asc')
            ->field($field)->find();
        return ['prev' => $prev?->toArray(), 'next' => $next?->toArray()];
    }

    /** 相关产品：优先同分类，不足时用最新产品补齐 */
    public static function related(Product $product, int $limit = 4): array
    {
        $field = 'id,cat,name,slug,cover,model_no';
        $list = self::visibleQuery()->where('cat', $product->cat)
            ->where('id', '<>', $product->id)
            ->order('is_top desc, sort desc, published_at desc')
            ->limit($limit)
            ->field($field)->select()->toArray();
        if (count($list) < $limit) {
            $exclude = array_merge([$product->id], array_column($list, 'id'));
            $more = self::visibleQuery()
                ->whereNotIn('id', $exclude)
                ->order('is_top desc, sort desc, published_at desc')
                ->limit($limit - count($list))
                ->field($field)->select()->toArray();
            $list = array_merge($list, $more);
        }
        return $list;
    }

    /**
     * 产品分类导航（列表页 tab / 页脚用）：已发布产品按分类聚合，附带数量。
     *
     * 排序与展示与否听 product_categories 表的（sort / is_show）：
     * 想让「即将上线」这类零产品分类也占个位、想让某个分类临时从前台消失，
     * 都只需要动分类表，不必碰产品数据。
     * 未登记的历史分类仍会出现在末尾——老数据不该因为没补登记就消失。
     *
     * 用显式 foreach组装而非 column('cat, COUNT(*) AS cnt', 'cat')——
     * 后者对聚合表达式的支持依赖数据库方言，SQLite/MySQL 行为不一致。
     *
     * @return array<string,int> 分类名 => 已发布产品数
     */
    public static function catNav(): array
    {
        $rows = Product::where('status', 1)
            ->where(fn($q) => $q->whereNull('published_at')->whereOr('published_at', '<=', date('Y-m-d H:i:s')))
            ->group('cat')
            ->field('cat, COUNT(*) AS cnt')
            ->select();

        $cntMap = [];
        foreach ($rows as $row) {
            $name = (string)$row->cat;
            if ($name !== '') {
                $cntMap[$name] = (int)$row->cnt;
            }
        }
        if ($cntMap === []) {
            return [];
        }

        // 已登记分类：按分类表 sort 排序；is_show=0 或零产品的不进导航
        // 分类表不存在时 registeredRows() 返回空数组，这里自动退化成
        // 「全部按名称自然序排」，前台照样能用
        $ordered = [];
        foreach (ProductCategoryService::registeredRows() as $cat) {
            $name = (string)$cat['name'];
            $cnt  = (int)($cntMap[$name] ?? 0);
            unset($cntMap[$name]);
            if ((int)$cat['is_show'] === 0 || $cnt === 0) {
                continue;
            }
            $ordered[$name] = $cnt;
        }

        // 未登记的历史分类：按名称自然序补在末尾，绝不静默丢弃
        $rest = array_keys($cntMap);
        if ($rest !== []) {
            sort($rest, SORT_NATURAL | SORT_FLAG_CASE);
            foreach ($rest as $name) {
                $ordered[$name] = (int)$cntMap[$name];
            }
        }
        return $ordered;
    }

    /** 后台：全量分类名列表（含未登记的历史分类，供编辑表单下拉） */
    public static function allCats(): array
    {
        return ProductCategoryService::names();
    }

    /** 后台：全量分页（含草稿） */
    public static function adminList(int $page = 1, int $limit = 15, string $keyword = ''): array
    {
        $query = Product::order('id desc');
        if ($keyword !== '') {
            $query->whereLike('name', "%{$keyword}%");
        }
        $paginator = $query->paginate(['list_rows' => $limit, 'page' => $page]);
        return ['list' => $paginator->items(), 'total' => $paginator->total()];
    }

    /** 后台：按 id 取（含草稿） */
    public static function findById(int $id): ?Product
    {
        return Product::find($id);
    }

    /** 保存（新建或更新）。数据校验在此层完成 */
    public static function save(array $data, int $id = 0): int
    {
        $rules = [
            'name' => 'require|max:200',
            'slug' => 'require|max:200|alphaDash',
            'cat'  => 'max:100',
        ];
        validate($rules)->check($data);

        // 与文章分类/文章一致：slug 一律小写入库，杜绝 URL 大小写歧义
        $data['slug'] = strtolower(trim((string)$data['slug']));

        // 唯一性预检（LOWER() 比较，兼容大小写敏感的 collation）
        $taken = Product::whereRaw('LOWER(slug) = ?', [$data['slug']])
            ->where('id', '<>', $id)->find();
        if ($taken) {
            throw new \RuntimeException('URL 别名已被其他产品占用（不区分大小写），请换一个');
        }

        if (empty($data['summary'])) {
            $data['summary'] = mb_substr(strip_tags($data['content'] ?? ''), 0, 120);
        }

        // 发布时间：与文章同一套规则（过去=修正时间，未来=定时发布，空值不覆盖/补 now）
        $rawPub = isset($data['published_at']) ? trim((string)$data['published_at']) : '';
        if ($rawPub !== '') {
            $ts = strtotime($rawPub); // datetime-local 提交的 2026-10-20T14:30 原生支持 T 分隔
            if (!$ts || $ts < strtotime('2000-01-01 00:00:00') || $ts > strtotime('2100-01-01 00:00:00')) {
                throw new \RuntimeException('发布时间格式不正确，请使用日期时间选择器');
            }
            $data['published_at'] = date('Y-m-d H:i:s', $ts);
        } else {
            unset($data['published_at']);
            $statusNow = (int)($data['status'] ?? 0);
            $existingAt = $id > 0 ? (string)(Product::find($id)?->published_at ?? '') : '';
            if ($statusNow == 1 && ($id == 0 || $existingAt === '')) {
                $data['published_at'] = date('Y-m-d H:i:s');
            }
        }

        if ($id > 0) {
            Product::findOrFail($id)->save($data);
            return $id;
        }
        $product = new Product();
        $product->save($data);
        return (int)$product->id;
    }

    /** 删除 */
    public static function delete(int $id): bool
    {
        return (bool)Product::destroy($id);
    }
}
