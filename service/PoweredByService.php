<?php
declare(strict_types=1);

namespace app\service;

/**
 * 页脚署名（Powered by）组装
 *
 * 【为什么要有这个服务，而不是在模板里直接写死】
 * 页脚署名涉及：项目名、版本号、仓库链接、镜像链接、开源协议，
 * 还有「站长能不能改 / 能不能关」这些策略。这些东西如果写在两个主题的
 * layout.html 里各一份，改一次要动两个地方，漏一个就出现
 * 「官网主题显示 v1.0.0、企业主题显示 v0.9.0」这种低级错误。
 * 收口到服务里，两个主题调同一个方法，天然一致。
 *
 * 【默认行为】
 * 站长未做任何配置时：
 *   Powered by InsiteCMS v1.0.0 · MIT 协议 · Gitee · GitHub · Packagist
 * 全部指向开源项目本身而不是站内首页 —— 这是「用的人能顺着找到源码」的闭环。
 *
 * 【为什么允许关掉】
 * 私有部署的站长通常不想在页脚挂外部链接。但 MIT 协议要求保留版权声明，
 * 所以「关掉全部署名」不等于「可以不留版权」：
 * 署名区被关掉时，版权行仍会保留「本站由 InsiteCMS 驱动」这句最小声明。
 */
class PoweredByService
{
    /**
     * 组装页脚署名所需的全部数据
     *
     * @return array{
     *   enabled:bool, showVersion:bool, showLicense:bool, showLinks:bool,
     *   label:string, name:string, version:string, url:string,
     *   license:string, licenseUrl:string,
     *   links:array<int, array{label:string, url:string}>
     * }
     */
    public static function data(): array
    {
        $settings = SettingService::all();

        // 站长自定义项优先，留空回落到默认
        $name    = trim((string)($settings['powered_by_name'] ?? ''));
        $url     = trim((string)($settings['powered_by_url'] ?? ''));
        $label   = trim((string)($settings['powered_by_label'] ?? ''));

        $name = $name !== '' ? $name : (string)config('version.cms', 'InsiteCMS');
        $url  = $url  !== '' ? $url  : (string)config('version.repo', '');
        $label = $label !== '' ? $label : 'Powered by';

        // 开关：默认全开（署名 = 开、版本号 = 开、协议 = 开、镜像链接 = 开）
        $enabled      = self::flag($settings, 'powered_by_enabled', true);
        $showVersion  = self::flag($settings, 'powered_by_show_version', true);
        $showLicense  = self::flag($settings, 'powered_by_show_license', true);
        $showLinks    = self::flag($settings, 'powered_by_show_links', true);

        // 镜像链接：config 里留空的（尚未建立的镜像）不显示，
        // 指向 404 比不显示更糟——用户会以为项目已经没了
        $links = [];
        if ($showLinks) {
            foreach ([
                ['label' => 'Gitee',     'url' => (string)config('version.repo', '')],
                ['label' => 'GitHub',    'url' => (string)config('version.github', '')],
                ['label' => 'Packagist', 'url' => (string)config('version.packagist', '')],
            ] as $item) {
                if (trim($item['url']) !== '') {
                    $links[] = $item;
                }
            }
        }

        return [
            'enabled'     => $enabled,
            'showVersion' => $showVersion,
            'showLicense' => $showLicense,
            'showLinks'   => $showLinks,
            'label'       => $label,
            'name'        => $name,
            'version'     => (string)config('version.version', ''),
            'url'         => $url,
            'license'     => (string)config('version.license', 'MIT'),
            'licenseUrl'  => (string)config('version.license_url', ''),
            'links'       => $links,
        ];
    }

    /**
     * 读一个布尔开关型设置
     *
     * 【为什么不能直接 (bool)$settings[$key]】
     * 设置表里存的是字符串，'0' 转 bool 得到 true ——「关掉」会被读成「打开」，
     * 而且这类 bug 只在用户明确关掉时才出现，测试最容易漏。
     * 只有 '0' / 'false' / 'off' / '' 才算关，其余（含缺省）都算开。
     */
    private static function flag(array $settings, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $settings)) {
            return $default;
        }
        $v = strtolower(trim((string)$settings[$key]));
        if ($v === '') {
            return $default;
        }
        return !in_array($v, ['0', 'false', 'off', 'no'], true);
    }
}
