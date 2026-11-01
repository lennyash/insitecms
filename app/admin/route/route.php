<?php
use think\facade\Route;

// 概览页（后台首页）。必须挂 Auth：这条路由不带前缀，
// 漏掉中间件的话未登录就能看到全站内容统计与运行状态。
Route::get('/', 'Dashboard/index')->middleware(\app\admin\middleware\Auth::class);

Route::get('login', 'Login/index');
Route::post('login', 'Login/doLogin');
Route::get('logout', 'Login/logout');

Route::group('article', function () {
    Route::get('/', 'ArticleAdmin/index');
    Route::get('create', 'ArticleAdmin/create');
    Route::get('edit/<id>', 'ArticleAdmin/edit');
    Route::post('save', 'ArticleAdmin/save');
    Route::post('delete/<id>', 'ArticleAdmin/delete');
})->middleware(\app\admin\middleware\Auth::class);

Route::group('category', function () {
    Route::get('/', 'CategoryAdmin/index');
    Route::post('save', 'CategoryAdmin/save');
    Route::post('delete/<id>', 'CategoryAdmin/delete');
})->middleware(\app\admin\middleware\Auth::class);

Route::group('product', function () {
    Route::get('/', 'ProductAdmin/index');
    Route::get('create', 'ProductAdmin/create');
    Route::get('edit/<id>', 'ProductAdmin/edit');
    Route::post('save', 'ProductAdmin/save');
    Route::post('delete/<id>', 'ProductAdmin/delete');
    // 分类管理嵌在产品列表页里，路径挂在 product 下
    Route::post('cat/save', 'ProductAdmin/catSave');
    Route::post('cat/delete/<id>', 'ProductAdmin/catDelete');
})->middleware(\app\admin\middleware\Auth::class);

Route::group('page', function () {
    Route::get('/', 'PageAdmin/index');
    Route::get('create', 'PageAdmin/create');
    Route::get('edit/<id>', 'PageAdmin/edit');
    Route::post('save', 'PageAdmin/save');
    Route::post('delete/<id>', 'PageAdmin/delete');
})->middleware(\app\admin\middleware\Auth::class);

Route::group('media', function () {
    Route::post('upload', 'Media/upload');
    Route::get('/', 'Media/index');
    Route::get('usage/<id>', 'Media/usage');
    Route::get('stats', 'Media/stats');
    Route::post('quota', 'Media/quota');
    Route::post('delete/<id>', 'Media/delete');
})->middleware(\app\admin\middleware\Auth::class);

Route::group('setting', function () {
    Route::get('/', 'SettingAdmin/index');
    Route::post('save', 'SettingAdmin/save');
})->middleware(\app\admin\middleware\Auth::class);

Route::group('module', function () {
    Route::get('/', 'ModuleAdmin/index');
    Route::post('save', 'ModuleAdmin/save');
})->middleware(\app\admin\middleware\Auth::class);

Route::group('profile', function () {
    Route::get('/', 'Profile/index');
    Route::post('save', 'Profile/save');
})->middleware(\app\admin\middleware\Auth::class);

// 运行环境诊断。与其他后台页一样必须挂 Auth：
// 它会暴露数据库地址、PHP 版本、目录绝对路径、磁盘配额，
// 信息量比任何业务列表都敏感，绝不能裸奔。
Route::group('env', function () {
    Route::get('/', 'Env/index');
})->middleware(\app\admin\middleware\Auth::class);

// 数据库备份 / 恢复。必须挂 Auth：备份文件 = 整库数据（含密码哈希），
// 恢复是破坏性操作，两个方向的入口都不能裸奔。
//
// name 的 pattern 必须显式声明：默认 default_route_pattern 是 [\w\.]+，
// 不含连字符，而备份文件名 db-YYYYmmdd-HHMMSS[-N].sql 带连字符——
// 不声明的话路由根本匹配不上（表现为 404，极易误判成「页面不存在」）。
//
// 但也不能写成 db-\d{8}-\d{4}\.sql 这种精确白名单：精确 pattern 匹配不上时
// TP 会回落到默认 URL 解析（控制器/动作照跑、参数绑定失败抛
// InvalidArgumentException），恶意文件名换来的是一个带堆栈的 500 页面。
// 放宽成 [\w\-.]+（仍挡住 / 与异体字符），非法名一律进控制器，
// 由 BackupService::validateName 白名单统一回 404 JSON——
// 真正的文件名校验只有一份，就在 service 层，路由层不重复实现它。
Route::group('database', function () {
    Route::get('/', 'Database/index');
    Route::post('create', 'Database/create');
    Route::post('delete/<name>', 'Database/delete')->pattern(['name' => '[\w\-.]+']);
    Route::post('restore/<name>', 'Database/restore')->pattern(['name' => '[\w\-.]+']);
    Route::post('restoreUpload', 'Database/restoreUpload');
    Route::get('download/<name>', 'Database/download')->pattern(['name' => '[\w\-.]+']);
})->middleware(\app\admin\middleware\Auth::class);
