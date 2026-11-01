<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\service\CacheService;
use app\service\SettingService;
use app\service\ThemeService;

class SettingAdmin extends BaseController
{
    public function index()
    {
        $settings = SettingService::all();

        return view('setting/setting', [
            'title'     => '站点设置',
            'settings'  => $settings,
            'themes'    => ThemeService::available(),
            'themeOn'   => ThemeService::active(),
            // .env 的 CMS_THEME 是部署级锁定，优先级高于后台设置。
            // 非空时后台切换不会生效，必须在界面上明确告知，否则用户会以为功能坏了。
            'themePinned' => (string)config('theme.name', ''),
            // 页脚署名四个开关：模板要预选当前值，用「已选中则输出 selected」的形式。
            // 开关值是字符串 '1'/'0'，PHP 里 '0' 会被当成 false，所以这里只做全等比较，
            // 不靠 falsy 判断——否则 '0' 会被判成「未设置」。
            'poweredByEnabledOn'  => self::sel($settings, 'powered_by_enabled', '1') ? ' selected' : '',
            'poweredByEnabledOff' => self::sel($settings, 'powered_by_enabled', '1') ? '' : ' selected',
            'pbVersionOn'  => self::sel($settings, 'powered_by_show_version', '1') ? ' selected' : '',
            'pbVersionOff' => self::sel($settings, 'powered_by_show_version', '1') ? '' : ' selected',
            'pbLicenseOn'  => self::sel($settings, 'powered_by_show_license', '1') ? ' selected' : '',
            'pbLicenseOff' => self::sel($settings, 'powered_by_show_license', '1') ? '' : ' selected',
            'pbLinksOn'    => self::sel($settings, 'powered_by_show_links', '1') ? ' selected' : '',
            'pbLinksOff'   => self::sel($settings, 'powered_by_show_links', '1') ? '' : ' selected',
            // 程序包下载开关，缺省为开
            'pkgDlOn'      => self::sel($settings, 'package_download_enabled', '1') ? ' selected' : '',
            'pkgDlOff'     => self::sel($settings, 'package_download_enabled', '1') ? '' : ' selected',
        ]);
    }

    /**
     * 判断某个开关的当前值是否等于期望值。
     * 缺省走默认值（$default），这样数据库里没有这条记录时也有合理默认。
     */
    private static function sel(array $settings, string $key, string $default): bool
    {
        $v = (string)($settings[$key] ?? $default);
        return $v === $default;
    }

    public function save()
    {
        // 只收文字类设置：站点标志、首页主图这类图片直接写在主题模板里，
        // 不进后台，避免「存了个地址、前台却没人读」的悬空配置
        $data = $this->request->only([
            'site_name','site_name_en','site_url','icp_no','site_slogan','site_slogan_en',
            'site_address','site_phone','site_email',
            'seo_title','seo_keywords','seo_description',
            'seo_title_en','seo_keywords_en','seo_description_en',
            // 页脚署名：开关 + 自定义文案。镜像链接不走后台，统一在 config/version.php 维护。
            'powered_by_enabled','powered_by_show_version','powered_by_show_license','powered_by_show_links',
            'powered_by_label','powered_by_name','powered_by_url',
            // 程序包下载开关：控制前台「立即部署」按钮是下载还是跳指南
            'package_download_enabled'
        ], 'post');

        // 主题切换：只接受完整可用的主题，无效则整单拒绝
        $theme = trim((string)$this->request->post('theme', ''));
        $themeChanged = false;
        if ($theme !== '') {
            if (!isset(ThemeService::available()[$theme]) || !ThemeService::validate($theme)) {
                return json(['code' => 1, 'msg' => '主题不存在或模板不完整，已取消切换']);
            }
            $themeChanged = ($theme !== ThemeService::active());
            $data['theme'] = $theme;
        }

        SettingService::save($data);

        // 主题换了就把模板编译产物与设置缓存清掉。
        // 不少虚拟主机的 OPcache 常驻或 runtime 目录跨请求存活，不清就会出现
        // 「数据库里已切换，前台仍是旧主题」——这是环境问题，只能显式清一次。
        if ($themeChanged) {
            CacheService::clearRuntime();
        }

        return json(['code' => 0, 'msg' => '保存成功']);
    }
}
