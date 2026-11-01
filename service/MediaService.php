<?php
declare(strict_types=1);

namespace app\service;

use app\model\Article;
use app\model\Media;
use app\model\Page;
use app\model\Product;
use app\model\Setting;
use think\facade\Filesystem;
use think\Model;

class MediaService
{
    /**
     * 扩展名 → 允许的内容 MIME（finfo 实测值）
     *
     * 值留空的扩展名不走 MIME 校验，改走 checkSvg()——见该方法注释。
     */
    private const MIME_MAP = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'svg'  => [],
    ];
    private const MAX_SIZE = 5 * 1024 * 1024; // 5MB，控制 1.2G 空间消耗

    /**
     * 上传图片：白名单校验 + 重命名存储 + 记录 media 表
     *
     * 【校验为什么必须是两层，且两层都不能信客户端】
     *  ① 扩展名来自上传文件名（客户端随便填）
     *  ② MIME 用 finfo 读【文件内容】判型，即 $file->getMime()
     *
     * 曾经的漏洞：只校验 $file->getOriginalMime()——那个值取的是
     * $_FILES['type']，请求方填什么就是什么；而落盘后缀又走
     * getOriginalExtension()（同样来自客户端文件名）。
     * 两头一凑，把 shell.php 谎报成 Content-Type: image/png 就能通过校验，
     * 以 .php 落进 Web 根下的 public/storage/，被 Apache 直接执行。
     * （已实测复现并清理。）
     *
     * 现在三层各自都能单独拦下那个 payload：
     *   扩展名白名单 → php 根本不在表里
     *   finfo 判型   → PHP 文件内容是 text/x-php，对不上 image/*
     *   setExtension → 落盘后缀强制取白名单值，不采信客户端文件名
     * 另在 public/storage/.htaccess 兜底禁执行（见该文件注释）。
     *
     * 存储路径按月分层：uploads/YYYYMM/
     * 早期版本全部堆在 uploads/，单目录文件过千后：
     *   1. 虚拟主机上单目录文件过多，ls/遍历明显变慢
     *   2. 万一将来要按时间批量清理或迁移（删某月的图 / 搬到图床），无从下手
     * 与 Typecho 迁移脚本产出的 /storage/YYYYMM/ 结构保持一致，两种来源可并存。
     *
     * 路径分隔符必须强制为正斜杠：
     * TP 的 hashName() 内部用 DIRECTORY_SEPARATOR 拼 md5 的两级子目录，
     * 在 Windows 开发机上那是反斜杠 \，会让入库 path 变成
     * uploads/202610\43\e99d....jpg 这种混合分隔符脏数据。
     * 后果不只是链接难看——\4、\e 会被 JS 字符串字面量当成转义序列吃掉，
     * 而且 media.path 与引用检查的精确匹配会失效，
     * 把正在使用的图误判成「孤儿图」建议删除。
     * 磁盘上依然按真实分隔符写入（putFile 内部会处理），只有入库与 URL 用 /。
     */
    public static function uploadImage($file): array
    {
        if (!$file || !$file->isValid()) {
            throw new \RuntimeException('无效的上传文件');
        }
        if ($file->getSize() > self::MAX_SIZE) {
            throw new \RuntimeException('图片不能超过 5MB');
        }

        // 第一层：扩展名白名单。UploadedFile::extension() 取的是客户端
        // 文件名里的后缀，所以这里只做「挡掉明显不该来的」，真正的判型在下面
        $ext = strtolower(trim($file->extension()));
        if (!isset(self::MIME_MAP[$ext])) {
            throw new \RuntimeException('仅支持 jpg/png/webp/gif/svg');
        }

        // 第二层：用 finfo 读文件内容判型。SVG 的 MIME 判型不稳
        // （同一份内容可能报 image/svg+xml / text/xml / text/plain），单独走 DOM 检查
        if ($ext === 'svg') {
            self::checkSvg($file);
        } else {
            $mime = $file->getMime();
            if (!in_array($mime, self::MIME_MAP[$ext], true)) {
                throw new \RuntimeException('文件内容与扩展名不符，或不是受支持的图片');
            }
        }

        // 第三层：落盘后缀强制取白名单值。
        // hashName() 默认拼 getOriginalExtension() 的后缀，不覆盖的话
        // 客户端文件名里的 .php 会原样出现在磁盘上——前两层就算漏了也还有这层
        $file->setExtension($ext);

        $dir = 'uploads/' . date('Ym');
        // md5 保证同名文件不重复落盘（TP 的 putFile 第二参为文件名规则）
        $path = self::normalizePath(
            Filesystem::disk('public')->putFile($dir, $file, 'md5')
        );

        $media = new Media();
        $media->save([
            'path'     => $path,
            'filename' => $file->getOriginalName(),
            'mime'     => $file->getOriginalMime(),
            'size'     => $file->getSize(),
        ]);
        return ['id' => (int)$media->id, 'url' => '/storage/' . $path];
    }

    /**
     * 管理员头像上传：复用 uploadImage 的「双层校验 + setExtension」安全底座，
     * 但【不进 media 表】，落盘到独立的 public/storage/avatars/ 目录。
     *
     * 与 uploadImage 的三点差异：
     *   ① 头像不是「可被正文引用的图」，不进媒体库，单独落盘便于按 uid 清理旧图
     *   ② 限定位图（jpg/png/webp/gif），不收 svg——
     *      头像在顶栏/个人中心多处用 <img> 直出，收 svg 既要过 DOM 检查又无收益，
     *      直接挡掉，缩小攻击面
     *   ③ 文件名带 uid 前缀，上传新头像时按前缀删掉该用户的旧图，避免无限堆积
     *
     * 安全底座与 uploadImage 完全一致（为什么两层都不能信客户端，见该方法注释）：
     *   扩展名白名单 → 挡掉不在表里的后缀（php 根本进不来）
     *   finfo 读内容判型 → 文件名谎报成 image/* 也过不了
     *   setExtension → 落盘后缀强制取白名单值
     * 落盘目录仍在 public/storage/ 下，受 .htaccess 兜底禁执行保护。
     *
     * @return array{url:string}
     */
    public static function uploadAvatar($file, int $uid): array
    {
        if (!$file || !$file->isValid()) {
            throw new \RuntimeException('无效的上传文件');
        }
        if ($file->getSize() > self::MAX_SIZE) {
            throw new \RuntimeException('头像图片不能超过 5MB');
        }

        // 头像只收位图：复用同样的两层校验，但 MIME 表去掉 svg
        $bitmap = [
            'jpg'  => ['image/jpeg'],
            'jpeg' => ['image/jpeg'],
            'png'  => ['image/png'],
            'webp' => ['image/webp'],
            'gif'  => ['image/gif'],
        ];
        $ext = strtolower(trim($file->extension()));
        if (!isset($bitmap[$ext])) {
            throw new \RuntimeException('头像仅支持 jpg/png/webp/gif');
        }
        $mime = $file->getMime();
        if (!in_array($mime, $bitmap[$ext], true)) {
            throw new \RuntimeException('文件内容与扩展名不符，或不是受支持的图片');
        }
        $file->setExtension($ext);

        // 先清掉该用户旧头像：avatars/{uid}-* 全部删掉（glob 不跨目录，不会误删他人）
        $base = app()->getRootPath() . 'public/storage/avatars/';
        if (is_dir($base)) {
            foreach (glob($base . $uid . '-*') ?: [] as $old) {
                if (is_file($old)) {
                    @unlink($old);
                }
            }
        }

        // 文件名带 uid 前缀 + 内容散列，保证同用户新头像替换旧文件、且不易碰撞
        $name = $uid . '-' . md5((string)$file->getRealPath() . microtime(true)) . '.' . $ext;
        $path = self::normalizePath(
            Filesystem::disk('public')->putFileAs('avatars', $file, $name)
        );
        return ['url' => '/storage/' . $path];
    }

    /**
     * SVG 内容检查（DOM 级解析，不是正则匹配）
     *
     * 【SVG 的风险到底在哪】
     * SVG 是「文本里能跑脚本」的格式。放在 <img src> 里浏览器不执行其中的
     * 脚本（img 是「安全上下文」加载），所以正常使用是没问题的；
     * 风险只在于有人【直接打开那个 URL】——那时它按文档解析，脚本会以
     * 本站源执行，配合 httponly=false 的会话 cookie 就能偷登录态。
     *
     * 【为什么用 DOMDocument 而不是正则】
     * 正则挡不住 <a xlink:href="javascript:...">、<animate attributeName="href"
     * values="javascript:...">、<set attributeName="onmouseover" ...> 这类变形；
     * 真解析之后逐节点查才可靠。且解析失败一律拒绝——
     * 上传一份坏 XML 本来也不该进媒体库。
     *
     * 禁用项：script / foreignObject / use 元素；on* 属性；
     * href/src 上的 javascript: 与非图片 data: 协议；style 里的
     * javascript: / @import / url( 外链。
     *
     * 不用 LIBXML_NOENT：那会把 &xxe; 这类实体展开成本地文件内容。
     * LIBXML_NONET 关掉解析期间的网络访问。
     */
    private static function checkSvg($file): void
    {
        // 没有 ext-dom 就无法做 DOM 级检查。这里选择【一律拒绝】而不是
        // 降级成正则扫一遍：宁可让 SVG 传不上去，也不能在「没验过」的情况下
        // 放进一个能跑脚本的格式。真需要 SVG 的站点，装个 php-xml 就有了
        // （PHP 默认编译选项里 dom 是开着的，多数虚拟主机都带）。
        if (!class_exists('DOMDocument')) {
            throw new \RuntimeException('服务器缺少 XML 解析扩展（php-xml），暂不支持上传 SVG');
        }

        $xml = file_get_contents($file->getRealPath(), false, null, 0, self::MAX_SIZE + 1);
        if ($xml === false || $xml === '') {
            throw new \RuntimeException('SVG 文件无法读取');
        }

        $dom = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            throw new \RuntimeException('SVG 文件不是合法的 XML');
        }

        $root = $dom->documentElement;
        if (!$root || strtolower($root->localName) !== 'svg') {
            throw new \RuntimeException('SVG 根元素必须是 <svg>');
        }

        $badElements = ['script', 'foreignobject', 'use', 'handler', 'listener'];
        $linkAttrs   = ['href', 'src', 'xlink:href'];

        /** @var \DOMElement $el */
        foreach ($dom->getElementsByTagName('*') as $el) {
            $name = strtolower($el->localName);
            if (in_array($name, $badElements, true)) {
                throw new \RuntimeException("SVG 含有不允许的元素 <{$name}>");
            }
            foreach ($el->attributes as $attr) {
                $an = strtolower($attr->name);
                $av = trim($attr->value);

                // 事件处理器：onload / onclick / onbegin ...
                if (str_starts_with($an, 'on')) {
                    throw new \RuntimeException("SVG 含有不允许的属性 {$an}");
                }

                // SMIL 动画能在【渲染时】凭空造出一个 href 或事件属性：
                //   <animate attributeName="href" values="javascript:alert(1)"/>
                // 只查静态 href 拦不住这种，所以动画目标属性一并管起来
                if ($an === 'attributename') {
                    $t = strtolower($av);
                    if (str_starts_with($t, 'on') || in_array($t, $linkAttrs, true)) {
                        throw new \RuntimeException("SVG 动画不允许修改属性 {$av}");
                    }
                }

                if (in_array($an, $linkAttrs, true)) {
                    $v = strtolower($av);
                    if (str_starts_with($v, 'javascript:')
                        || (str_starts_with($v, 'data:') && !str_starts_with($v, 'data:image/'))) {
                        throw new \RuntimeException("SVG 的 {$an} 含不允许的协议");
                    }
                }
                if ($an === 'style') {
                    $v = strtolower($av);
                    // url(#id) 是 SVG 内部引用（渐变/裁剪路径），必须放行；
                    // 只拦指向外部或带脚本的。
                    // 定界符用 ~ 不用 #：pattern 里要匹配字面量 #，用 # 作定界符
                    // 会被 PCRE 当场截断（曾因此把 (?!...) 整段当成修饰符解析）
                    if (str_contains($v, 'javascript:') || str_contains($v, '@import')
                        || preg_match('~url\(\s*["\']?\s*(?!#|data:image/)~', $v)) {
                        throw new \RuntimeException('SVG 的 style 含不允许的外链');
                    }
                }
            }
        }
    }

    /**
     * 统计一张图片被哪些内容引用（删除前预警用）
     *
     * 覆盖全部含图字段：文章 cover+content、产品 cover+gallery+content、单页 content。
     * 历史 bug 只查 articles，导致删掉单页或产品正在用的图 → 线上裂图。
     *
     * 注意：pages 表没有 cover 字段（单页无封面概念），必须按表声明字段，
     * 不能三张表统一 where('cover')，否则 SQL 报 no such column。
     *
     * @return array{cover:int, body:int, total:int}
     */
    public static function usage(string $path): array
    {
        // 归一化：Windows 时代入库的 path 带反斜杠，直接拿去 like 匹配会漏检
        $path = self::normalizePath($path);
        $url  = '/storage/' . $path;
        $like = '%' . $url . '%';
        $cover = 0;
        $body  = 0;

        foreach (self::targets() as $model => $_) {
            $fields = self::fieldsOf($model);
            if (in_array('cover', $fields, true)) {
                // 封面用「归一化后逐条比对」而不是 where('cover', $url) 精确匹配：
                // 精确匹配漏掉两种真实存在的数据——封面存的是带域名的完整 URL、
                // 或带 ?v=123 缓存参数。与列表页的 usageMap() 保持同一口径，
                // 否则列表显示「已引用 1 处」而这里返回 0，删除检查形同虚设。
                foreach ($model::where('cover', '<>', '')->column('cover') as $raw) {
                    if (self::stripUrlPrefix((string)$raw) === $path) {
                        $cover++;
                    }
                }
            }
            if (in_array('content', $fields, true)) {
                $body += $model::where('content', 'like', $like)->count();
            }
        }
        // 产品图集是 JSON 数组，元素就是和 cover 一样的完整 URL（带 /storage/ 前缀）。
        // 这里用裸 path 再 LIKE 一次，是为了同时兼容历史上按裸路径入库的数据。
        if (in_array('gallery', self::fieldsOf(Product::class), true)) {
            $bare = '%' . ltrim((string)$path, '/') . '%';
            $body += Product::where('gallery', 'like', $bare)->count();
        }

        return ['cover' => $cover, 'body' => $body, 'total' => $cover + $body];
    }

    /**
     * 引用明细（用于删除确认时告诉用户「哪几篇在用」，方便他去替换）
     *
     * 标题字段按模型不同：文章/单页是 title，产品是 name——统一兜底避免空标题。
     *
     * @return array<int, array{type:string, title:string, url:string}>
     */
    public static function usageDetails(string $path): array
    {
        // 与 usage() 保持同一口径，避免明细与计数对不上
        $path = self::normalizePath($path);
        $url  = '/storage/' . $path;
        $like = '%' . $url . '%';
        $out   = [];

        foreach (self::targets() as $model => [$label, $route, $titleField]) {
            $fields = self::fieldsOf($model);
            $rows   = [];
            if (in_array('cover', $fields, true)) {
                // 与 usage() 同一口径：归一化后比对，避免完整 URL / 带 ?v= 的封面漏检
                foreach ($model::where('cover', '<>', '')->select()->toArray() as $row) {
                    if (self::stripUrlPrefix((string)($row['cover'] ?? '')) === $path) {
                        $rows[] = $row;
                    }
                }
            }
            if (in_array('content', $fields, true)) {
                $rows = array_merge($rows, $model::where('content', 'like', $like)->select()->toArray());
            }
            foreach ($rows as $row) {
                $out[] = [
                    'type'  => $label,
                    'title' => (string)($row[$titleField] ?? ''),
                    'url'   => $route,
                ];
            }
        }

        // 产品图集：JSON 数组，元素为完整 URL（带 /storage/ 前缀）；
        // 按裸 path LIKE 兼容历史数据
        if (in_array('gallery', self::fieldsOf(Product::class), true)) {
            $bare = '%' . ltrim((string)$path, '/') . '%';
            foreach (Product::where('gallery', 'like', $bare)->select()->toArray() as $row) {
                $out[] = [
                    'type'  => '产品',
                    'title' => (string)($row['name'] ?? ''),
                    'url'   => '/product',
                ];
            }
        }

        return $out;
    }

    /**
     * 引用检查的目标表：[模型类 => [类型名, 后台路由, 标题字段]]
     * @return array<class-string, array{0:string,1:string,2:string}>
     */
    private static function targets(): array
    {
        return [
            Article::class => ['文章', '/admin/article', 'title'],
            Page::class    => ['单页', '/admin/page',    'title'],
            Product::class => ['产品', '/product',         'name'],
        ];
    }

    // ============================================================
    //  路径归一化（跨平台一致：入库、URL、引用比对全部用正斜杠）
    // ============================================================

    /**
     * 把存储路径统一成正斜杠形态
     *
     * TP 的 hashName() 用 DIRECTORY_SEPARATOR 拼 md5 两级子目录，
     * Windows 开发机上会产出 uploads/202610\43\e99d....jpg 这种
     * 混合分隔符脏数据。入库前统一成 /，保证：
     *   1. Windows 与 Linux 产出完全一致，跨环境迁移不会对不上
     *   2. URL 放进 HTML 属性或 JS 字符串字面量时不被反斜杠转义吃掉
     *   3. media.path 与引用检查的精确匹配可靠，不会误判孤儿图
     *
     * 同时兜住重复斜杠与首尾空白——历史脏数据与手工导入都可能出现。
     */
    public static function normalizePath(string $path): string
    {
        $p = str_replace('\\', '/', trim($path));
        $p = preg_replace('#/{2,}#', '/', $p);
        return ltrim((string)$p, '/');
    }

    /**
     * 读模型对应表的实际字段（避免对不存在的列做 where，SQLite/MySQL 都会直接报错）
     *
     * pages 表没有 cover（单页无封面概念），products/articles 有——
     * 必须按真实字段判断，不能三张表统一 where('cover')。
     *
     * 注意两处易错点：
     *  1. db() 是 Model 的【实例】方法（model\concern\DbConnect），
     *     写成 $model::db() 会被 PHP 当作静态调用 public 非静态方法 → 直接抛 Error，
     *     一旦被 catch 吞掉就退化成「假定有 cover」，正是 no such column: cover 的来源。
     *     所以必须 new 出一个实例再取查询对象。
     *  2. Connection::getTableFields() 返回的是【字段名列表】 ['id','title',...]，
     *     不是 [字段 => 类型] 映射。对它 array_keys() 会得到 [0,1,2,...]，
     *     in_array('cover', ...) 永远为 false，引用检查静默失效（计数恒为 0）。
     *
     * @return array<int, string>
     */
    private static function fieldsOf(string $model): array
    {
        try {
            /** @var Model $instance */
            $instance = new $model();
            $query    = $instance->db();
            // getTable() 返回带前缀的完整表名，getTableFields() 需要它
            return array_values($query->getConnection()->getTableFields($query->getTable()));
        } catch (\Throwable $e) {
            // 连表结构都读不到（表不存在 / 无权限）时不做任何图字段查询，
            // 宁可漏报也不能让删除前的引用检查整体报错
            return [];
        }
    }

    // ============================================================
    //  容量统计（1.2G 空间约束下的「还剩多少」看板）
    // ============================================================

    /**
     * 默认配额：1200MB。虚拟主机给的 1.2G 是硬约束，
     * 传到一半被 FTP/面板截断是最难排查的问题，所以必须在后台可见。
     * 存settings 表 media_quota_mb 键，可改，不写死在代码里。
     */
    private const DEFAULT_QUOTA_MB = 1200;

    /**
     * 媒体库容量统计
     *
     * @return array{
     *   files:int, bytes:int, quota_bytes:int, used_percent:float, free_bytes:int,
     *   orphan_files:int, orphan_bytes:int,
     *   by_month:array<int, array{month:string, files:int, bytes:int}>,
     *   by_type:array<string, array{files:int, bytes:int}>
     * }
     */
    public static function stats(?array $usageMap = null): array
    {
        $rows = Media::field('path,mime,size,created_at')->select()->toArray();

        $files = count($rows);
        $bytes = 0;
        $byMonth = [];
        $byType  = [];
        foreach ($rows as $r) {
            $size = (int)($r['size'] ?? 0);
            $bytes += $size;

            // 按月聚合：新图存 uploads/YYYYMM/，直接从事务时间取更稳
            // （老数据可能没按月分层，created_at 仍能给出正确月份）
            $month = substr((string)($r['created_at'] ?? ''), 0, 7);
            if ($month === '' || !preg_match('/^\d{4}-\d{2}$/', $month)) {
                $month = '未知';
            }
            if (!isset($byMonth[$month])) {
                $byMonth[$month] = ['month' => $month, 'files' => 0, 'bytes' => 0];
            }
            $byMonth[$month]['files']++;
            $byMonth[$month]['bytes'] += $size;

            $mime = (string)($r['mime'] ?? '');
            $mime = $mime !== '' ? $mime : '未知';
            if (!isset($byType[$mime])) {
                $byType[$mime] = ['files' => 0, 'bytes' => 0];
            }
            $byType[$mime]['files']++;
            $byType[$mime]['bytes'] += $size;
        }
        // 月份倒序：最近的放前面，符合查看习惯
        krsort($byMonth);
        arsort($byType);

        $quotaBytes = self::quotaBytes();
        $usedPercent = $quotaBytes > 0 ? round($bytes / $quotaBytes * 100, 2) : 0.0;

        // 孤儿图：media 表有记录，但文章/单页/产品都没引用
        $orphan = self::orphanStats($rows, $usageMap);

        return [
            'files'         => $files,
            'bytes'         => $bytes,
            'quota_bytes'   => $quotaBytes,
            'free_bytes'    => max(0, $quotaBytes - $bytes),
            'used_percent'  => $usedPercent,
            'orphan_files'  => $orphan['files'],
            'orphan_bytes'  => $orphan['bytes'],
            'by_month'      => array_values($byMonth),
            'by_type'       => $byType,
        ];
    }

    /**
     * 配额上限（字节）。取 settings.media_quota_mb，缺省或非法则用默认 1200MB。
     */
    public static function quotaBytes(): int
    {
        $mb = self::DEFAULT_QUOTA_MB;
        try {
            /** @var Setting|null $row */
            $row = Setting::where('key', 'media_quota_mb')->find();
            if ($row) {
                $v = (int)trim((string)$row->value);
                if ($v > 0) {
                    $mb = $v;
                }
            }
        } catch (\Throwable $e) {
            // settings 表读不到就用默认值，统计不该因为配置缺失而整体失败
        }
        return $mb * 1024 * 1024;
    }

    /**
     * 孤儿图 ID 清单（媒体库列表页逐项标记 + 「只看未引用」筛选用）
     *
     * 【为什么不逐条调usage()】
     * usage() 每张图要查文章/单页/产品三张表，24 条一页就是 72 次查询；
     * 图多时媒体库页面直接把 PHP 拖死。
     * 这里复用 usageMap()：全量捞出「正在被引用」的路径表，
     * 再与 media 表取差集，查询数固定为 4，与图片数量无关。
     *
     * @param array<string, array>|null $usageMap 已算好的引用表，传入可省一次全量扫描
     * @return array{ids: array<int,int>, bytes:int}
     */
    public static function orphanIndex(?array $usageMap = null): array
    {
        $rows = Media::field('id,path,size')->select()->toArray();
        if (!$rows) {
            return ['ids' => [], 'bytes' => 0];
        }
        $referenced = $usageMap ?? self::usageMap();
        $ids   = [];
        $bytes = 0;
        foreach ($rows as $r) {
            $path = self::normalizePath((string)($r['path'] ?? ''));
            if ($path === '' || !isset($referenced[$path])) {
                $ids[]  = (int)$r['id'];
                $bytes += (int)($r['size'] ?? 0);
            }
        }
        return ['ids' => $ids, 'bytes' => $bytes];
    }

    /**
     * 找出没人用的图（可直接删除回收空间）
     *
     * 【性能】不能对每张图调一次 usage()——那是 N+1 查询，几千张图会直接超时。
     * 改成三次全表扫描把所有被引用的路径一次性捞出来，在内存里做交集比对，
     * 查询数固定为 3，与图片数量无关。
     *
     * @param array<int, array> $rows media 表全部记录
     * @param array<string, array>|null $usageMap 已算好的引用表，传入可省一次全量扫描
     * @return array{files:int, bytes:int}
     */
    private static function orphanStats(array $rows, ?array $usageMap = null): array
    {
        $referenced = $usageMap ?? self::usageMap();
        $files = 0;
        $bytes = 0;
        foreach ($rows as $r) {
            // 归一化后再比对：Windows 时代入库的 path 可能带反斜杠，
            // 不处理就会匹配不上引用集合，把在用的图误报成可回收
            $path = self::normalizePath((string)($r['path'] ?? ''));
            if ($path === '' || !isset($referenced[$path])) {
                // 未被引用 = 可安全删除回收
                $files++;
                $bytes += (int)($r['size'] ?? 0);
            }
        }
        return ['files' => $files, 'bytes' => $bytes];
    }

    /**
     * 引用关系表：路径 => 该图被引用的处数明细
     *
     * 【这是全站引用检测的唯一数据源】
     * cover 精确匹配 + content/gallery 内路径提取，两处合并成一份
     * 「路径 => 引用处数」表。媒体库的「未引用」标记、容量看板的可回收统计、
     * 删除前的引用检查，全部基于这一份扫描结果，口径天然一致。
     *
     * 之所以不按图片逐个查（usage() 那条路），是因为那是 N+1 查询：
     * 一页 24 张图就是 72 次查询，几千张图直接把 PHP 拖死。
     * 这里固定 4 次查询（3 张表 + gallery），与图片数量无关。
     *
     * @return array<string, array{cover:int, body:int, total:int}>
     */
    public static function usageMap(): array
    {
        $map = [];

        $bump = function (string $path, string $kind) use (&$map): void {
            if ($path === '') {
                return;
            }
            if (!isset($map[$path])) {
                $map[$path] = ['cover' => 0, 'body' => 0, 'total' => 0];
            }
            $map[$path][$kind]++;
            $map[$path]['total']++;
        };

        foreach (self::targets() as $model => $_) {
            $fields = self::fieldsOf($model);

            if (in_array('cover', $fields, true)) {
                foreach ($model::where('cover', '<>', '')->column('cover') as $url) {
                    $bump(self::stripUrlPrefix((string)$url), 'cover');
                }
            }

            if (in_array('content', $fields, true)) {
                // 只取含 /storage/ 的记录，避免把整站正文都拉进内存
                $contents = $model::where('content', 'like', '%/storage/%')->column('content');
                foreach ($contents as $html) {
                    foreach (self::extractPaths((string)$html) as $p) {
                        $bump($p, 'body');
                    }
                }
            }
        }

        // 产品图集：JSON 数组，存的是裸路径
        if (in_array('gallery', self::fieldsOf(Product::class), true)) {
            foreach (Product::where('gallery', '<>', '')->column('gallery') as $json) {
                foreach (self::extractPaths((string)$json) as $p) {
                    $bump($p, 'body');
                }
            }
        }

        return $map;
    }

    /**
     * 从 HTML / JSON 文本里抠出所有 storage 图片路径
     *
     * 同时兼容两种写法：
     *   <img src="/storage/uploads/xxx.png">     正文 HTML
     *   ["/storage/uploads/xxx.png", ...]        图集 JSON 数组
     * 用正则而非 html_entity_decode 后手工解析——路径里出现的 & 极少，
     * 而引号/尖括号才是真正需要转义和切分的边界。
     *
     * @return array<int, string>
     */
    public static function extractPaths(string $text): array
    {
        if ($text === '' || strpos($text, '/storage/') === false) {
            return [];
        }
        $out = [];
        // 匹配 /storage/ 之后到引号、尖括号、空白、反斜杠为止的一段
        if (preg_match_all('#/storage/([^"\'<>\\\\\s\\\\]+)#', $text, $m)) {
            foreach ($m[1] as $seg) {
                $p = self::stripUrlPrefix('/storage/' . $seg);
                if ($p !== '') { $out[$p] = true; }
            }
        }
        return array_keys($out);
    }

    /**
     * 去掉 URL 前缀与查询串，得到 media.path 口径的裸路径
     *
     * 【为什么必须用这一个函数】
     * 封面字段在库里可能是三种形态：
     *   /storage/uploads/x.jpg            站内绝对路径
     *   https://example.com/storage/...  带域名的完整 URL
     *   /storage/uploads/x.jpg?v=123     带缓存参数
     * 只有归一化后得到的裸路径，才能与 media.path 一对一比对。
     * 各处自己写 ltrim('/') 会在带域名/带参数时对不上，
     * 结果是「明明在用却算成孤儿」——这正是首页旧实现的口径偏差。
     */
    public static function stripUrlPrefix(string $url): string
    {
        $p = $url;
        // 可能带完整域名
        if (preg_match('#/storage/(.+)$#', $p, $m)) {
            $p = $m[1];
        }
        // 去掉 ?v=123 这类缓存参数与残留锚点
        $p = preg_replace('/[?#].*$/', '', $p);
        // 最后统一分隔符：正文里可能存着 Windows 时代留下的反斜杠路径，
        // 不归一化就匹配不上media.path，正在用的图会被误判成孤儿
        return self::normalizePath((string)$p);
    }

    /**
     * 字节数格式化为人类可读（与 Media::formatSize 同口径，抽出来共用）
     */
    public static function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) { return '0 B'; }
        if ($bytes < 1024) { return $bytes . ' B'; }
        if ($bytes < 1024 * 1024) { return round($bytes / 1024, 1) . ' KB'; }
        if ($bytes < 1024 * 1024 * 1024) { return round($bytes / 1048576, 2) . ' MB'; }
        return round($bytes / 1073741824, 2) . ' GB';
    }
}
