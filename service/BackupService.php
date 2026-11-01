<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Cache;
use think\facade\Config;
use think\facade\Db;

/**
 * 数据库备份 / 恢复
 *
 * 【为什么用 PHP 导出，不用 mysqldump】
 *   部署目标是西部数码虚拟主机：没有 shell、不能执行外部命令，
 *   mysqldump 这条路直接堵死。整套导入导出必须跑在 PHP 里。
 *   导出 = SHOW TABLES 拿表清单 → SHOW CREATE TABLE 拿结构 →
 *   逐表 SELECT 分批读数据 → 手工拼 INSERT。恢复 = 反过来执行。
 *
 * 【为什么备份放 runtime/backups/，绝不放 public/】
 *   备份里有 users 表的密码哈希——虽然是 bcrypt 拖不动，但配合
 *   其他敏感配置（settings）就是一份完整的站点数据包。放进
 *   public/（Web 根）等于任何人猜到 URL 就能下载整库。
 *   runtime/ 在 Web 根之外，正常 vhost 下根本不可达；
 *   ensureDir() 还会额外生成 .htaccess 兜底（见该方法注释）。
 *
 * 【为什么恢复前必须自动备份】
 *   MySQL 的 DDL（DROP/CREATE TABLE）隐式提交，包不进事务——
 *   恢复中途失败，库就停在「三张表已重建、两张表还是旧的」中间态。
 *   没有任何技术手段能让这个过程原子，所以唯一可靠的防线是
 *   「动手前先留一份当前状态」，失败时用户有路可退。
 *
 * 【为什么不支持触发器 / 存储过程】
 *   这类对象的导出带 DELIMITER 命令，语句边界不再是分号，
 *   本分割器会在 BEGIN...END 内部误切。显式检测并给出可读错误，
 *   好过让用户对着一句「第 137 条语法错误」猜谜。个人站 CMS
 *   用不到触发器，真需要在 phpMyAdmin 里单独执行。
 */
class BackupService
{
    /** 保留份数。1.2G 虚拟主机 + 个人站库通常几 MB~几十 MB，5 份足够回退粒度 */
    public const KEEP = 5;

    /** 备份目录（相对项目根）。Web 根是 public/，这里天然不可达 */
    private const DIR = 'runtime/backups/';

    /** 数据分批读取的行数。LONGTEXT 大表也不能一次全进内存 */
    private const BATCH = 1000;

    /** 多行 INSERT 合批：行数与字节双上限，先到先切 */
    private const ROWS_PER_INSERT = 100;
    private const BYTES_PER_INSERT = 512 * 1024;

    /**
     * 上传恢复的最小可用上限。低于此值说明服务器上传限制紧到连小备份
     * 都传不上来，直接引导走「FTP + 从列表恢复」，别让用户白试
     */
    private const UPLOAD_MIN = 256 * 1024;

    /** 备份文件里的版本标注。仅用于文件溯源，每次发版手工同步 */
    private const CMS_VERSION = '1.0.0';

    /**
     * runtime/backups/.htaccess 内容（ensureDir 时生成）
     *
     * 双版本语法都写，不能只写一条：
     *   Apache 2.4 认 Require（mod_authz_core），2.2 认 Deny（mod_authz_host）。
     *   只写 2.4 语法，在 2.2 上整行变普通文本（无害但没防护）；
     *   只写 2.2 语法，在 2.4 上会 500。IfModule 包起来，
     *   哪套模块在就生效哪套，语义一致、互不冲突。
     *
     * 防御场景：vhost 被误配到项目根（西部数码面板只给站点根目录时
     * 真有人这么干）。此时 runtime/ 变得 HTTP 可达，而备份含密码哈希。
     * 即使主机的 AllowOverride 不含 Authz 组导致 500，请求也进不来——
     * 403 与 500 都不泄露数据，这个文件是纯赚的。
     */
    private const HTACCESS = <<<'HT'
# 数据库备份目录：含 users 密码哈希等全量数据，禁止任何 HTTP 访问。
# 两条指令分别对应 Apache 2.4（mod_authz_core）与 2.2（mod_authz_host），
# 由 IfModule 自动选用，详见 BackupService::HTACCESS 注释。
<IfModule mod_authz_core.c>
  Require all denied
</IfModule>
<IfModule mod_authz_host.c>
  Deny from all
</IfModule>
HT;

    // ============================================================
    //  公开 API
    // ============================================================

    /** 备份目录绝对路径 */
    public static function dir(): string
    {
        return root_path() . self::DIR;
    }

    /**
     * 备份列表：[{filename, size, time}]，新 → 旧
     *
     * 时间从【文件名】解析而不是 filemtime：用户按 FTP 放置规则
     * 放进去的文件，mtime 是上传时刻，显示出来会和名字里的日期打架。
     * 文件名 db-YYYYmmdd-HHMMSS[-N].sql 的字典序就是时间序，两处统一口径。
     */
    public static function list(): array
    {
        $files = glob(self::dir() . 'db-*.sql') ?: [];
        $list  = [];
        foreach ($files as $path) {
            $name = basename($path);
            $list[] = [
                'filename' => $name,
                'size'     => (int)filesize($path),
                'time'     => self::nameToTime($name),
            ];
        }
        // 文件名倒序 = 时间倒序，最新的在最前面
        usort($list, static fn(array $a, array $b): int => strcmp($b['filename'], $a['filename']));
        return $list;
    }

    /**
     * 生成一份全库备份，返回 ['filename' => ..., 'bytes' => ...]
     *
     * @throws \RuntimeException 空间不足 / 库不可读 / 磁盘写入失败
     */
    public static function create(): array
    {
        self::ensureDir();
        self::checkDisk();

        // 大库导出可能超过共享主机的 30s max_execution_time。
        // set_time_limit(0) 能解掉 PHP 侧的限制（本地 phpstudy 与
        // 多数虚拟主机有效）；safe_mode / Apache Timeout 下会被禁，
        // 只发一个 warning，不致命——真超时了请求被掐断，
        // 用户看到失败重试或转用 phpMyAdmin，不会拿到半个假备份
        // （checkDisk 保证空间够，写入是流式的，内存也压平了）。
        @set_time_limit(0);

        // 懒连接坑：Db::connect()->getPdo() 在还没连过库时返回 false
        // （连接是懒建立的）。先跑一次真查询把连接建起来再取 PDO——
        // 下面 SHOW TABLES 天然会触发，但 quoteValue 在 dumpTable 里
        // 才用 $pdo，取用时再判断一次更稳
        Db::query('SELECT 1');
        $pdo = Db::connect()->getPdo();
        if (!$pdo instanceof \PDO) {
            throw new \RuntimeException('无法连接数据库，请检查运行环境');
        }

        // 文件名精确到秒 + 'x' 模式独占创建，两个细节都是被同一个坑逼出来的：
        //
        // 【为什么不能只到分】恢复时会先自动备份当前库（安全网），而
        // 「创建备份 → 改点东西 → 恢复它」是分钟级的常规操作流——源备份与
        // 安全网几乎必然落在同一分钟。同名 + fopen('w') 会把源文件覆盖成
        // 安全网的内容，恢复随后读到的就是安全网自己：接口返回成功、
        // 数据却原封不动。这种「看起来对、实际完全没发生」的故障最难排查。
        //
        // 【为什么用 'x' 而不是先 file_exists 再 'w'】'x' 由文件系统保证
        // 「不存在才创建、存在即失败」，检查与创建之间没有空档；
        // 先查后写在并发下（两个管理员同时点备份）仍会撞名。
        // 撞名时不报错，追加 -2、-3 序号重试——备份是常规操作，
        // 不该因为「这一秒已经备过」就失败。
        $stamp = date('Ymd-His');
        $fp    = null;
        $name  = '';
        for ($i = 0; $i < 100; $i++) {
            $name = 'db-' . $stamp . ($i === 0 ? '' : '-' . ($i + 1)) . '.sql';
            $fp   = @fopen(self::dir() . $name, 'x');
            if ($fp) {
                break;
            }
        }
        if (!$fp) {
            throw new \RuntimeException('同一秒内的备份过多（>99），请稍候再试');
        }

        try {
            self::writeHeader($fp);

            // 不写死 10 张表：用户库可能和 demo 不一样（手工加过表、
            // 或者从 Typecho 迁进来）。SHOW TABLES 每行只有一个值，
            // 列名是 Tables_in_<库名>（随库名变化，不能硬编码），取第一个值
            $tables = Db::query('SHOW TABLES');
            if (!$tables) {
                throw new \RuntimeException('数据库里没有表，无可备份');
            }
            foreach ($tables as $row) {
                self::dumpTable($fp, (string)reset($row), $pdo);
            }

            fwrite($fp, "\n-- InsiteCMS 备份结束\n");
        } catch (\Throwable $e) {
            // 失败必须删掉半成品：一个写到一半的 .sql 躺在列表里，
            // 用户下次真出事时会顺手选它恢复——那才是灾难
            fclose($fp);
            @unlink(self::dir() . $name);
            throw $e;
        }
        fclose($fp);

        self::prune();

        return ['filename' => $name, 'bytes' => (int)filesize(self::dir() . $name)];
    }

    /**
     * 删除一个备份文件
     *
     * @throws \RuntimeException 文件名不合法或文件不存在
     */
    public static function delete(string $name): void
    {
        $path = self::resolvePath($name);
        // null 必须先拦：unlink(null) 在 PHP 8 触发弃用警告、且失败信息
        // 会变成「删除失败请检查权限」——把「文件名不合法」误导成环境问题，
        // 用户去查目录权限就跑偏了
        if (!$path) {
            throw new \RuntimeException('备份文件不存在');
        }
        if (!@unlink($path)) {
            throw new \RuntimeException('删除失败，请检查 runtime/backups/ 目录权限');
        }
    }

    /**
     * 从列表里的备份恢复，返回 ['safety' => 恢复前自动备份的文件名]
     *
     * @throws \RuntimeException 文件名不合法 / 文件不存在 / 恢复执行失败
     */
    public static function restore(string $name): array
    {
        $path = self::resolvePath($name);
        if (!$path) {
            throw new \RuntimeException('备份文件不存在');
        }
        return self::runRestore($path, '备份「' . $name . '」');
    }

    /**
     * 上传 .sql 文件恢复，返回 ['safety' => 恢复前自动备份的文件名]
     *
     * 文件直接用 PHP 上传临时文件（getRealPath）执行，不搬移：
     * PHP 在请求结束时会自动清理上传临时文件，多搬一次到
     * runtime/temp 只是多一个能留下残留的环节。
     *
     * @throws \RuntimeException 扩展名/大小不符 / 恢复执行失败
     */
    public static function restoreUploaded($file): array
    {
        if (!$file || !$file->isValid()) {
            throw new \RuntimeException('无效的上传文件');
        }

        // 扩展名白名单，不信客户端声明的 MIME（与 MediaService 同款思路：
        // $_FILES['type'] 是请求方填什么就是什么的）
        if (strtolower(trim($file->extension())) !== 'sql') {
            throw new \RuntimeException('只支持 .sql 备份文件');
        }

        $limit = self::uploadLimitBytes();
        if ($limit <= 0) {
            throw new \RuntimeException('当前服务器上传上限过低，无法通过网页恢复。'
                . '请用 FTP 把备份文件放到项目 runtime/backups/ 目录，'
                . '重命名为 db-日期-时分秒.sql（如 db-20261018-143025.sql），再从上方列表恢复');
        }
        if ($file->getSize() > $limit) {
            throw new \RuntimeException('文件超过服务器上传上限（约 '
                . MediaService::formatBytes($limit) . '）。'
                . '请用 FTP 把备份文件放到项目 runtime/backups/ 目录，'
                . '重命名为 db-日期-时分秒.sql（如 db-20261018-143025.sql），再从上方列表恢复');
        }

        $real = $file->getRealPath();
        if (!$real || !is_file($real)) {
            throw new \RuntimeException('上传文件读取失败，请重试');
        }

        return self::runRestore($real, '上传文件「' . $file->getOriginalName() . '」');
    }

    /**
     * 校验文件名并返回绝对路径；不合法或不存在返回 null
     *
     * 下载/删除/恢复三个入口共用。白名单见 validateName()。
     */
    public static function resolvePath(string $name): ?string
    {
        if (!self::validateName($name)) {
            return null;
        }
        $path = self::dir() . $name;
        return is_file($path) ? $path : null;
    }

    /**
     * 页面看板数据：库大小、磁盘剩余、保留份数、上传上限（0 = 过低）
     */
    public static function stats(): array
    {
        return [
            'db_bytes'     => self::dbSizeBytes(),
            'free_bytes'   => self::freeBytes(),
            'keep'         => self::KEEP,
            'upload_limit' => self::uploadLimitBytes(),
        ];
    }

    // ============================================================
    //  导出
    // ============================================================

    /** 文件头：版本 / 时间 / MySQL 版本 + 两条会话 SET */
    private static function writeHeader($fp): void
    {
        $mysql = 'unknown';
        try {
            $rows = Db::query('SELECT VERSION() AS v');
            if (!empty($rows[0]['v'])) {
                $mysql = (string)$rows[0]['v'];
            }
        } catch (\Throwable $e) {
            // 版本号只是溯源信息，查不到不耽误备份
        }
        fwrite($fp, "-- InsiteCMS 数据库备份\n");
        fwrite($fp, '-- 版本: ' . self::CMS_VERSION . "\n");
        fwrite($fp, '-- 时间: ' . date('Y-m-d H:i:s') . "\n");
        fwrite($fp, '-- MySQL: ' . $mysql . "\n");
        // 恢复时外键顺序无关（article_tags 引用 articles，谁先谁后都能建）；
        // 也让用户拿这个文件去 phpMyAdmin 导入时无脑通过
        fwrite($fp, "SET NAMES utf8mb4;\n");
        fwrite($fp, "SET FOREIGN_KEY_CHECKS=0;\n\n");
    }

    /**
     * 导出一张表：结构（含 DROP）+ 分批数据
     *
     * 结构失败即中止，绝不静默跳过：跳过一张表 = 备份缺一块而用户
     * 以为全量，这正是「看起来对、实际有问题」里最坑的一种。
     */
    private static function dumpTable($fp, string $table, \PDO $pdo): void
    {
        // 表名来自 SHOW TABLES（库自身数据，不是用户输入），
        // 仍按项目惯例清洗反引号——防御习惯不因来源可信而省
        // （DashboardService.php:324 同款写法）
        $q = '`' . str_replace('`', '', $table) . '`';

        // 带 DROP：恢复的语义是「覆盖」。不带的话恢复 = 在现有数据上
        // 叠加，主键/唯一键立刻冲突；带了才是干净重建。
        // phpMyAdmin 的「添加 DROP TABLE / IF NOT EXISTS」同理
        $create = Db::query("SHOW CREATE TABLE {$q}");
        if (empty($create[0]['Create Table'])) {
            throw new \RuntimeException("读取表 {$table} 的结构失败，备份已中止");
        }
        fwrite($fp, "DROP TABLE IF EXISTS {$q};\n");
        fwrite($fp, (string)$create[0]['Create Table'] . ";\n\n");

        // 分批读取：不依赖主键 / 自增，article_tags 这类联合主键表天然兼容。
        // 深 offset 在大表上会慢，但个人站的关联表也就几百行，
        // 换来的是「任何表结构都不会读爆内存」
        $offset = 0;
        while (true) {
            $rows = Db::query("SELECT * FROM {$q} LIMIT " . $offset . ', ' . self::BATCH);
            if (!$rows) {
                break;
            }

            // 多行 INSERT 合批：每 ROWS_PER_INSERT 行或 BYTES_PER_INSERT
            // 字节切一条（先到为准）。逐行一条 INSERT 在文章表几百行时
            // 文件翻倍、导入也慢；合批是 mysqldump/phpMyAdmin 的标准做法
            $buf      = '';
            $bufRows  = 0;
            foreach ($rows as $row) {
                if ($bufRows === 0) {
                    $cols = '`' . implode('`,`', array_map(
                        static fn(string $c): string => str_replace('`', '', $c),
                        array_keys($row)
                    )) . '`';
                    $buf = "INSERT INTO {$q} ({$cols}) VALUES\n";
                } else {
                    $buf .= ",\n";
                }
                $buf .= '(' . implode(',', array_map(
                    static fn($v): string => self::quoteValue($v, $pdo),
                    array_values($row)
                )) . ')';
                $bufRows++;

                if ($bufRows >= self::ROWS_PER_INSERT || strlen($buf) >= self::BYTES_PER_INSERT) {
                    fwrite($fp, $buf . ";\n");
                    $buf     = '';
                    $bufRows = 0;
                }
            }
            if ($buf !== '') {
                fwrite($fp, $buf . ";\n");
            }

            // 不足一批 = 已经是最后一批
            if (count($rows) < self::BATCH) {
                break;
            }
            $offset += self::BATCH;
        }

        fwrite($fp, "\n");
    }

    /**
     * 单值转 SQL 字面量
     *
     * NULL 必须是字面 NULL：写成 'NULL' 五个字符的话，
     * 恢复后该列从真空值变成字符串 'NULL'——不报错、不警告，
     * 是最难发现的数据损坏。
     *
     * 字符串走 $pdo->quote() 而非 addslashes：按连接 charset 转义，
     * emoji（utf8mb4 四字节字符）与二进制都安全；addslashes 不管
     * 字符集，碰上 NO_BACKSLASH_ESCAPES 模式直接产出错误 SQL。
     */
    private static function quoteValue($v, \PDO $pdo): string
    {
        if ($v === null) {
            return 'NULL';
        }
        if (is_int($v)) {
            return (string)$v;
        }
        if (is_float($v)) {
            // INF / NAN 不是合法 MySQL 字面量，防御性转 NULL
            return is_finite($v) ? (string)$v : 'NULL';
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        return $pdo->quote((string)$v);
    }

    // ============================================================
    //  恢复
    // ============================================================

    /**
     * 执行一个 .sql 文件（安全网 + 逐条执行 + 缓存清理）
     *
     * @param string $label 文件的人类可读描述（出错信息里用）
     * @return array{safety:string}
     */
    private static function runRestore(string $path, string $label): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('备份文件不存在或不可读');
        }

        // 安全网先行：自动备份当前库。这一步失败就整体拒绝恢复——
        // 没有退路的破坏性操作不给做
        try {
            $safety = self::create();
        } catch (\Throwable $e) {
            throw new \RuntimeException('恢复前自动备份失败，已取消恢复：' . $e->getMessage());
        }

        try {
            // 外键顺序无关：article_tags 引用 articles，颠倒顺序也能建。
            // 用户从 phpMyAdmin 导出的文件未必按依赖顺序排列
            Db::execute('SET FOREIGN_KEY_CHECKS=0');

            $i = 0;
            foreach (self::splitStatements($path) as $sql) {
                $i++;
                // DELIMITER 是触发器 / 存储过程导出的标志，语句边界不再是
                // 分号，本分割器会把 BEGIN...END 内部切碎。
                // 显式检测给可读错误，好过「第 N 条语法错误」猜谜
                if (preg_match('/^\s*DELIMITER\b/i', $sql)) {
                    throw new \RuntimeException('该文件含 DELIMITER 命令（通常来自触发器或存储过程），'
                        . '当前版本不支持导入。请在 phpMyAdmin 中单独执行，'
                        . '或导出时取消勾选触发器后重试');
                }
                try {
                    Db::execute($sql);
                } catch (\Throwable $e) {
                    throw new \RuntimeException('恢复失败：第 ' . $i . ' 条语句执行出错。'
                        . '语句内容（已截断）：' . mb_substr($sql, 0, 160) . ' …'
                        . '数据库错误：' . $e->getMessage() . '。'
                        . '已执行的语句不会自动回滚；请到备份列表恢复安全网文件「'
                        . $safety['filename'] . '」即可回到操作前状态');
                }
            }

            // settings_all / module_switches 等 file 缓存全清。
            // 不清的话前台会继续读恢复前的旧设置，表现为「恢复了但没变」
            Cache::clear();

            return ['safety' => $safety['filename']];
        } finally {
            // FOREIGN_KEY_CHECKS 是【会话级】变量，连接会被后续请求复用，
            // 不恢复会污染整个站点（后续建表/插数据不再检查外键）。
            // 独立 try：finally 里再抛异常会掩盖原始错误
            try {
                Db::execute('SET FOREIGN_KEY_CHECKS=1');
            } catch (\Throwable $e) {
                // 连接都断了才到这，没什么可做的
            }
        }
    }

    /**
     * 引号感知的 SQL 语句分割器（流式，绝不整读文件）
     *
     * 为什么不能 explode(';')：articles.content 里的 HTML 满是分号，
     * 一刀切必把一条 INSERT 剁成无数碎块。必须区分「字符串里的分号」
     * 和「语句结束的分号」。
     *
     * 状态机（全部跨文件块边界保持，所以 8KB 分块读也安全）：
     *   N   普通文本（另有两个挂起标志：pd=连续 - 个数，ps=刚看到 /）
     *   Q1/Q2  单引号 / 双引号字符串内
     *   BT  反引号标识符内
     *   LC  行注释（-- 需后跟空白，# 任意）内
     *   BC  块注释 /* ... *​/ 内
     *   E1/E2  Q1/Q2 内的反斜杠转义（吞掉下一字符，须记住回哪个串态）
     *
     * -- 按 MySQL 标准要求后跟空白才是注释：5--3 是 5-(-3) 运算，
     * 当成注释会把半条语句吞掉。phpMyAdmin/mysqldump 导出都带空格。
     *
     * @return \Generator<string> 逐条语句（不含空语句与纯注释残留）
     */
    private static function splitStatements(string $path): \Generator
    {
        $fp = fopen($path, 'r');
        if (!$fp) {
            throw new \RuntimeException('无法打开备份文件：' . basename($path));
        }

        $state = 'N';   // N/Q1/Q2/BT/LC/BC/BC_END/E1/E2
        $pd    = 0;     // 普通文本里连续看到的 - 个数（0/1/2）
        $ps    = false; // 普通文本里是否刚看到 /
        $buf   = '';

        // 注释内容也原样留在 buf 里：带注释的语句 MySQL 照样能执行，
        // 且 phpMyAdmin 导入时注释还是注释。唯一要求是注释里的
        // 分号不能触发切分——这正是状态机存在的原因。
        try {
            while ($chunk = fread($fp, 8192)) {
                $len = strlen($chunk);
                for ($i = 0; $i < $len; $i++) {
                    $c = $chunk[$i];

                    switch ($state) {
                        case 'N':
                            // ---- 先结算挂起的 - 与 / ----
                            // pd==2：两个 - 已攒够，来的是第三个字符，此时下结论
                            if ($pd === 2) {
                                if ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r") {
                                    // 注释标记必须原样入 buf：MySQL 要求 -- 后必须
                                    // 跟空白，少了这个空格整段会被当成运算从而语法错误。
                                    // 连同触发判定的这个空白字符一起写入
                                    $buf .= '--' . $c;
                                    $state = 'LC';
                                    $pd    = 0;
                                    break;
                                }
                                // 不是注释：两个 - 是普通字符（如 5--3 运算），
                                // 落回普通文本继续处理当前字符
                                $buf .= '--';
                                $pd = 0;
                            } elseif ($pd === 1) {
                                if ($c === '-') {
                                    $pd = 2;
                                    break;
                                }
                                // 单个 - 是普通字符，刷进去再处理当前字符
                                $buf .= '-';
                                $pd = 0;
                            }
                            if ($ps) {
                                $ps = false;
                                if ($c === '*') {
                                    // /* 两个字符都入 buf，注释内容随后在 BC 态追加
                                    $buf .= '/*';
                                    $state = 'BC';
                                    break;
                                }
                                // / 不是块注释开头，是普通字符（除号）
                                $buf .= '/';
                            }

                            // ---- 普通文本字符 ----
                            if ($c === '-') {
                                $pd = 1;
                                break;
                            }
                            if ($c === '/') {
                                $ps = true;
                                break;
                            }
                            if ($c === '#') {
                                // # 本身就是注释标记，入 buf
                                $buf  .= '#';
                                $state = 'LC';
                                break;
                            }
                            if ($c === "'") {
                                // 开引号必须入 buf：丢了的语句是
                                // INSERT INTO t VALUES (abc) 这种非法 SQL，
                                // 恢复时才炸，而且炸在第 N 条极难倒查
                                $buf  .= $c;
                                $state = 'Q1';
                                break;
                            }
                            if ($c === '"') {
                                $buf  .= $c;
                                $state = 'Q2';
                                break;
                            }
                            if ($c === '`') {
                                $buf  .= $c;
                                $state = 'BT';
                                break;
                            }
                            if ($c === ';') {
                                $sql = trim($buf);
                                $buf = '';
                                $pd  = 0;
                                $ps  = false;
                                if ($sql !== '' && !self::isCommentOnly($sql)) {
                                    yield $sql;
                                }
                                break;
                            }
                            $buf .= $c;
                            break;

                        case 'Q1':
                            $buf .= $c;
                            if ($c === '\\') {
                                $state = 'E1';
                            } elseif ($c === "'") {
                                $state = 'N';
                            }
                            break;

                        case 'Q2':
                            $buf .= $c;
                            if ($c === '\\') {
                                $state = 'E2';
                            } elseif ($c === '"') {
                                $state = 'N';
                            }
                            break;

                        case 'BT':
                            // 反引号标识符内 MySQL 不处理反斜杠转义，
                            // 见到反引号即闭合（列名/表名不会含反引号）
                            $buf .= $c;
                            if ($c === '`') {
                                $state = 'N';
                            }
                            break;

                        case 'E1':
                        case 'E2':
                            // 转义字符的下一字符原样收入：\' 不会提前闭合字符串。
                            // 记住从哪个串态来，双引号里的 \ 不能返回单引号态
                            $buf  .= $c;
                            $state = $state === 'E1' ? 'Q1' : 'Q2';
                            break;

                        case 'LC':
                            // 行注释原样保留，遇换行结束
                            $buf .= $c;
                            if ($c === "\n") {
                                $state = 'N';
                            }
                            break;

                        case 'BC':
                            $buf .= $c;
                            if ($c === '*') {
                                $state = 'BC_END';
                            }
                            break;

                        case 'BC_END':
                            $buf .= $c;
                            if ($c === '/') {
                                $state = 'N';
                            } elseif ($c !== '*') {
                                $state = 'BC';
                            }
                            break;
                    }

                    // 单条语句缓冲上限：还在字符串 / 注释里就超过 8MB，
                    // 说明文件异常（或个人站绝不可能出现的巨型语句），
                    // 抛错而不是无限吃内存
                    if (strlen($buf) > 8 * 1024 * 1024) {
                        fclose($fp);
                        throw new \RuntimeException('备份文件异常：单条语句超过 8MB，文件可能已损坏');
                    }
                }
            }

            // 收尾：文件末尾没有分号时的残留（正常 dump 都有，防御性处理）
            $sql = trim($buf);
            if ($sql !== '' && !self::isCommentOnly($sql)) {
                yield $sql;
            }
        } finally {
            if (is_resource($fp)) {
                fclose($fp);
            }
        }
    }

    /**
     * 判断一条语句是否「只剩注释」
     *
     * MySQL 对只含注释的查询报 Query was empty（错误 1065）——
     * 本备份文件的头注释与结尾注释（-- InsiteCMS 备份结束）都会产生
     * 这种纯注释片段，直接执行会炸，必须在分割端滤掉。
     *
     * 这里用正则粗剥注释，可能把字符串里的 -- 误判成注释起点，
     * 但只会让「看着像注释」的语句少剥一点——只要还剩非空内容就放行，
     * 误判方向是安全的（不会把真语句误滤掉）。
     */
    private static function isCommentOnly(string $sql): bool
    {
        $probe = preg_replace('~--[^\n]*~', '', $sql);        // 行注释
        $probe = preg_replace('~/\*.*?\*/~s', '', (string)$probe); // 块注释
        $probe = preg_replace('~#[^\n]*~', '', (string)$probe);    // # 注释
        return trim((string)$probe) === '';
    }

    // ============================================================
    //  目录 / 保留 / 空间
    // ============================================================

    /** 确保备份目录存在，且带 .htaccess 防护（内容固定，不重复覆盖） */
    private static function ensureDir(): void
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建备份目录 runtime/backups/，请检查 runtime/ 权限');
        }
        $ht = $dir . '.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, self::HTACCESS);
        }
    }

    /**
     * 文件名白名单 +  basename 双保险
     *
     * 四个入口（下载 / 删除 / 列表恢复 / 上传恢复落盘）共用。
     * basename 剥路径成分挡 ../ 穿越；正则挡伪装
     * （db-x.sql.php、空字节截断、奇形怪状的后缀）。
     * 放松任何一处就是漏洞——没有例外。
     */
    private static function validateName(string $name): bool
    {
        return (bool)preg_match('/^db-\d{8}-\d{6}(-\d+)?\.sql$/', basename($name));
    }

    /** 保留策略：只留最新 KEEP 份，删最旧。仅 create() 成功后调用 */
    private static function prune(): void
    {
        $files = glob(self::dir() . 'db-*.sql') ?: [];
        // 文件名 db-YYYYmmdd-HHMMSS[-N].sql 字典序 ≈ 时间序，升序后从头部删。
        // 唯一的例外是同秒的 -N 后缀文件：'-'(0x2D) < '.'(0x2E) 会让
        // db-...100142-2.sql 排到 db-...100142.sql 前面，即同秒内后创建的那个
        // 被视为更旧。影响仅限「同秒两份备份恰好压在保留边界上」时删的是
        // 后创建的那份——两份内容只差不到一秒，可接受；换来的是名字格式
        // 不需要依赖时钟推进（睡眠等下一秒在时钟异常的 VM 上会假失败）。
        sort($files, SORT_STRING);
        while (count($files) > self::KEEP) {
            $old = array_shift($files);
            @unlink($old);
        }
    }

    /**
     * 生成前的磁盘空间检查
     *
     * 备份体积可能是库的 2~4 倍（SQL 文本开销 + 多行 INSERT 冗余 +
     * 引号/反引号转义），按 3 倍 + 8MB 固定余量要；
     * 库大小查不到时退到 64MB 绝对下限。
     * 宁可保守拒绝，也不能写到一半磁盘满、留下一个截断的「假备份」
     * ——用户会以为它能用，真出事时选它恢复才是灾难。
     */
    private static function checkDisk(): void
    {
        $free = self::freeBytes();
        if ($free === null) {
            return; // disk_free_space 不支持（极少见），不拿猜不中的东西拦人
        }
        $dbSize  = self::dbSizeBytes();
        $require = $dbSize ? $dbSize * 3 + 8 * 1024 * 1024 : 64 * 1024 * 1024;
        if ($free < $require) {
            throw new \RuntimeException('磁盘剩余空间不足（需约 '
                . MediaService::formatBytes((int)$require) . '，当前剩余 '
                . MediaService::formatBytes((int)$free) . '），已停止备份。'
                . '可先到备份列表删除旧备份释放空间');
        }
    }

    /** 库大小（字节）。查不到返回 null——information_schema 在某些受限账号下不可读 */
    private static function dbSizeBytes(): ?int
    {
        try {
            $confAll  = (array)Config::get('database');
            $connName = (string)($confAll['default'] ?? 'mysql');
            $conf     = (array)($confAll['connections'][$connName] ?? []);
            $dbName   = (string)($conf['database'] ?? '');
            if ($dbName === '') {
                return null;
            }
            // 库名走参数绑定，不拼字符串（whereRaw 绑定惯例）
            $rows = Db::query(
                'SELECT SUM(data_length + index_length) AS b FROM information_schema.TABLES WHERE table_schema = ?',
                [$dbName]
            );
            $bytes = (int)($rows[0]['b'] ?? 0);
            return $bytes > 0 ? $bytes : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** 磁盘剩余（字节）。取备份目录所在文件系统；不支持返回 null */
    private static function freeBytes(): ?int
    {
        $free = @disk_free_space(self::dir());
        if ($free === false && !is_dir(self::dir())) {
            // 目录还不存在时有些平台返回 false，退到项目根再试
            $free = @disk_free_space(root_path());
        }
        return $free === false ? null : (int)$free;
    }

    /**
     * 上传恢复的实际上限（字节）
     *
     * 取 upload_max_filesize 与 post_max_size 的较小值再留 512KB 余量
     * （multipart 的字段名/边界也要占 post 体积）。低于 UPLOAD_MIN
     * 返回 0，让调用方引导用户走 FTP 路径——别让人白等一次上传。
     */
    private static function uploadLimitBytes(): int
    {
        $upload = self::iniBytes((string)ini_get('upload_max_filesize'));
        $post   = self::iniBytes((string)ini_get('post_max_size'));
        $limit  = min($upload, $post) - 512 * 1024;
        return $limit >= self::UPLOAD_MIN ? $limit : 0;
    }

    /**
     * ini 字节值解析：'2M' → 2097152，'-1'（不限制）→ PHP_INT_MAX
     *
     * 与 DashboardService::iniBytes 同逻辑各自实现：三行代码，
     * 为一个公共方法把两个 Service 耦起来不值得（Env::safe 先例同思路）。
     */
    private static function iniBytes(string $val): int
    {
        $val = trim($val);
        if ($val === '') {
            return 0;
        }
        if ((int)$val === -1) {
            return PHP_INT_MAX;
        }
        $unit = strtoupper(substr($val, -1));
        $num  = (int)$val;
        return match ($unit) {
            'G'     => $num * 1024 * 1024 * 1024,
            'M'     => $num * 1024 * 1024,
            'K'     => $num * 1024,
            default => $num,
        };
    }

    /**
     * 从文件名解析展示用时间：db-20261018-090612.sql → 2026-10-18 09:06:12
     * （带 -N 序号的同名秒备份也只取前 14 位，序号不影响展示）
     */
    private static function nameToTime(string $name): string
    {
        return substr($name, 3, 4) . '-' . substr($name, 7, 2) . '-' . substr($name, 9, 2)
            . ' ' . substr($name, 12, 2) . ':' . substr($name, 14, 2) . ':' . substr($name, 16, 2);
    }
}
