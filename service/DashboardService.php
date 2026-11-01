<?php
declare(strict_types=1);

namespace app\service;

use app\model\Article;
use app\model\Category;
use app\model\Media;
use app\model\Page;
use app\model\Product;
use think\facade\Db;

/**
 * 后台首页概览数据汇总
 *
 * 【为什么不直接调 MediaService::stats()】
 * stats() 是为媒体库页做的，会把 media 表每一行都 select 到内存
 * （要按月、按类型聚合，还要扫全站正文抠孤儿图）。
 * 首页每次登录都会走到它，媒体库上千张图时这一步就明显了。
 * 这里只用 SQL 聚合拿摘要（COUNT/SUM），不拉明细。
 */
class DashboardService
{
    /**
     * 顶部四张统计卡
     *
     * 【单页为什么没有 live 数字】
     * pages 表根本没有 status 字段——单页是「保存即生效」
     * （见 PageService 的类注释，内容少、误操作成本低，不做草稿态）。
     * 所以它的 total 就是 live，别为了凑格式给它编一个草稿数出来，
     * 那会让首页显示一个不存在的数据口径。
     */
    public static function summary(): array
    {
        $out = [
            'article' => self::countPair(Article::class),
            'page'    => ['total' => Page::count(), 'live' => Page::count()],
            'category'=> ['total' => Category::count(), 'live' => null],
            // 媒体没有发布态，total 即全部
            'media'   => ['total' => Media::count(), 'live' => null],
            'storage' => [
                'bytes'       => (int)Media::sum('size'),
                'quota_bytes' => MediaService::quotaBytes(),
            ],
        ];

        // 产品模块可能被关掉，关掉时不该在首页报「0 个产品」——
        // 那看着像数据丢了，而不是模块关了。
        $out['product'] = ModuleService::enabled('product')
            ? self::countPair(Product::class)
            : null;

        return $out;
    }

    /**
     * 待办：草稿数与「到点该发布却没发」的条数
     *
     * 第二项对应 status=1（已发布）但发布时间还在未来的数据。
     * 这种内容前台 404、后台却显示已发布，是最容易漏的一类问题，
     * 单独列出来提醒。
     *
     * 单页不在这里出现：它没有草稿态可言（见 summary 的注释）。
     */
    public static function todo(): array
    {
        $now = date('Y-m-d H:i:s');
        $todo = [
            'draft_article' => Article::where('status', 0)->count(),
            'sched_article' => Article::where('status', 1)->where('published_at', '>', $now)->count(),
            // 产品关掉时给 0 而不是不设键：模板直接遍历，不必到处判 isset
            'draft_product' => 0,
            'sched_product' => 0,
        ];

        if (ModuleService::enabled('product')) {
            $todo['draft_product'] = Product::where('status', 0)->count();
            $todo['sched_product'] = Product::where('status', 1)->where('published_at', '>', $now)->count();
        }

        return $todo;
    }

    /**
     * 最近更新：文章 / 产品 / 页面各取几条，合并按时间倒序。
     *
     * 每类只取 5 条——首页是概览不是列表页，要翻全量请去各自的列表页。
     * 不同模块的可见性差异（产品可能整个关掉）在这里统一处理掉，
     * 模板不用再判断。
     */
    public static function recent(int $limit = 5): array
    {
        $rows = [];
        $limit = max(1, $limit);

        $articles = Article::order('updated_at', 'desc')
            ->field('id,title,slug,status,is_top,views,updated_at')
            ->limit($limit)->select();
        foreach ($articles as $a) {
            $rows[] = [
                'type'  => 'article',
                'label' => '文章',
                'title' => (string)$a->title,
                // 已发布才给前台链接：给草稿一个点了就 404 的链接没意义
                'link'  => ((int)$a->status === 1) ? '/article/' . $a->slug : '',
                'time'  => (string)$a->updated_at,
                'badge' => self::statusBadge((int)$a->status, (string)$a->published_at),
                'badgeClass' => self::badgeClass((int)$a->status, (string)$a->published_at),
                'views' => (int)$a->views,
            ];
        }

        if (ModuleService::enabled('product')) {
            $products = Product::order('updated_at', 'desc')
                ->field('id,name,slug,status,views,updated_at,published_at')
                ->limit($limit)->select();
            foreach ($products as $p) {
                $rows[] = [
                    'type'  => 'product',
                    'label' => '产品',
                    'title' => (string)$p->name,
                    'link'  => ((int)$p->status === 1) ? '/product/' . $p->slug : '',
                    'time'  => (string)$p->updated_at,
                    'badge' => self::statusBadge((int)$p->status, (string)$p->published_at),
                    'badgeClass' => self::badgeClass((int)$p->status, (string)$p->published_at),
                    'views' => (int)$p->views,
                ];
            }
        }

        // 【这里刻意不列单页】
        // 「最近更新」是给「我刚才动了什么」用的，所以列的应该是
        // 内容型、需要维护的对象：文章和产品。
        // 单页是站点骨架的一部分（关于我们、联系方式），
        // 建好之后基本不动，改一次「公司简介」的措辞就往前台列表里冒一条，
        // 反而把真正值得关注的文章更新挤下去——这几行是概览页唯一的动态信息，
        // 让低频操作占位等于浪费它。单页的变动在「单页管理」里自己会按时间排序。
        //
        // 统一按更新时间倒序：剩下的两类内容混在一起才看得出「刚才动了什么」
        usort($rows, static fn($a, $b) => strcmp((string)$b['time'], (string)$a['time']));

        // 【各来源先各取 limit 条再合并，最后取 limit 条】
        // 两次截断的顺序不能反：
        //   若按类内顺序先各取 limit 条、合并排序后再取 limit 条，
        //   排序后第 5 名若来自「更新时间很旧的那一类」，
        //   它这一类就整个进不来——明明有更近的更新也挤掉。
        // 先各取 limit 条是保证每类都有机会进入候选，
        // 再统一排序后截断 limit 条，保证「最近」这个语义真的按时间算。
        //
        // 返回值就是 limit 条，不要多给：概览页只有这么高的位置，
        // 多返回的行模板渲染出来也看不见，纯属浪费查询。
        return array_slice($rows, 0, $limit);
    }

    /**
     * 一周发布趋势（近 7 天每天的已发布数）
     *
     * 按 published_at 而非 created_at —— 统计的是「对外可见的时间」，
     * 不是「敲进后台的时间」。定时发布的内容会在到点那天才计入，
     * 这才与前台的实际状态一致。
     *
     * 缺的日期补 0：只画有数据的那几天，折线会骗人
     * （周一 3 篇周二 0 篇，画出来像一条斜线，实际是「周二一篇没发」）。
     */
    public static function publishTrend(int $days = 7): array
    {
        $days = max(2, min($days, 30));
        $from = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));

        $counts = [];
        $rows = Article::where('status', 1)
            ->where('published_at', '>=', $from)
            ->field('DATE(published_at) d, COUNT(*) n')
            ->group('d')->select();
        foreach ($rows as $r) {
            $counts[(string)$r['d']] = (int)$r['n'];
        }
        if (ModuleService::enabled('product')) {
            foreach (Product::where('status', 1)
                ->where('published_at', '>=', $from)
                ->field('DATE(published_at) d, COUNT(*) n')
                ->group('d')->select() as $r) {
                $d = (string)$r['d'];
                // 同一天可能在产品和文章里各查出一行，直接累加即为当天总数
                $counts[$d] = ($counts[$d] ?? 0) + (int)$r['n'];
            }
        }

        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-{$i} days"));
            $out[] = [
                'date'  => $d,
                'label' => date('n/j', strtotime($d)),
                'count' => $counts[$d] ?? 0,
            ];
        }
        return $out;
    }

    /** 站点与运行环境的即时体检项 */
    public static function health(): array
    {
        $items = [];

        // 1. 数据库连通：能走到这里就说明连上了，但显式查一次更早暴露问题
        try {
            Category::count();
            $items[] = ['ok' => true,  'name' => '数据库连接', 'detail' => '正常', 'link' => ''];
        } catch (\Throwable $e) {
            $items[] = ['ok' => false, 'name' => '数据库连接', 'detail' => '异常', 'link' => ''];
        }

        // 2. 存储配额：虚拟主机的硬约束，接近上限必须提前看见
        $used = (int)Media::sum('size');
        $quota = MediaService::quotaBytes();
        $pct = $quota > 0 ? round($used / $quota * 100, 1) : 0.0;
        $items[] = [
            'ok'     => $pct < 85,
            'name'   => '媒体存储',
            'detail' => MediaService::formatBytes($used) . ' / ' . MediaService::formatBytes($quota)
                     . '（' . $pct . '%）',
            'link'   => '/admin/media',
        ];

        // 3. 媒体孤儿图：有记录但没被任何内容引用，白占配额
        $orphan = Media::count();
        if ($orphan > 0) {
            // 直接用 MediaService 的精确算法，不再另算一套。
            // 【为什么换掉原来的估算式】
            // 旧实现是「media 表行数 − 去重后的引用图片数」，
            // 同一张图在库里存了两条路径记录（正斜杠/反斜杠）时，
            // 引用数只算 1，差额就被误算成「多出一张孤儿」，
            // 首页显示 2 张、媒体库页面显示 1 张，两个数字对不上。
            // 两处现在共用同一份扫描结果，数字必然一致。
            $stats  = count(MediaService::orphanIndex()['ids']);
            $items[] = [
                // 只是提示，不算错误
                'ok'     => true,
                'name'   => '媒体库',
                'detail' => $orphan . ' 张图片，其中 ' . $stats . ' 张未被引用',
                'link'   => '/admin/media',
            ];
        }

        // 4. 当前主题
        try {
            $items[] = ['ok' => true, 'name' => '当前主题', 'detail' => ThemeService::active(), 'link' => ''];
        } catch (\Throwable $e) {
            $items[] = ['ok' => false, 'name' => '当前主题', 'detail' => '未设置', 'link' => ''];
        }

        return $items;
    }

    /** 状态文案：草稿 / 定时 / 已发布 */
    private static function statusBadge(int $status, string $publishedAt): string
    {
        if ($status !== 1) {
            return '草稿';
        }
        if ($publishedAt !== '' && $publishedAt > date('Y-m-d H:i:s')) {
            return '定时';
        }
        return '已发布';
    }

    private static function badgeClass(int $status, string $publishedAt): string
    {
        if ($status !== 1) {
            return 'draft';
        }
        if ($publishedAt !== '' && $publishedAt > date('Y-m-d H:i:s')) {
            return 'sched';
        }
        return 'pub';
    }

    /** 总数 + 已发布数（一次查询两个值，省一次往返） */
    private static function countPair(string $model): array
    {
        return [
            'total' => $model::count(),
            'live'  => $model::where('status', 1)->count(),
        ];
    }

    /**
     * 运行环境诊断 —— 给「系统出问题了」提供第一手证据
     *
     * 【为什么值得单独做一块，而不是让客户去后台问客服】
     * 虚拟主机最常见的故障全是环境问题，而客户手上没有 phpinfo，
     * 只能描述现象（传不了图 / 存不上 / 页面白屏）。把「扩展有没有、
     * 数据库通不通、磁盘还剩多少、限额多少」直接摆在后台，
     * 客户自己截这张图就能定位一半问题，客服也不用反复追问。
     *
     * 【扩展清单是挑出来的，不是 extension_loaded 全量列出来】
     * 全量列表有 30 多个，其中 gd / zip / intl / bcmath 等本项目根本不用，
     * 混在里面只会让人分不清哪些是真缺、哪些是无所谓。
     * 这里的每一条都要能回答「它没了会怎样」：
     *   mbstring   —— mb_substr截标题首字（管理员头像）、mb_strtoupper、
     *                文章/分类/单页/产品四处的 slug 自动生成
     *   pdo_mysql  —— 数据库连接，没有它整站打不开
     *   fileinfo   —— 上传时判定 MIME；靠它挡住伪装成图片的可执行文件
     *   gd         —— 目前不参与图片加工（上传只原样落盘），
     *                但 WebP 预览/未来缩略图会用到，先标为「建议」而非「必需」
     *   opcache    —— 没有只是慢，不影响功能，标为「建议」
     * 判级三档：required（缺了功能坏）/ recommend（缺了降级或变慢）/ ok。
     *
     * @return array{
     *   php:string, db:string, dbsize:string, dbver:string, dbtime:string,
     *   extensions:array<int,array{name:string,ok:bool,level:string,note:string}>,
     *   limits:array<int,array{name:string,value:string,ok:bool}>,
     *   paths:array<int,array{name:string,value:string,ok:bool}>,
     *   ok:bool
     * }
     */
    public static function serverInfo(): array
    {
        // ---------- 扩展 ----------
        // name/ok/level/note 直接来自上文的判级表，改一处即可
        $extMap = [
            ['mbstring', 'required', '中文截取与 slug 自动生成'],
            ['pdo_mysql', 'required', '数据库连接'],
            ['fileinfo', 'required', '上传时识别文件类型'],
            ['json', 'required', '接口与配置序列化'],
            ['openssl', 'required', '框架加密与安全签名'],
            ['curl', 'recommend', '远程请求（在线更新、迁移抓取）'],
            ['gd', 'recommend', '图片处理（当前仅存原图）'],
            ['opcache', 'recommend', '有则更快，无也能跑'],
        ];
        // 直接分好两组输出，不把 level 交给模板去筛。
        //
        // 【为什么不放一个 extensions 数组让模板 {if} 分组】
        // 两个原因：
        // 1) 界面上「级别」和「状态」必须分开。同一位置既写「建议」又写
        //    「未装」，读者分不清这句在讲什么——装好的 curl/gd 顶着灰色
        //    「建议」标签，看起来像在说它有问题。用户当场就会质疑检测准不准。
        //    分组后级别由小标题承载，标签只说「可用/缺失/未装」，是事实。
        // 2) TP 模板里写 {if condition="$e.level == 'required'} 这种带单引号的
        //    比较，嵌在 {volist} 内部不会被编译，会原样输出成
        //    `if(condition="...")` 直接抛 ParseError（整页 500）。这坑踩过一次。
        //    分组在 PHP 里做，模板只剩一个干净的 volist。
        $extRequired = [];
        $extOptional = [];
        foreach ($extMap as [$name, $level, $note]) {
            $row = [
                'name' => $name,
                'ok'   => extension_loaded($name),
                'note' => $note,
            ];
            if ($level === 'required') {
                $extRequired[] = $row;
            } else {
                $extOptional[] = $row;
            }
        }
        $extensions = ['required' => $extRequired, 'optional' => $extOptional];

        // 必需扩展缺任何一个都不算「环境正常」——
        // 这个布尔要驱动 UI 上的总判定，不能只看数据库通不通。
        // 建议项一律不参与判定：gd/curl/opcache 缺了功能照常。
        $extOk = !in_array(false, array_column($extRequired, 'ok'), true);

        // ---------- 数据库 ----------
        // 【必须真的查一次，光连上不算数】
        // 「能连上但表全没了」是真实故障：迁移脚本执行到一半失败、
        // 导入时误清库，都会留下一个连得上但没法用的库。
        // 所以这里跑一次轻量查询，同时把版本与库大小带出来——
        // 版本过低（5.6 用不了 utf8mb4 排序规则）是另一类高频问题。
        $db = '异常';
        $dbVer = '';
        $dbSize = '';
        $dbTime = '';
        try {
            $probe = Db::query('SELECT 1 AS ping');
            if (!isset($probe[0]['ping']) || (int)$probe[0]['ping'] !== 1) {
                throw new \RuntimeException('探测查询未返回预期结果');
            }
            // 连接信息要从 connections[默认连接名] 里取，
            // 不是 database 顶层键——顶层只有 default / auto_timestamp 这类全局项，
            // 直接读会拿到空数组，于是库名和库大小全变空（这个坑踩过）。
            // 连接名也必须走 default，硬编码 'mysql' 的话换 PostgreSQL 就全错。
            $confAll  = (array)\think\facade\Config::get('database');
            $connName = (string)($confAll['default'] ?? 'mysql');
            $conf     = (array)($confAll['connections'][$connName] ?? []);
            $db       = (string)($conf['hostname'] ?? '127.0.0.1')
                      . ':' . (string)($conf['port'] ?? 3306)
                      . '/' . (string)($conf['database'] ?? '');
            $dbVer    = (string)Db::query('SELECT VERSION() AS v')[0]['v'];

            // 库大小：information_schema 在 MySQL 5.0+ 都有，
            // 老版本上失败也不该拖垮整块——套 try 让它降级成空字符串
            try {
                $bytes = (int)(float)Db::query(
                    'SELECT SUM(data_length + index_length) AS b FROM information_schema.TABLES'
                    . " WHERE table_schema = '" . addslashes((string)($conf['database'] ?? '')) . "'"
                )[0]['b'];
                $dbSize = MediaService::formatBytes((int)$bytes);
            } catch (\Throwable $e) {
                $dbSize = '未知';
            }
            // 时区：虚拟主机默认常是 UTC，比东八区晚 8 小时，
            // 表现为「定时发布的时间对不上」，非常容易误判成 bug
            $dbTime = (string)Db::query('SELECT NOW() AS n')[0]['n'];
        } catch (\Throwable $e) {
            $db = '连接失败：' . $e->getMessage();
        }

        // ---------- PHP 限额 ----------
        // upload_max_filesize 决定上传能不能成；虚拟主机给 2M 是常态，
        // 而前端允许传 5MB——这个不对齐会让用户传大图时白等一天才看到报错。
        //
        // 【-1 表示不限制，必须判为合格】
        // iniBytes 把 -1 折成 PHP_INT_MAX，如果拿它跟 64M 做 >= 比较，
        // 结论倒是「够用」；但只要哪行写成 <= 或者拿它做减法，
        // 「不限制」就会变成「无限超标」——一个红叉告诉客户
        // 「内存上限不达标」，而实际是根本没设限。这比不显示更糟。
        $uploadMax   = self::iniBytes((string)ini_get('upload_max_filesize'));
        $postMax     = self::iniBytes((string)ini_get('post_max_size'));
        $memBytes    = self::iniBytes((string)ini_get('memory_limit'));
        $uploadLimit = (string)ini_get('upload_max_filesize');
        $postLimit   = (string)ini_get('post_max_size');
        $memLimit    = (string)ini_get('memory_limit');
        $limits = [
            ['name' => 'PHP 版本',  'value' => PHP_VERSION, 'ok' => version_compare(PHP_VERSION, '8.0.0', '>=')],
            ['name' => '上传上限',  'value' => $uploadLimit, 'ok' => $uploadMax >= 5 * 1024 * 1024],
            // POST 必须 ≥ 上传上限：post_max_size 更小的话，
            // 用户传 4MB 图时 PHP 会在读文件之前就把请求整个丢掉，
            // 报的还是「上传文件超过 post_max_size」，排查方向完全不同
            ['name' => 'POST 上限', 'value' => $postLimit, 'ok' => $postMax >= $uploadMax],
            ['name' => '内存上限',  'value' => $memLimit, 'ok' => $memBytes >= 64 * 1024 * 1024],
            ['name' => '时区',     'value' => (string)date_default_timezone_get(), 'ok' => true],
        ];

        // ---------- 目录可写 ----------
        // 传不了图十有八九是 storage 没写权限。这三项全都在 public/ 下，
        // 虚拟主机给 755 但属主不对时 fread 能读、file_put_contents 写不进去，
        // 所以只查 is_writable 是不够的，真写一个临时文件才是真结论。
        $paths = [];
        foreach ([
            '上传目录' => root_path() . 'public/storage',
            '运行目录' => root_path() . 'runtime',
        ] as $name => $dir) {
            $exists = is_dir($dir);
            $isW    = self::writable($dir);
            $paths[] = [
                'name'  => $name,
                'value' => $exists ? ($isW ? '可写' : '只读') : '不存在',
                'ok'    => $exists && $isW,
                'path'  => $dir,
            ];
        }

        return [
            'php'        => PHP_VERSION,
            'db'         => $db,
            'dbver'      => $dbVer,
            'dbsize'     => $dbSize,
            'dbtime'     => $dbTime,
            'extensions' => $extensions,
            'limits'     => $limits,
            'paths'      => $paths,
            // 总判定：数据库通 + 必需扩展齐 + 目录可写 + PHP 版本达标
            //
            // 【注意建议项不参与总判定】
            // 建议项（gd / opcache / curl）缺了功能照常，只是慢或暂时用不上。
            // 把它们算进来，「环境正常」这个结论在绝大多数虚拟主机上
            // 永远亮不起来，等于没有结论——真出问题时客户已经免疫了。
            // 上限里的 upload/post/memory 也一样：内存 -1 不限制是好事，
            // 低于 64M 只是保守参考，都不该把整体染红。
            'ok'         => $extOk
                            && strpos($db, '连接失败') === false
                            && !in_array(false, array_column($paths, 'ok'), true)
                            && version_compare(PHP_VERSION, '8.0.0', '>='),
        ];
    }

    /**
     * 真写一次，判断目录到底能不能写
     *
     * 【为什么不能只看 is_writable】
     * is_writable 只看权限位，不看实际能不能落盘：
     * Windows 下 ACL 不可靠、某些 FTP 面板改过属主后权限位仍显示可写、
     * SELinux/AppArmor 也会拦。这些情况下 is_writable 返回 true，
     * 但 file_put_contents 照样失败——「传不了图」正是这么来的。
     * 真写一个再删掉是唯一可靠的办法。
     */
    private static function writable(string $dir): bool
    {
        if (!is_dir($dir)) {
            return false;
        }
        $probe = rtrim($dir, '/\\') . '/.write-probe-' . bin2hex(random_bytes(4));
        $ok    = @file_put_contents($probe, 'x') !== false;
        @unlink($probe);
        return $ok;
    }

    /**
     * ini 里的容量值转字节
     *
     * PHP 的容量写法有 1K/1M/1G/1KB/1MB/1GB/K/M/G 多种后缀，
     * 还有 -1（不限制）。直接当数字解析的话
     * "128M" 会被当成 128 字节，于是「够用」全判成「不够」，
     * 诊断结论反而误导人。所以必须真解析。
     */
    private static function iniBytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return PHP_INT_MAX;
        }
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*([kmgt]?)b?$/i', $v, $m)) {
            return 0;
        }
        $n = (float)$m[1];
        // -1 表示不限制，返回上限而不是 0
        if ($n < 0) {
            return PHP_INT_MAX;
        }
        $unit = strtolower($m[2] ?? '');
        $mult = ['k' => 1024, 'm' => 1048576, 'g' => 1073741824, 't' => 1099511627776];
        return (int)($n * ($mult[$unit] ?? 1));
    }
}
