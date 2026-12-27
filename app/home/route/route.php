<?php
use app\home\middleware\ModuleSwitch;
use think\facade\Route;

Route::get('/', 'Index/index');
Route::get('/sitemap.xml', 'Sitemap/index');
// robots.txt 动态生成：Sitemap 指令必须用完整绝对 URL，随站点地址自动适配。
// public/robots.txt 静态文件必须删除，否则 Nginx/Apache 会优先返回静态文件。
Route::get('/robots.txt', 'Robots/index');

// ---------- 完整程序压缩包下载 ----------
// 首页「立即部署」点下来拿到的就是这个 zip。
// 放在这里而不是 admin 应用：下载是访客行为，不该要登录。
// 放在 static 规则之后、变量路由之前——「download」前缀与现有变量规则
// （article/category/product/page）不冲突，不存在被截胡的风险。
// 打包内容由 PackageService 的白名单决定，接口不接受任何用户传入的文件路径。
Route::get('/download/package', 'Package/download');

// ---------- 主题静态资源（主题 CSS/JS 外置后由这里下发） ----------
// 必须注册在最前面：route_complete_match=false 时，静态规则会「部分匹配」
// 同前缀的变量路由。放在后面会被 /article/<slug>、/page/<slug> 等规则截胡，
// 而且 /theme-static 恰好不与现有前缀冲突，但仍按「静态垫后」的军规统一处理。
// <file> 里带斜杠（assets/theme.css），所以 pattern 里放开 '/'
Route::rule('theme-static/<theme>/<file>', 'ThemeAsset/serve', 'GET|HEAD')
    ->pattern(['theme' => '[A-Za-z0-9_-]+', 'file' => '[\w\-./]+']);
// 注册顺序即匹配优先级，三个坑改前必读：
// 1. 静态规则会"部分匹配"同前缀的变量路由（route_complete_match=false 时
//    strncmp 前缀相等即算匹配）：静态 /article 若排在前面，会吞掉
//    /article/<slug> 详情页和 /article/page/<page> 分页——变量规则必须优先注册。
// 2. 同前缀下更具体的规则（带 /page/<page>）排前面，否则会被短规则部分匹配吞掉。
// 3. <slug>/<cat> 显式放开连字符：config/route.php 的 default_route_pattern 是
//    [\w\.]+，\w 不含 '-'，/category/ai-practice 会被截成 'ai' 导致 404。
//    Service 层 alphaDash 校验 = [A-Za-z0-9_-]，这里与它对齐。
//    （根规则 '/' 受框架保护不会部分匹配，可放心放在最前。）
// 模块开关挂中间件（逐条挂，不能改成 Route::group）：
// 上方三条军规依赖「静态规则垫后」的注册顺序，group 打包会打乱它。
// /article/* 归 article 模块——关掉它，对应的前台页面应一并 404。
//
// /category/* 不挂模块开关：文章分类是文章的分组维度，不是模块（见 ModuleService::REGISTRY
// 注释）。它自己没内容，关掉之后前台不会有任何变化——挂中间件只是白费一次查询。
// 这两条路由指向 Article/list，可关性已经由上面的 /article 路由兜住了。
Route::get('/article/page/<page>', 'Article/list')->pattern(['page' => '\d+'])
    ->middleware(ModuleSwitch::class, 'article');
Route::get('/article/<slug>', 'Article/detail')->pattern(['slug' => '[\w\-]+'])
    ->middleware(ModuleSwitch::class, 'article');
Route::get('/category/<cat>/page/<page>', 'Article/list')->pattern(['cat' => '[\w\-]+', 'page' => '\d+']);
Route::get('/category/<cat>', 'Article/list')->pattern(['cat' => '[\w\-]+']);
Route::get('/article', 'Article/list')->append(['cat' => null])
    ->middleware(ModuleSwitch::class, 'article');

// ---------- 产品（企业主题） ----------
// 顺序同样遵循「变量优先、同前缀具体优先、静态垫后」三条军规（见上方注释）。
// 产品分类不过路由：/product?cat=xxx 查询参数过滤——TP8 路由匹配不做 URL 解码，
// 中文分类名进路径段会被浏览器编码成 %E6…，[\w\-]+ 直接失配（PHP 对 $_GET 才自动解码）。
// 同样逐条挂中间件而非 group：group 打包会打乱上面的注册顺序军规，
// 而漏挂的代价是「模块关了还能访问」，比顺序出错更难排查
Route::get('product/page/<page>', 'Product/list')->pattern(['page' => '\d+'])
    ->middleware(ModuleSwitch::class, 'product');
Route::get('product/<slug>', 'Product/detail')->pattern(['slug' => '[\w\-]+'])
    ->middleware(ModuleSwitch::class, 'product');
Route::get('product', 'Product/list')
    ->middleware(ModuleSwitch::class, 'product');

// ---------- 单页（企业主题：关于我们/联系方式等） ----------
Route::get('/page/<slug>', 'Page/view')->pattern(['slug' => '[\w\-]+'])
    ->middleware(ModuleSwitch::class, 'page');

// ---------- 独立英文站 /en/ ----------
// 与中文版共用控制器与数据源，由 EnSiteViewVars 中间件按首段 en 判定语言；
// 组内仍遵守「变量优先、同前缀具体优先、静态垫后」三条军规。
Route::group('en', function () {
    Route::get('/article/page/<page>', 'Article/list')->pattern(['page' => '\d+'])
        ->middleware(ModuleSwitch::class, 'article');
    Route::get('/article/<slug>', 'Article/detail')->pattern(['slug' => '[\w\-]+'])
        ->middleware(ModuleSwitch::class, 'article');
    Route::get('/category/<cat>/page/<page>', 'Article/list')->pattern(['cat' => '[\w\-]+', 'page' => '\d+']);
    Route::get('/category/<cat>', 'Article/list')->pattern(['cat' => '[\w\-]+']);
    Route::get('/article', 'Article/list')->append(['cat' => null])
        ->middleware(ModuleSwitch::class, 'article');

    Route::get('/product/page/<page>', 'Product/list')->pattern(['page' => '\d+'])
        ->middleware(ModuleSwitch::class, 'product');
    Route::get('/product/<slug>', 'Product/detail')->pattern(['slug' => '[\w\-]+'])
        ->middleware(ModuleSwitch::class, 'product');
    Route::get('/product', 'Product/list')
        ->middleware(ModuleSwitch::class, 'product');

    Route::get('/page/<slug>', 'Page/view')->pattern(['slug' => '[\w\-]+'])
        ->middleware(ModuleSwitch::class, 'page');

    Route::get('/sitemap.xml', 'Sitemap/index');
    Route::get('/robots.txt', 'Robots/index');
    Route::get('/download/package', 'Package/download');
    Route::rule('/theme-static/<theme>/<file>', 'ThemeAsset/serve', 'GET|HEAD')
        ->pattern(['theme' => '[A-Za-z0-9_-]+', 'file' => '[\w\-./]+']);
    Route::get('/', 'Index/index');
    Route::get('', 'Index/index');
});
// 带尾斜杠的英文首页（/en/）：放在组后遵循「静态垫后」，
// 否则 route_complete_match=false 下会部分匹配吞掉 /en/page/... 等子路由
Route::get('/en/', 'Index/index');
