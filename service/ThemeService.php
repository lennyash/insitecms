<?php
declare(strict_types=1);

namespace app\service;

/**
 * 前台主题服务
 *
 * 主题 = themes/ 下一个完整模板目录（layout + index + article 四件套）。
 * 切换主题只影响 app/home 的视图层，控制器与 Service 零改动。
 *
 * 激活主题的解析优先级：
 *   1. config('theme.name')       —— 部署级锁定（config/theme.php 或 .env CMS_THEME）
 *   2. 后台设置项 theme           —— SettingService（带缓存）
 *   3. 内置默认主题 enterprise
 */
class ThemeService
{
    /** 内置默认主题名（当前版本唯一内置主题，面向企业客户交付） */
    public const DEFAULT_THEME = 'enterprise';

    /** 主题根目录（相对于项目根） */
    public const THEME_DIR = 'themes/';

    /** 主题必须包含的模板（缺一不可激活） */
    public const REQUIRED = [
        'layout.html',
        'index/index.html',
        'article/list.html',
        'article/detail.html',
    ];

    /**
     * 可选特性模板（企业主题提供）：
     * 键=特性名（theme.json features 里声明），值=该特性的入口模板。
     * 路由与主题特性解耦——模板缺失时控制器给友好 404 而非裸异常。
     */
    public const FEATURE_TEMPLATES = [
        'product' => 'product/list.html',
        'page'    => 'page/view.html',
    ];

    /** 扫描 themes/ 返回全部可用主题（读各自 theme.json） */
    public static function available(): array
    {
        $root = self::rootPath();
        $list = [];
        if (!is_dir($root)) {
            return $list;
        }
        foreach (scandir($root) as $dir) {
            if ($dir === '.' || $dir === '..' || !is_dir($root . $dir)) {
                continue;
            }
            $manifest = self::manifest($dir);
            $list[$dir] = [
                'dir'         => $dir,
                'name'        => (string)($manifest['name'] ?? '') ?: $dir,
                'version'     => (string)($manifest['version'] ?? ''),
                'author'      => (string)($manifest['author'] ?? ''),
                'description' => (string)($manifest['description'] ?? ''),
                'features'    => self::features($dir),
                'valid'       => self::validate($dir),
            ];
        }
        return $list;
    }

    /** 当前激活主题名（解析失败时回落默认主题） */
    public static function active(): string
    {
        $pinned = (string)config('theme.name', '');
        $name   = $pinned !== '' ? $pinned : SettingService::get('theme');

        if ($name !== '' && self::validate($name)) {
            return $name;
        }
        return self::validate(self::DEFAULT_THEME) ? self::DEFAULT_THEME : '';
    }

    /**
     * 激活主题的视图目录（绝对路径，带目录分隔后缀）。
     * 返回 null 表示无有效主题（调用方应回落框架默认 app/home/view）。
     */
    public static function viewPath(): ?string
    {
        $name = self::active();
        if ($name === '') {
            return null;
        }
        return self::rootPath() . $name . DIRECTORY_SEPARATOR;
    }

    /** 校验主题完整性：目录存在且必需模板齐全 */
    public static function validate(string $name): bool
    {
        if ($name === '' || !preg_match('/^[a-z0-9_-]+$/i', $name)) {
            return false;
        }
        $base = self::rootPath() . $name . DIRECTORY_SEPARATOR;
        if (!is_dir($base)) {
            return false;
        }
        foreach (self::REQUIRED as $tpl) {
            if (!is_file($base . $tpl)) {
                return false;
            }
        }
        return true;
    }

    /** 读取主题清单（theme.json），缺省返回空数组 */
    public static function manifest(string $name): array
    {
        $file = self::rootPath() . $name . DIRECTORY_SEPARATOR . 'theme.json';
        if (!is_file($file)) {
            return [];
        }
        $json = json_decode((string)file_get_contents($file), true);
        return is_array($json) ? $json : [];
    }

    /**
     * 主题实际具备的可选特性（theme.json features ∩ 模板真实存在）。
     * 声明了特性但缺模板不算——避免后台显示支持、前台 404。
     */
    public static function features(string $name): array
    {
        $declared = self::manifest($name)['features'] ?? [];
        if (!is_array($declared)) {
            return [];
        }
        $ok = [];
        foreach ($declared as $feature) {
            $tpl = self::FEATURE_TEMPLATES[$feature] ?? null;
            if ($tpl !== null && is_file(self::rootPath() . $name . DIRECTORY_SEPARATOR . $tpl)) {
                $ok[] = $feature;
            }
        }
        return $ok;
    }

    /** 激活主题是否提供某可选模板（控制器渲染前的保护性检查） */
    public static function hasTemplate(string $tpl): bool
    {
        $name = self::active();
        if ($name === '') {
            return false;
        }
        return is_file(self::rootPath() . $name . DIRECTORY_SEPARATOR . $tpl);
    }

    /** 主题根目录绝对路径 */
    public static function rootPath(): string
    {
        return app()->getRootPath() . self::THEME_DIR;
    }
}
