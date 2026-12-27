<?php
// +----------------------------------------------------------------------
// | 版本与开源信息（页脚署名、开源协议链接的唯一真源）
// +----------------------------------------------------------------------
//
// 【为什么单独一个文件】
// 版本号、仓库地址、许可证这几样东西散落在 composer.json / README / 主题目录里，
// 迟早会改到一处忘了另一处：README 写着 v1.0.0，页脚写着 v0.9，用户一比就露馅。
// 集中在这里，改一处即可；README 与页脚都从这里取。
//
// 【github / packagist 为什么可以留空】
// 尚未建立的镜像留空时页脚不显示对应链接——
// 指向不存在的地址比不显示更糟，用户点进去是 404，只会以为项目已死。
// 镜像建好后把地址填进来即可，页脚自动多出该链接，无需改模板。

return [
    // 系统名称与版本号（页脚显示为「Powered by InsiteCMS v1.0.0」）
    'cms'      => 'InsiteCMS',
    'version'  => '1.0.0',

    // 开源协议
    'license'      => 'MIT',
    'license_url'  => 'https://gitee.com/lennyash/insitecms/blob/master/LICENSE.txt',

    // 主仓库（Gitee）——开源纯洁版，不是这个官网私库。
    // 页脚那个 Gitee 链接是给访客找源码用的，指向一个不公开的仓库等于把人堵在门外。
    'repo'     => 'https://gitee.com/lennyash/insitecms',

    // GitHub 镜像（Gitee 公库 Push 镜像已建立，页脚自动显示该链接）
    'github'   => 'https://github.com/lennyash/insitecms',

    // Packagist 包页（提交 Composer 包后填，页脚自动显示该链接）
    'packagist'=> 'https://packagist.org/packages/insiteyouth/insitecms',
];
