<?php
// 全局中间件定义文件
return [
    // 跨站请求伪造防护。放最前面：伪造请求应该在最便宜的地方被挡掉，
    // 不必等到查会话、连数据库。只拦写方法，前台 GET 一律无感。
    \app\middleware\CheckCsrf::class,

    // 后台响应禁收录（X-Robots-Tag: noindex, nofollow），替代 robots.txt 的 Disallow，
    // 避免公开文件暴露后台入口路径；包含登录页在内的所有后台路由全覆盖。
    \app\middleware\AdminNoIndex::class,
    // 全局请求缓存
    // \think\middleware\CheckRequestCache::class,
    // 多语言加载
    // \think\middleware\LoadLangPack::class,
    // Session初始化
    \think\middleware\SessionInit::class,
    // 前台模块开关变量注入（内部只对 home 应用生效，后台由 Auth 中间件负责）
    \app\home\middleware\ModuleViewVars::class,
    // 前台页脚署名变量注入（Powered by / 版本号 / 开源协议链接）
    \app\home\middleware\PoweredByViewVars::class,
    // 独立英文站（/en/）语言与规范化链接变量注入
    \app\home\middleware\EnSiteViewVars::class,
    // 清掉 ProductCategoryService 的「分类表是否存在」探测缓存。
    // 必须有这一步：PHP 会复用同一进程处理多个请求，静态探测结果会跨请求残留，
    // 用户刚导完升级脚本却仍被告知「表不存在」，非重启 PHP 不可。
    \app\home\middleware\ResetProductProbes::class,
];
