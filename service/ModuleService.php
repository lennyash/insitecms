<?php
declare(strict_types=1);

namespace app\service;

/**
 * 模块注册表 —— 全站模块开关的单一事实来源
 *
 * 【为什么要这么设计】
 * 早期做法是给每个模块各加一个 enabled 字段（product_enabled、case_enabled…），
 * 加一个模块要动三处：settings 表、设置页表单、路由判断。三四个模块后就失控了。
 * 这里改成「一份注册表 + 一套开关」：新增模块只在 REGISTRY 加一行，
 * 侧边栏、开关面板、前台导航、sitemap 全部自动跟随，零处代码改动。
 *
 * 【开关的三个层级，以及为什么后台不做路由拦截】
 *   ① 前台导航隐藏 —— 菜单里不显示入口
 *   ② 前台路由 404 —— 直接访问也拿不到内容（关掉的模块不该被搜索引擎索引）
 *   ③ 后台菜单隐藏 —— 路由照常通
 * 第 ③ 层刻意【不拦截后台路由】：模块关掉时你可能还想保留数据、
 * 临时改个产品标题。硬拦截意味着必须先开开关才能编辑，急用时反而麻烦。
 * 数据永远可救，入口可以随时藏——这是本设计的底线。
 *
 * 【sitemap 必须一起接】
 * 关掉的模块若还留在 sitemap.xml 里，搜索结果点进去全是 404，
 * 比不做 SEO 更糟。所以 Sitemap 也要读这份注册表。
 */
class ModuleService
{
    /**
     * 模块注册表
     *
     * key      模块标识，同时是 settings 表的键前缀（module_product）
     * label    后台显示名
     * admin    后台入口路径（null = 无后台入口，如文章分类这种前台概念）
     * frontend 前台是否有对外页面（false = 只在后台存在，隐藏前台路由无意义）
     * optional 是否允许关闭（false = 常开模块，面板不给开关）
     * desc     说明文字，用于开关面板的 tooltip
     *
     * 【optional 为什么写进注册表而不是在模板里 if 判断】
     * 「能不能关」是模块自身的属性，不是界面层的决定。写在注册表里，
     * 新增模块时必须显式表态（忘了写默认 false = 常开，出错方向是安全的——
     * 大不了不给开关，而不是把骨架模块变成可关的）。
     * 面板模板只负责渲染，想知道哪些可关直接问 ModuleService。
     *
     * 文章/单页是站点骨架：一个没有文章的站点什么都不是，
     * 而且关掉它们会让前台内容整体消失，恢复时用户可能已经忘了当初
     * 为什么站点变空了。所以这两个标记为常开。
     * 产品是演示站附加模块，个人博客根本不需要，是唯一真正可选的。
     *
     * 【为什么注册表里没有「文章分类」】
     * 分类不是模块，是文章的分组维度——判断依据是它全项目只有两处消费：
     * 写文章时的「所属分类」下拉、前台文章列表页的筛选 tab。
     * 分类自己不带内容、不带路由（/category/<slug> 实际指向 Article/list），
     * 前台导航栏里分类一次都没被渲染过。既然没有「关掉分类之后会怎样」，
     * 给它一个开关就是纯粹的假设置：点了不会有任何可见变化。
     * 所以它不进注册表，后台入口也收进了文章列表页。
     */
    private const REGISTRY = [
        'article' => [
            'label'    => '文章',
            'admin'    => '/admin/article',
            'frontend' => true,
            'optional' => false,
            'desc'     => '资讯、随笔、技术文章',
        ],
        'page' => [
            'label'    => '单页',
            'admin'    => '/admin/page',
            'frontend' => true,
            'optional' => false,
            'desc'     => '关于我们、联系方式等独立页面',
        ],
        'product' => [
            'label'    => '产品',
            'admin'    => '/admin/product',
            'frontend' => true,
            'optional' => true,
            'desc'     => '企业客户演示常用。关闭后前台产品页 404，导航入口隐藏',
        ],
    ];

    /**
     * settings 表里的键前缀：module_product → product
     *
     * 有了前缀，模块开关在设置列表里能和其他自定义项区分开，
     * 也不会和将来某个恰好叫 product 的配置项撞名。
     */
    private const KEY_PREFIX = 'module_';

    /** 缓存键（与 SettingService 一样走 Cache，避免每个请求都读库） */
    private const CACHE_KEY = 'module_switches';

    /**
     * 全部模块定义
     *
     * @return array<string, array{label:string,admin:?string,frontend:bool,optional:bool,desc:string}>
     */
    public static function registry(): array
    {
        return self::REGISTRY;
    }

    /**
     * 模块是否允许被关闭
     *
     * 骨架模块（文章/单页）返回 false，开关面板不给它们开关。
     * 未知模块按「不允许」处理：宁可不给开关，也不要因为漏了字段
     * 把不该关的东西暴露成可关的。
     */
    public static function isOptional(string $module): bool
    {
        return (bool)(self::REGISTRY[$module]['optional'] ?? false);
    }

    /**
     * 模块是否启用
     *
     * 默认全部启用：settings 表里没有对应键时视为开启。
     * 这样新装系统无需任何配置就能跑，模块开关是「减法」而不是「加法」。
     */
    public static function enabled(string $module): bool
    {
        if (!isset(self::REGISTRY[$module])) {
            // 未知模块：保守放行。误判成 disabled 会让已上线的页面突然 404，
            // 那比多显示一个入口严重得多。
            return true;
        }
        /*
         * 常开模块无条件返回 true，连库都不看。
         *
         * 【这一层不能省】
         * saveSwitches() 已经把常开模块强制写 1 了，但那只挡住了走接口的路径。
         * 还有两条能绕过它：
         *   1) 有人直接改数据库（迁移脚本、运维手改、旧代码留下的脏数据）；
         *   2) 更早的版本已经把 module_article=0 写进库里了，之后再怎么点
         *      界面上的开关也拉不回来——用户会看到「开关是开的，文章却 404」。
         * 在这里硬性放行，这两种脏数据都救得回来。
         * 代价是库里那个 0 会被忽略（与实际状态不一致），所以 saveSwitches()
         * 会在下次保存时顺手把它改回 1。
         */
        if (!self::isOptional($module)) {
            return true;
        }
        $switches = self::switches();
        // 只有显式写了 '0' 才算关闭。
        // 缺省、空串、'2'、'abc' 一律按开启处理：这些都是手滑或历史脏数据，
        // 把它们当成「关闭」会让前台页面突然 404，代价远大于多显示一个入口。
        return (string)($switches[$module] ?? '1') !== '0';
    }

    /**
     * 模块是否有前台页面（关掉也只有隐藏路由，无路由可关的不处理）
     */
    public static function hasFrontend(string $module): bool
    {
        return self::REGISTRY[$module]['frontend'] ?? false;
    }

    /**
     * 批量取开关状态
     *
     * @return array<string,bool>
     */
    public static function statuses(): array
    {
        $out = [];
        foreach (array_keys(self::REGISTRY) as $key) {
            $out[$key] = self::enabled($key);
        }
        return $out;
    }

    /**
     * 全部关闭状态下的模块 key 列表（前台控制器判断用）
     *
     * @return array<int,string>
     */
    public static function disabledFrontend(): array
    {
        $out = [];
        foreach (array_keys(self::REGISTRY) as $key) {
            if (self::hasFrontend($key) && !self::enabled($key)) {
                $out[] = $key;
            }
        }
        return $out;
    }

    /**
     * 读取开关设置（一次性查库 + 缓存）
     *
     * 【注意】settings 表里的键是带前缀的 module_product，
     * 这里必须把前缀剥掉再返回。否则 enabled('product') 去取
     * $switches['product'] 永远取不到，落到默认值「开启」——
     * 开关会变成一个写了等于没写的摆设。
     *
     * @return array<string,string> 模块 key => '0'|'1'
     */
    private static function switches(): array
    {
        $raw = \think\facade\Cache::remember(self::CACHE_KEY, function () {
            try {
                return SettingService::all();
            } catch (\Throwable $e) {
                // settings 表读不到（未安装/表缺失）时返回空，
                // 上层会按「缺省即开启」处理，不让模块开关拖垮整个前台
                return [];
            }
        }, 3600);

        $out = [];
        foreach ($raw as $key => $val) {
            if (str_starts_with((string)$key, self::KEY_PREFIX)) {
                $out[substr((string)$key, strlen(self::KEY_PREFIX))] = (string)$val;
            }
        }
        return $out;
    }

    /**
     * 保存开关状态，并清缓存
     *
     * 只接受注册表里存在的 key，防止前端伪造参数写入垃圾键。
     *
     * @param array<string,string|int> $kv
     */
    public static function saveSwitches(array $kv): void
    {
        $clean = [];
        foreach ($kv as $module => $val) {
            if (!isset(self::REGISTRY[$module])) {
                continue;
            }
            /*
             * 常开模块在这里被强制写 1，不接受 0。

             * 【不能只在模板里隐藏开关】
             * 界面不给开关只是「不提供入口」，请求可以直接伪造：
             * POST article=0 就把骨架模块关掉了，前台文章页全 404，
             * 而用户自己在界面上根本找不到怎么恢复——开关都是死的。
             * 校验必须落在写库这一层，界面是第二道防线不是唯一一道。
             */
            $val = self::isOptional($module)
                ? (in_array((string)$val, ['1', '0'], true) ? (string)$val : '1')
                : '1';
            // 补回前缀再落库，与 switches() 的读取规则保持对称
            $clean[self::KEY_PREFIX . $module] = $val;
        }
        if ($clean !== []) {
            SettingService::save($clean);
        }
        \think\facade\Cache::delete(self::CACHE_KEY);
    }

    /**
     * 切换单个模块
     */
    public static function toggle(string $module, bool $on): void
    {
        if (!isset(self::REGISTRY[$module])) {
            throw new \RuntimeException('未知模块：' . $module);
        }
        self::saveSwitches([$module => $on ? '1' : '0']);
    }
}