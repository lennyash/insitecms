<?php
declare(strict_types=1);

namespace app\service;

use app\model\Tag;
use think\facade\Db;

/**
 * 标签业务层
 *
 * 存储：tags（标签本身）+ article_tags（文章-标签关联），多对多。
 * 之所以不在 articles 上塞一个 tags 字段：CSV 字段只能用 LIKE '%x%'
 * 模糊串匹配，两个标签会互相误命中（"Java" 命中 "JavaScript"），
 * 也建不了索引、做不了「点标签看同标签文章」。
 */
class TagService
{
    /** 单个标签最大长度：跟 tags.name varchar(50) 对齐，超了先截断避免入库报错 */
    const MAX_LEN = 50;

    /**
     * 把一组标签名同步到某篇文章上。
     *
     * 语义是「同步」而不是「追加」：传什么就留什么，传空数组就是清空。
     * 编辑页每回提交的是当前完整列表，追加会让「删掉一个标签」这个操作
     * 在服务端无从表达（不知道少了哪一个）。
     *
     * @param int        $articleId
     * @param array|mixed $rawNames 数组，或逗号/中文逗号分隔的字符串
     * @return array 归一化后实际生效的标签名
     */
    public static function sync(int $articleId, $rawNames): array
    {
        $rawNames = self::parseInput($rawNames);

        // 归一化：去空白、去空串、截断超长、按名去重（大小写不敏感去重，
        // 因为表的 collation 是 *_ci，"PHP" 和 "php" 是同一个标签）
        $names = [];
        $seen  = [];
        foreach ($rawNames as $n) {
            $n = trim((string)$n);
            if ($n === '') {
                continue;
            }
            if (mb_strlen($n, 'UTF-8') > self::MAX_LEN) {
                $n = mb_substr($n, 0, self::MAX_LEN, 'UTF-8');
            }
            $key = mb_strtolower($n, 'UTF-8');
            if (isset($seen[$key])) {
                continue;   // 同一次提交里重复输入，只算一次
            }
            $seen[$key]  = true;
            $names[]     = $n;
        }

        return Db::transaction(function () use ($articleId, $names) {
            $tagIds = [];
            foreach ($names as $name) {
                $tagIds[] = self::getIdByName($name);
            }

            // 全量替换：先清后插。文章标签通常只有个位数，
            // 算差值再增删省不了几个 SQL，但会多一堆边界判断
            Db::name('article_tags')->where('article_id', $articleId)->delete();
            if ($tagIds) {
                $rows = [];
                foreach ($tagIds as $tid) {
                    $rows[] = ['article_id' => $articleId, 'tag_id' => $tid];
                }
                Db::name('article_tags')->insertAll($rows);
            }

            // 清理这次操作后可能剩下的孤儿标签（没有任何文章引用）
            self::cleanupOrphans();

            return $names;
        });
    }

    /**
     * 把表单里来的标签输入解析成数组。
     * 中英文逗号都要认：中文输入法下用户大概率打出全角逗号「，」，
     * 只认半角的话整串会被当成一个标签名。
     */
    public static function parseInput($raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $s = trim((string)$raw);
        if ($s === '') {
            return [];
        }
        $parts = preg_split('/[,，、\r\n]+/u', $s);
        return $parts === false ? [] : $parts;
    }

    /**
     * 按名取标签 ID，没有就新建。
     *
     * 先查后建而不是 INSERT IGNORE：IGNORE 拿不到已有行的 id，
     * 还得再查一次；而且 IGNORE 会把「唯一键冲突」之外的错误一起吞掉。
     */
    private static function getIdByName(string $name): int
    {
        $tag = Tag::where('name', $name)->find();
        if ($tag) {
            // slug 留空的补上（历史数据 / 直接导库进来的标签）
            $slug = (string)$tag->slug;
            if ($slug === '') {
                $tag->slug = Tag::slugify($name);
                $tag->save();
            }
            return (int)$tag->id;
        }
        $tag = Tag::create([
            'name' => $name,
            'slug' => Tag::slugify($name),
        ]);
        return (int)$tag->id;
    }

    /**
     * 某篇文章的标签名列表
     * @return string[]
     */
    public static function forArticle(int $articleId): array
    {
        if ($articleId <= 0) {
            return [];
        }
        return Db::name('article_tags')
            ->alias('at')
            ->join('tags t', 't.id = at.tag_id')
            ->where('at.article_id', $articleId)
            ->order('at.tag_id', 'asc')
            ->column('t.name');
    }

    /**
     * 批量取多篇文章的标签，列表页用。
     * 逐个调 forArticle 会变成 N+1 查询：列表 20 篇就是 21 次 SQL。
     *
     * @param  int[] $articleIds
     * @return array<int, string[]> 文章 ID => 标签名数组
     */
    public static function forArticles(array $articleIds): array
    {
        $articleIds = array_values(array_unique(array_filter(array_map('intval', $articleIds))));
        if (!$articleIds) {
            return [];
        }
        $rows = Db::name('article_tags')
            ->alias('at')
            ->join('tags t', 't.id = at.tag_id')
            ->whereIn('at.article_id', $articleIds)
            ->field('at.article_id, t.name')
            ->select()
            ->toArray();

        $map = [];
        foreach ($articleIds as $id) {
            $map[$id] = [];      // 无标签的文章也要有空数组，前端才好统一处理
        }
        foreach ($rows as $r) {
            $map[(int)$r['article_id']][] = $r['name'];
        }
        return $map;
    }

    /**
     * 全部标签名（供编辑页输入联想）
     * @return string[]
     */
    public static function allNames(): array
    {
        return Tag::order('id', 'desc')->column('name');
    }

    /**
     * 清理没有任何文章引用的标签。
     *
     * 放在每次 sync 之后而不是定时任务里：虚拟主机没有 cron，
     * 挂靠别的触发点又容易漏。
     */
    public static function cleanupOrphans(): int
    {
        return Db::name('tags')
            ->whereNotIn('id', function ($q) {
                $q->name('article_tags')->field('tag_id');
            })
            ->delete();
    }

    /**
     * 删文章时解绑标签关联，再顺手清一次孤儿。
     * 顺序很重要：必须先删关联，否则 cleanupOrphans 里的子查询
     * 还看得到这些关联，一个标签都清不掉。
     */
    public static function detachArticle(int $articleId): void
    {
        Db::name('article_tags')->where('article_id', $articleId)->delete();
        self::cleanupOrphans();
    }
}
