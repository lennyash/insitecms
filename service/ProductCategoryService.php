<?php
declare(strict_types=1);

namespace app\service;

use app\model\Product;
use app\model\ProductCategory;
use think\facade\Db;

/**
 * 产品分类业务层
 *
 * 【数据模型上的一个妥协，务必先读】
 * products.cat 存的是分类「名字符串」，不是外键。权威的元信息（排序、
 * 是否在前台展示入口、slug）在 product_categories 表里。
 *
 * 为什么不干脆上外键 + category_id：
 *   - 前台列表/筛选/相关推荐全部按 products.cat 查询，是现成的且能吃
 *     idx_cat_status 索引；改成外键要重写所有查询并迁移历史数据；
 *   - 这个项目的定位是个人站 + 演示站，产品分类最多十几个，
 *     拿不到外键带来的实质收益，却要付出全部改造成本。
 *
 * 代价是名称冗余可能不同步，所以改名/删除必须级联到 products.cat，
 * 这件事全部收口在本类的 rename()/delete() 里，别处不许直接改 name。
 */
class ProductCategoryService
{
    /**
     * 分类表绝对表名。与 app\model\ProductCategory::$table 保持一致，
     * 反射取不到时用它兜底（正常不会走到，属于防御）。
     */
    private const TABLE = 'product_categories';

    /**
     * 本次请求内的探测结果（null = 尚未探测）。
     *
     * 用类属性而不是方法内的 static 变量：PHP 会复用同一进程处理多个请求，
     * 方法内的 static 会跨请求残留。用户刚在 phpMyAdmin 里建好表、
     * 回到后台点「添加分类」，读到的却是上一个请求缓存的「不存在」，
     * 逼他重启 PHP 才能用上自己刚建的表——不能接受。
     * 由 ResetProductProbes 中间件在每个请求开始时清空。
     */
    private static ?bool $tableOk = null;

    /**
     * 分类表是否存在。
     *
     * 【为什么要探测】
     * 产品分类表是后加的。老站 pull 到新代码后如果没导入
     * database/schema.sql，product_categories 就不存在，
     * 此时任何读分类的请求都会直接抛 PDOException 1146，
     * 整个前台白屏——而用户看到的只是一句人话不懂的 SQL 报错。
     *
     * 这里降级成「只用 products.cat 的名字、排序全靠字母序」，
     * 前台照常能看产品。真正的写操作（save/delete）不降级：
     * 表都不存在还假装保存成功，是更糟的骗人。
     *
     * 【这里连踩三个坑，都是「表明明在，却被判定为不存在」】
     * 坑一：Db::name('product_categories')->count()
     *   Db::name() 会自动拼上 database.connections.mysql.prefix，
     *   而 Model::$table 是绝对表名、不加前缀。配了表前缀时两条路径指向
     *   不同的表：探测查 ins_product_categories，实际读的却是 product_categories。
     *
     * 坑二：SHOW TABLES LIKE ?
     *   LIKE 的匹配部分不是表达式，PDO 占位符会被原样送进 SQL，
     *   直接 1064 syntax error near '?'。
     *
     * 坑三（本轮修的真凶）：new ProductCategory())->getTable()
     *   Model 的构造函数会调 initializeData() 去读表字段，
     *   表不存在时这一步先抛 1146——探测代码自己先炸了，
     *   根本走不到「返回 false」的分支，降级形同虚设。
     *
     * 现在用反射读 Model 类上的静态表名 + Db::getTables() 查元数据，
     * 全程不实例化 Model，也不受表前缀影响。
     */
    private static function tableExists(): bool
    {
        if (self::$tableOk !== null) {
            return self::$tableOk;
        }
        // 反射取 Model 的静态 $table（绝对表名），不 new 对象——见坑三
        $table = (new \ReflectionClass(ProductCategory::class))
            ->getDefaultProperties()['table'] ?? self::TABLE;

        // 连不上库这类异常照原样抛出：把它误判成「表不存在」而悄悄降级，
        // 会让真正的故障伪装成「一切正常，只是没分类」。
        //
        // 比较用大小写不敏感的 strtolower + in_array(..., true)：
        // 表名实际大小写取决于建表时怎么写（用户在 phpMyAdmin 里手敲可能写成
        // 大写），而 Linux 上的 MySQL 表名是区分大小写的，
        // 严格比较会在「表确实存在」时误判成不存在。
        // 转小写后两边对齐，strict 只用来区分字符串类型。
        $tables = array_map('strtolower', Db::getTables());
        self::$tableOk = in_array(strtolower($table), $tables, true);
        return self::$tableOk;
    }

    /** 请求开始时清掉上一个请求的探测结果（由中间件调用） */
    public static function resetTableProbe(): void
    {
        self::$tableOk = null;
    }

    /**
     * 读取已登记的分类行；表不存在时返回空数组。
     *
     * @return array<int,array<string,mixed>>
     */
    public static function registeredRows(): array
    {
        if (!self::tableExists()) {
            return [];
        }
        return ProductCategory::order('sort asc, id asc')->select()->toArray();
    }

    /**
     * 全部分类（含各分类下的产品数），按 sort 排。
     *
     * 未在分类表登记的历史分类会自动补在列表末尾（is_show=1），
     * 这样老数据里的products.cat 不会在前台凭空消失。
     *
     * @return array<int,array{id:int,name:string,slug:?string,sort:int,is_show:int,count:int}>
     */
    public static function all(): array
    {
        $rows = self::registeredRows();
        $counts = self::productCounts();
        $known  = [];

        foreach ($rows as $i => $row) {
            $name = (string)$row['name'];
            $known[$name] = true;
            $rows[$i]['count'] = $counts[$name] ?? 0;
        }

        // 补齐未登记的历史分类：显示在末尾，避免前台丢 tab
        $extra = array_diff(array_keys($counts), array_keys($known));
        if ($extra !== []) {
            $extra = array_values($extra);
            sort($extra, SORT_NATURAL | SORT_FLAG_CASE);
            $maxSort = 0;
            foreach ($rows as $row) {
                $maxSort = max($maxSort, (int)$row['sort']);
            }
            foreach ($extra as $n => $name) {
                $rows[] = [
                    'id' => 0, 'name' => $name, 'slug' => null,
                    'sort' => $maxSort + $n + 1, 'is_show' => 1,
                    'count' => $counts[$name],
                    'orphan' => 1,   // 供后台提示「该分类未登记，保存后即可排序」
                ];
            }
        }
        return $rows;
    }

    /**
     * 各分类的产品数（含草稿）
     *
     * @return array<string,int>
     */
    public static function productCounts(): array
    {
        $rows = Product::where('cat', '<>', '')
            ->group('cat')
            ->field('cat, COUNT(*) AS cnt')
            ->select();
        $out = [];
        foreach ($rows as $row) {
            $out[(string)$row->cat] = (int)$row->cnt;
        }
        return $out;
    }

    /**
     * 后台下拉用的分类名列表：已登记的在前（按 sort），未登记的补在后面。
     *
     * @return array<int,string>
     */
    public static function names(): array
    {
        $out = [];
        foreach (self::all() as $row) {
            $out[] = (string)$row['name'];
        }
        return $out;
    }

    public static function findById(int $id): ?ProductCategory
    {
        if ($id <= 0 || !self::tableExists()) {
            return null;
        }
        return ProductCategory::find($id);
    }

    /**
     * 写操作前的表存在性断言。
     *
     * 读操作可以降级（没分类表也能显示产品），写操作不行：
     * 表都没有还假装保存成功，用户刷新发现数据没进去，
     * 那比直接报错难查得多。
     */
    private static function assertTable(): void
    {
        if (!self::tableExists()) {
            throw new \RuntimeException(
                '产品分类表 product_categories 不存在，请先导入 database/schema.sql'
            );
        }
    }

    /**
     * 保存（新建或更新）
     *
     * @param array{name:string,slug?:string,sort?:int,is_show?:int} $data
     */
    public static function save(array $data, int $id = 0): int
    {
        self::assertTable();
        validate(['name' => 'require|max:100'])->check($data);

        $name = trim((string)$data['name']);
        if ($name === '') {
            throw new \RuntimeException('分类名不能为空');
        }
        // 分类名会写进 products.cat 并出现在 URL 查询参数里，
        // 逗号/引号这类字符留着只会在日志和 SQL 里惹麻烦
        if (preg_match('/[,\'"\\\\]/u', $name)) {
            throw new \RuntimeException('分类名不能包含逗号、引号或反斜杠');
        }

        // 同名预检（uk_name 已能兜住，但提前给中文提示，别让用户吃 SQL 报错）
        $taken = ProductCategory::where('name', $name)->where('id', '<>', $id)->find();
        if ($taken) {
            throw new \RuntimeException('已存在同名分类');
        }

        $slug = strtolower(trim((string)($data['slug'] ?? '')));
        $payload = [
            'name'    => $name,
            'sort'    => (int)($data['sort'] ?? 0),
            'is_show' => !empty($data['is_show']) ? 1 : 0,
            'slug'    => $slug === '' ? null : $slug,
        ];

        if ($id > 0) {
            $old = ProductCategory::findOrFail($id);
            // 改名要级联：products.cat 是按名字存的，不跟着改，
            // 这个分类下的产品会瞬间从前台 tab 里消失
            $oldName = (string)$old->name;
            if ($oldName !== $name) {
                Product::where('cat', $oldName)->update(['cat' => $name]);
            }
            $old->save($payload);
            return $id;
        }

        $cat = new ProductCategory();
        $cat->save($payload);
        return (int)$cat->id;
    }

    /**
     * 删除分类
     *
     * 分类下有产品时【不删产品】，只把它们的 cat 清空——
     * 产品是客户演示的核心资产，误删一整类产品的代价远大于留几个未分类。
     */
    public static function delete(int $id): bool
    {
        self::assertTable();
        $cat = ProductCategory::findOrFail($id);
        Product::where('cat', (string)$cat->name)->update(['cat' => '']);
        return (bool)$cat->delete();
    }
}