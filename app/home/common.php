<?php
// +----------------------------------------------------------------------
// | 前台应用公共文件（仅 home 应用加载，由 MultiApp::loadApp 自动 include）
// | 执行时机：应用名确定后 → 路由/控制器/视图之前，是切换主题视图路径的最早钩子
// +----------------------------------------------------------------------

use app\service\ThemeService;

// 将前台视图路径指向激活主题（themes/<主题名>/）；无有效主题时保持框架默认 app/home/view
// 注意：必须用带配置节名的 set 写法——config(['view.view_path' => ...]) 会把点号键原样写进顶层，
// 框架按 view.view_path 嵌套路径读取会拿不到；且整体替换 view 节会丢掉 view_suffix 等其他配置。
$themeViewPath = ThemeService::viewPath();
if ($themeViewPath !== null) {
    config(['view_path' => $themeViewPath], 'view');
} else {
    // 无有效主题（themes/ 被改名/删除/缺模板）时保持 app/home/view——该目录只有系统错误页，
    // 前台业务页面会全部打不开。这里留一条 warning，让「白屏」在 runtime/log 里有据可查，
    // 而不是只看到浏览器里一个裸错误页。
    \think\facade\Log::warning('InsiteCMS: 未检测到有效前台主题，请检查 themes/ 目录（DEFAULT_THEME=' . ThemeService::DEFAULT_THEME . '）');
}
