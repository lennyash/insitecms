<?php
declare(strict_types=1);

namespace app\service;

use ZipArchive;

/**
 * 完整程序压缩包（发布包）生成
 *
 * 【为什么运行时动态打包，而不是把 zip 存进仓库】
 *   存静态 zip 有三个硬伤：
 *     1. 改一行代码就得重新生成并提交二进制，git diff 立刻变成噪音；
 *     2. 二进制一旦入库就很难回溯「这个包对应哪次提交」；
 *     3. 最要命的是——包会过期。用户下载到的是上个版本的程序，
 *        却在页面上看到的是新版本的功能说明，这种不一致比没有下载更糟。
 *   动态打包保证「下载到的永远是当前这份代码」，且仓库里一个二进制都不留。
 *
 * 【包内容：白名单而非黑名单】
 *   黑名单（排除 .git、runtime、.env）迟早会漏——今天没人往 config/ 里放
 *   一个 .env.production，明天就有了。白名单是「只放我明确知道该放的东西」，
 *   新增目录默认不进包，这是安全侧的默认值。
 *
 * 【必须排除的东西，理由各不相同】
 *   - .env            含数据库密码。包里给的是 .env.example，用户照着填。
 *   - runtime/        含日志、模板编译缓存，以及 backups/ 里的数据库备份
 *                     （users 表密码哈希 + 全量业务数据）。绝不能外流。
 *   - .git/           13MB 且暴露提交历史，没有部署价值。
 *   - storage/uploads 站点运行期的用户上传物。发布包应干净起步。
 *   - vendor/         4.5MB，但**必须包含**——目标主机没有 Composer，
 *                     少了它整站跑不起来。
 *
 * 【缓存与并发】
 *   打包要遍历 1400+ 个文件、压缩出 2MB 左右的 zip，不适合每次点击都做。
 *   做法是按「文件清单 + 大小 + 修改时间」算指纹，写进 runtime/packages/：
 *     - 指纹一致 → 直接复用已有 zip，零成本；
 *     - 指纹不一致 → 重新打包。
 *   指纹变了通常意味着代码改过，这时候给出新包正是想要的。
 *
 * 【并发安全】
 *   两个访客同时点下载会同时进入打包逻辑，写同一个 zip 文件，
 *   产物可能损坏（用户解压到一半报「unexpected end of file」）。
 *   用 flock 独占锁串行化：拿到锁的人负责打包，后来者等它完成后
 *   直接复用结果。
 */
class PackageService
{
    /** 打包产物目录（相对项目根）。Web 根是 public/，这里天然不可达 */
    private const DIR = 'runtime/packages/';

    /**
     * 纳入打包的顶层条目（白名单）
     *
     * 目录：app/config/database/docs/extend/public/service/themes/think/vendor
     * 文件：composer.json/composer.lock/LICENSE.txt/README.md/.env.example
     *
     * .env.example 而不是 .env——包里必须有一份「该填什么」的模板，
     * 但绝不能带真密码。
     */
    private const INCLUDE = [
        'app',
        'config',
        'database',
        'docs',
        'extend',
        'public',
        'service',
        'themes',
        'think',
        'vendor',
        'composer.json',
        'composer.lock',
        'LICENSE.txt',
        'README.md',
        '.env.example',
    ];

    /** 任意层级都要跳过的目录名 */
    private const SKIP_DIRS = [
        '.git',
        'node_modules',
        '.idea',
        '.vscode',
    ];

    /** 任意层级都要跳过的文件名（.env 是最要紧的一个） */
    private const SKIP_FILES = [
        '.env',
        '.DS_Store',
        'Thumbs.db',
    ];

    /** 任意层级都要跳过的文件后缀 */
    private const SKIP_SUFFIX = [
        '.log',
    ];

    /**
     * public/storage 下的例外处理
     *
     * 站点运行期的用户上传物（uploads/、avatars/）不进包，
     * 但这两个目录本身要保留——空的目录也得在包里，
     * 否则用户解压后第一次传图就会因为目录不存在而失败。
     * 而 storage/.htaccess（禁止执行上传文件）必须留着，它是安全件不是数据。
     */
    private const STORAGE_KEEP_FILES = [
        '.htaccess',
        '.gitignore',
    ];

    /** storage 下要保留空结构的目录 */
    private const STORAGE_EMPTY_DIRS = [
        'public/storage/uploads',
        'public/storage/avatars',
    ];

    /** zip 内的顶层目录名。解压后得到 insitecms/ 文件夹，而不是一堆散件 */
    private const ZIP_ROOT = 'insitecms/';

    // ============================================================
    //  公开 API
    // ============================================================

    /**
     * 是否允许下载程序包
     *
     * 【为什么要有这个开关】
     * 部署到客户自己的服务器上时，站点根目录里可能有对方二开的代码，
     * 甚至硬编码了第三方 API 密钥。动态打包会把它们一并打进去。
     * 官方站点当然要开着，但别人的站得由站长自己决定。
     */
    public static function enabled(): bool
    {
        // 缺省关闭（fail-closed）：官方站内容就绪后在后台显式开启；
        // 没有这条设置（老库升级、新站未导入种子）时宁可少一个下载入口，
        // 也不能把未完善的站点内容打包发出去。
        $settings = SettingService::all();
        if (!array_key_exists('package_download_enabled', $settings)) {
            return false;
        }
        $v = strtolower(trim((string)$settings['package_download_enabled']));
        if ($v === '') {
            return false;
        }
        return !in_array($v, ['0', 'false', 'off', 'no'], true);
    }

    /**
     * 下载地址
     *
     * @param string $fallback 功能被关闭时的回落地址（通常是部署指南页）。
     *                         按钮 href 不能是空串——空 href 在部分浏览器里
     *                         会被当成「刷新当前页」，用户点了毫无反应，
     *                         又不知道出了什么事。给个明确的回落页更稳。
     */
    public static function downloadUrl(string $fallback = ''): string
    {
        return self::enabled() ? '/download/package' : $fallback;
    }

    /** 下载文件名，含版本号。用户存到本地一眼能看出是哪个版本 */
    public static function filename(): string
    {
        $name = (string)config('version.cms', 'InsiteCMS');
        $ver  = (string)config('version.version', '');
        return $name . ($ver !== '' ? '-v' . $ver : '') . '.zip';
    }

    /**
     * 打包（带缓存），返回产物路径
     *
     * @return string zip 文件绝对路径
     * @throws \RuntimeException 打包失败时抛出，调用方转成 500
     */
    public static function build(): string
    {
        $dir = root_path() . self::DIR;
        self::ensureDir($dir);

        $zipPath  = $dir . self::filename();
        $metaPath = $zipPath . '.meta';

        // 拿锁串行化：并发下载时只有一个人真正打包，其余复用结果
        $lock = fopen($dir . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('无法创建打包锁文件，请检查 runtime/ 目录写权限');
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('无法获取打包锁，请稍后重试');
            }

            // 文件清单只扫一次：指纹与打包用的是同一份列表，
            // 分开扫等于把 stat 开销翻倍（1400+ 个文件）
            $files = self::collect();

            // 拿到锁后再看缓存：等锁期间别人可能已经打好了
            $fingerprint = self::fingerprint($files);
            if (self::cacheValid($zipPath, $metaPath, $fingerprint)) {
                return $zipPath;
            }

            self::pack($zipPath, $files, $fingerprint, $metaPath);

            return $zipPath;
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /**
     * 产物信息（体积、文件数）
     *
     * 【为什么不实时遍历统计】
     *   实时数一遍要 stat 1400+ 个文件。页面展示只需要「大约多大」，
     *   而压缩后的 zip 体积只有等真的打出来才知道——所以这里读打包时
     *   写下的 meta，还没打过包时如实显示「—」，而不是给个猜的数。
     *
     * @return array{size:int, size_text:string, files:int}
     */
    public static function info(): array
    {
        $metaPath = root_path() . self::DIR . self::filename() . '.meta';
        $data     = is_file($metaPath) ? (json_decode((string)@file_get_contents($metaPath), true) ?: []) : [];

        $size = (int)($data['size'] ?? 0);

        return [
            'size'      => $size,
            'size_text' => self::formatBytes($size),
            'files'     => (int)($data['files'] ?? 0),
        ];
    }

    // ============================================================
    //  内部实现
    // ============================================================

    /**
     * 打包产物目录的 .htaccess
     *
     * runtime/ 正常 vhost 下不可达，但面板只给站点根目录时（真有人这么干）
     * runtime/ 就变成 HTTP 可达，而这里躺着完整源码。
     * 跟 BackupService 同样的双版本语法，IfModule 自动选用。
     */
    private const HTACCESS = <<<'HT'
# 程序包目录：存放可下载的完整源码 zip，禁止任何 HTTP 访问。
# 正常 vhost 下 runtime/ 在 Web 根之外，本就不可达；这里只是防
# 「面板只给站点根目录」这类误配导致的源码泄露。
<IfModule mod_authz_core.c>
  Require all denied
</IfModule>
<IfModule mod_authz_host.c>
  Deny from all
</IfModule>
HT;

    /** 创建目录并写 .htaccess 兜底 */
    private static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建打包目录，请检查 runtime/ 目录写权限');
        }

        $ht = $dir . '.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, self::HTACCESS);
        }
    }

    /**
     * 收集待打包的文件清单
     *
     * @return array<int, array{abs:string, entry:string, dir?:bool}>
     */
    private static function collect(): array
    {
        $root  = root_path();
        $files = [];

        foreach (self::INCLUDE as $name) {
            $abs = $root . $name;

            if (is_file($abs)) {
                $files[] = ['abs' => $abs, 'entry' => self::ZIP_ROOT . $name];
                continue;
            }
            if (!is_dir($abs)) {
                continue;
            }

            $before = count($files);
            self::walk($abs, self::ZIP_ROOT . $name . '/', $files);

            // 空目录（如 extend/）在 zip 里也要有，否则解压后少一层结构
            if (count($files) === $before) {
                $files[] = ['abs' => $abs, 'entry' => self::ZIP_ROOT . $name . '/', 'dir' => true];
            }
        }

        // storage 下的上传目录：保留空目录结构，但不收文件
        foreach (self::STORAGE_EMPTY_DIRS as $dir) {
            if (is_dir($root . $dir)) {
                $files[] = ['abs' => $root . $dir, 'entry' => self::ZIP_ROOT . $dir . '/', 'dir' => true];
            }
        }

        return $files;
    }

    /**
     * 递归收集目录下的文件
     *
     * @param string $dir    当前目录绝对路径
     * @param string $prefix zip 内路径前缀（已含结尾 /）
     * @param array  $files  收集结果（引用传递）
     */
    private static function walk(string $dir, string $prefix, array &$files): void
    {
        $items = @scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $abs = $dir . '/' . $item;

            if (is_dir($abs)) {
                if (in_array($item, self::SKIP_DIRS, true)) {
                    continue;
                }
                self::walk($abs, $prefix . $item . '/', $files);
                continue;
            }

            if (!is_file($abs)) {
                continue;
            }

            if (in_array($item, self::SKIP_FILES, true)) {
                continue;
            }

            foreach (self::SKIP_SUFFIX as $suffix) {
                if (str_ends_with(strtolower($item), $suffix)) {
                    continue 2;
                }
            }

            // 上传目录里的文件整个不要（用户数据不进发布包）
            if (self::isUnderStorageUploads($abs)) {
                continue;
            }

            // storage 根下只保留保护文件（.htaccess / .gitignore）
            if (self::isStorageRoot($dir) && !in_array($item, self::STORAGE_KEEP_FILES, true)) {
                continue;
            }

            $files[] = ['abs' => $abs, 'entry' => $prefix . $item];
        }
    }

    /** 判断目录是否为 public/storage 根 */
    private static function isStorageRoot(string $dir): bool
    {
        return str_ends_with(str_replace('\\', '/', $dir), '/public/storage');
    }

    /** 判断文件是否位于 public/storage/uploads 或 avatars 之下 */
    private static function isUnderStorageUploads(string $abs): bool
    {
        $norm = str_replace('\\', '/', $abs);
        return str_contains($norm, '/public/storage/uploads/')
            || str_contains($norm, '/public/storage/avatars/');
    }

    /**
     * 内容指纹：文件清单 + 大小 + 修改时间
     *
     * 只看清单不看内容哈希——1400 个文件全量 md5 每次点击都要跑一遍，
     * 慢且无必要。mtime + size 变化足以反映「代码动过」。
     *
     * @param array $files collect() 的结果
     */
    private static function fingerprint(array $files): string
    {
        $lines = [];
        foreach ($files as $f) {
            if (!empty($f['dir'])) {
                continue;
            }
            $lines[] = $f['entry'] . '|' . filesize($f['abs']) . '|' . filemtime($f['abs']);
        }
        sort($lines);
        return sha1(implode("\n", $lines));
    }

    /** 缓存是否仍然有效 */
    private static function cacheValid(string $zipPath, string $metaPath, string $fingerprint): bool
    {
        if (!is_file($zipPath) || !is_file($metaPath)) {
            return false;
        }
        $meta = @file_get_contents($metaPath);
        if ($meta === false) {
            return false;
        }
        $data = json_decode($meta, true);
        if (!is_array($data) || ($data['fingerprint'] ?? '') !== $fingerprint) {
            return false;
        }
        // 产物被截断过（比如上次打包中途磁盘满）也当失效，重新打
        return (int)($data['size'] ?? 0) === (int)filesize($zipPath);
    }

    /**
     * 真正执行打包
     *
     * @param string $zipPath     产物路径
     * @param array  $files       文件清单
     * @param string $fingerprint 内容指纹，写进 meta 供下次比对
     * @param string $metaPath    meta 文件路径
     */
    private static function pack(string $zipPath, array $files, string $fingerprint, string $metaPath): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new \RuntimeException('当前 PHP 未启用 zip 扩展，无法生成程序包');
        }

        // 打包 1400 个文件、几 MB 数据，共享主机的默认 30s 超时不够用
        @set_time_limit(0);

        // 先写临时文件再改名：避免打包中途失败留下半个坏 zip
        // 被当成有效缓存（下次下载得到的是残包，解压报 unexpected end of file）
        $tmp = $zipPath . '.tmp';

        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('无法创建 zip 文件，请检查 runtime/ 目录写权限');
        }

        $count = 0;

        foreach ($files as $f) {
            if (!empty($f['dir'])) {
                // addEmptyDir 不接受结尾斜杠，传过去会在 zip 里建出
                // "public/storage/uploads//" 这样的双斜杠目录名
                $zip->addEmptyDir(rtrim($f['entry'], '/'));
                continue;
            }
            // 显式指定 deflate：个别环境默认 store，会让包体积翻倍
            $zip->addFile($f['abs'], $f['entry']);
            $zip->setCompressionName($f['entry'], ZipArchive::CM_DEFLATE);
            $count++;
        }

        if (!$zip->close()) {
            @unlink($tmp);
            throw new \RuntimeException('zip 写入失败，请检查磁盘剩余空间');
        }

        if (!@rename($tmp, $zipPath)) {
            @unlink($tmp);
            throw new \RuntimeException('无法生成程序包文件，请检查磁盘剩余空间');
        }

        @file_put_contents($metaPath, json_encode([
            'fingerprint' => $fingerprint,
            'size'        => (int)filesize($zipPath),
            'files'       => $count,
            'built_at'    => time(),
        ], JSON_UNESCAPED_UNICODE));
    }

    /** 字节数转可读文本 */
    private static function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '—';
        }
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $v = (float)$bytes;
        while ($v >= 1024 && $i < count($units) - 1) {
            $v /= 1024;
            $i++;
        }
        return ($i === 0 ? (string)(int)$v : number_format($v, 1)) . ' ' . $units[$i];
    }
}
