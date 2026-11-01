<?php
declare(strict_types=1);

namespace app\service;

use app\model\Article;
use think\exception\ValidateException;
use think\facade\Db;
use think\Paginator;

/**
 * 文章业务层 —— 前台/后台/API 共用
 * 规则：参数进、数据出；不出现 Request，不返回 view
 */
class ArticleService
{
    /**
     * 前台可见性查询：已发布且发布时间已到。
     * 定时发布靠查询层过滤实现（不依赖 cron/SSH——虚拟主机没有）：
     * status=1 且 published_at 为未来时间的文章，任何前台查询都拿不到，
     * 时间一到自动可见。published_at 为 NULL 视为立即可见（兼容历史数据）。
     *
     * 注意：now 取 PHP 侧时间而非 MySQL NOW()——避免 MySQL 服务器时区
     * 与 PHP 时区不一致导致定时偏差（phpstudy/虚拟主机时区不可控）。
     */
    public static function visibleQuery()
    {
        $now = date('Y-m-d H:i:s');
        return Article::where('status', 1)
            ->where(fn($q) => $q->whereNull('published_at')->whereOr('published_at', '<=', $now));
    }

    /** 分页列表（已发布且发布时间已到） */
    public static function publishedList(int $page = 1, int $limit = 10, ?int $categoryId = null): array
    {
        $query = self::visibleQuery()
            ->with(['category' => fn($q) => $q->field('id,name,name_en,slug')])
            ->order('is_top desc, published_at desc');

        if ($categoryId !== null) {
            $query->where('category_id', $categoryId);
        }

        $paginator = $query->paginate(['list_rows' => $limit, 'page' => $page]);
        return ['list' => $paginator->items(), 'total' => $paginator->total(), 'page' => $page, 'limit' => $limit];
    }

    /** 已发布文章总数（不含定时中） */
    public static function publishedCount(): int
    {
        return (int)self::visibleQuery()->count();
    }

    /** 按 slug 取详情（仅已发布且发布时间已到，大小写不敏感、首尾空白不敏感） */
    public static function publishedDetail(string $slug): ?Article
    {
        $slug = trim($slug);
        $query = fn($s) => self::visibleQuery()->where('slug', $s)
            ->with(['category' => fn($q) => $q->field('id,name,name_en,slug')]);
        $article = $query($slug)->find();
        if (!$article) {
            // 兜底：历史上手输大写 slug、带首尾空格的脏数据（仅兜底路径付出索引代价）
            $article = self::visibleQuery()
                ->whereRaw('LOWER(TRIM(slug)) = ?', [strtolower($slug)])
                ->with(['category' => fn($q) => $q->field('id,name,name_en,slug')])
                ->find();
        }
        if ($article) {
            // 阅读量 +1（低频写入，可接受）
            Article::where('id', $article->id)->inc('views')->update();
        }
        return $article;
    }

    /**
     * 上下篇：prev=更早发布（上一篇），next=更新发布（下一篇）
     * @return array{prev:?array,next:?array}
     */
    public static function neighbors(Article $article): array
    {
        $field = 'id,title,title_en,slug';
        $prev = self::visibleQuery()
            ->where('published_at', '<', $article->published_at)
            ->order('published_at desc')
            ->field($field)->find();
        $next = self::visibleQuery()
            ->where('published_at', '>', $article->published_at)
            ->order('published_at asc')
            ->field($field)->find();
        return ['prev' => $prev?->toArray(), 'next' => $next?->toArray()];
    }

    /** 相关阅读：优先同分类，不足时用最新文章补齐 */
    public static function related(Article $article, int $limit = 3): array
    {
        $field = 'id,category_id,title,title_en,slug,summary,summary_en,published_at';
        $list = self::visibleQuery()
            ->where('category_id', $article->category_id)
            ->where('id', '<>', $article->id)
            ->order('published_at desc')
            ->limit($limit)
            ->field($field)
            ->select()->toArray();
        if (count($list) < $limit) {
            $exclude = array_merge([$article->id], array_column($list, 'id'));
            $more = self::visibleQuery()
                ->whereNotIn('id', $exclude)
                ->order('published_at desc')
                ->limit($limit - count($list))
                ->field($field)
                ->select()->toArray();
            $list = array_merge($list, $more);
        }
        return $list;
    }

    /**
     * 侧栏热门文章：按阅读量倒序，取浏览量最高的若干篇。
     *
     * 排序键加 published_at desc 作为次级排序——浏览量大量相同时（都是 0，
     * 新站常见）若只按 views 排，SQL 返回顺序不保证稳定，同一篇文章会在
     * 不同请求里反复占据同一个位置，侧栏看着像坏了。次级键给它确定性。
     * 排除传入的当前文章，否则详情页侧栏第一条总是它自己。
     */
    public static function hot(int $limit = 5, ?int $excludeId = null): array
    {
        $query = self::visibleQuery()
            ->with(['category' => fn($q) => $q->field('id,name,name_en')])
            ->order('views desc, published_at desc, id desc')
            ->limit($limit)
            ->field('id,category_id,title,title_en,slug,summary,summary_en,published_at,views');
        if ($excludeId !== null) {
            $query->where('id', '<>', $excludeId);
        }
        return $query->select()->toArray();
    }

    /** 后台：全量分页（含草稿） */
    public static function adminList(int $page = 1, int $limit = 15, string $keyword = ''): array
    {
        $query = Article::with(['category' => fn($q) => $q->field('id,name')])
            ->order('id desc');
        if ($keyword !== '') {
            $query->whereLike('title', "%{$keyword}%");
        }
        $paginator = $query->paginate(['list_rows' => $limit, 'page' => $page]);
        return ['list' => $paginator->items(), 'total' => $paginator->total()];
    }

    /** 后台：按 id 取（含草稿） */
    public static function findById(int $id): ?Article
    {
        return Article::find($id);
    }

    /** 保存（新建或更新）。数据校验在此层完成 */
    public static function save(array $data, int $id = 0): int
    {
        $rules = [
            'title'          => 'require|max:200',
            'slug'           => 'require|max:200|alphaDash',
            'category_id'    => 'require|integer',
        ];
        validate($rules)->check($data);

        // tags 不是 articles 表的字段：必须在交给模型之前摘出来，否则 ThinkPHP
        // 会把它一起拼进 INSERT/UPDATE，MySQL 直接报 Unknown column 'tags'。
        // 标签要等文章拿到 id 才能关联，所以留到保存成功之后再同步
        $rawTags = $data['tags'] ?? '';
        unset($data['tags']);

        // 与文章分类一致：slug 一律小写入库，杜绝 URL 大小写歧义
        $data['slug'] = strtolower(trim((string)$data['slug']));

        // 唯一性预检（LOWER() 比较，兼容大小写敏感的 collation）
        $taken = Article::whereRaw('LOWER(slug) = ?', [$data['slug']])
            ->where('id', '<>', $id)->find();
        if ($taken) {
            throw new \RuntimeException('URL 别名已被其他文章占用（不区分大小写），请换一个');
        }

        if (empty($data['summary'])) {
            $data['summary'] = mb_substr(strip_tags($data['content'] ?? ''), 0, 120);
        }

        // 发布时间：可编辑（过去=修正时间，未来=定时发布，到点自动可见）
        $rawPub = isset($data['published_at']) ? trim((string)$data['published_at']) : '';
        if ($rawPub !== '') {
            // datetime-local 提交的是 2026-10-20T14:30，strtotime 原生支持 T 分隔
            $ts = strtotime($rawPub);
            if (!$ts || $ts < strtotime('2000-01-01 00:00:00') || $ts > strtotime('2100-01-01 00:00:00')) {
                throw new \RuntimeException('发布时间格式不正确，请使用日期时间选择器');
            }
            $data['published_at'] = date('Y-m-d H:i:s', $ts);
        } else {
            // 空值：更新时不覆盖原字段（清空输入框≠重置发布时间）；
            // 新建直接发布、或已发布文章历史 published_at 为 NULL 时，补当前时间
            // （NULL 虽按「立即可见」处理，但会让详情页 JSON-LD 出现 1970 年）
            unset($data['published_at']);
            $statusNow = (int)($data['status'] ?? 0);
            $existingAt = $id > 0 ? (string)(Article::find($id)?->published_at ?? '') : '';
            if ($statusNow == 1 && ($id == 0 || $existingAt === '')) {
                $data['published_at'] = date('Y-m-d H:i:s');
            }
        }

        // 文章写入与标签同步放同一个事务：标签同步失败时不能留下「文章已经改了、
        // 用户却看到保存失败」的半成品状态
        return Db::transaction(function () use ($data, $id, $rawTags) {
            if ($id > 0) {
                $article = Article::findOrFail($id);
                $article->save($data);
                $articleId = $id;
            } else {
                $article = new Article();
                $article->save($data);
                $articleId = (int)$article->id;
            }

            TagService::sync($articleId, $rawTags);

            return $articleId;
        });
    }

    /** 删除 */
    public static function delete(int $id): bool
    {
        return Db::transaction(function () use ($id) {
            // 先解绑标签再删文章：article_tags 上没有外键级联，
            // 只删文章会把关联行留成孤儿，那篇文章的标签也永远被占着。
            // 两步同一个事务，万一文章删除失败，关联不会白丢
            TagService::detachArticle($id);
            return (bool)Article::destroy($id);
        });
    }
}
