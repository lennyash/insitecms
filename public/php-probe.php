<?php
/**
 * InsiteCMS PHP 环境探针
 * ---------------------------------------------------------------------------
 * 用法：把本文件放到 public/ 目录下，浏览器访问 http://localhost/php-probe.php
 * 看完之后请【删除本文件】——它会把数据库连接等配置打印出来，不要留在正式站上。
 */

// 禁止缓存，方便反复刷新看最新状态
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Probe-By: InsiteCMS');

$isCli = PHP_SAPI === 'cli';

function h(string $t): void { echo '<h3 style="margin:18px 0 6px;font-size:15px;color:#1b4fd8">' . htmlspecialchars($t, ENT_QUOTES, 'UTF-8') . '</h3>'; }
function kv(string $k, $v, string $cls = ''): void {
    $color = $cls === 'bad' ? '#c0392b' : ($cls === 'ok' ? '#1e8449' : '#333');
    echo '<tr><td style="padding:4px 16px 4px 0;color:#666;white-space:nowrap;vertical-align:top">' . htmlspecialchars($k, ENT_QUOTES, 'UTF-8')
        . '</td><td style="padding:4px 0;color:' . $color . ';font-weight:' . ($cls === 'bad' ? 'bold' : 'normal') . '">'
        . ($v === '' ? '<span style="color:#999">(空)</span>' : htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'))
        . '</td></tr>';
}
function tbl_open(): void { echo '<table style="border-collapse:collapse;font-size:13px;width:100%;max-width:860px">'; }
function tbl_close(): void { echo '</table>'; }

$ver = PHP_VERSION;
$verOk = version_compare($ver, '8.2.0', '>=');

echo '<div style="font-family:-apple-system,Segoe UI,Microsoft YaHei,sans-serif;max-width:900px;margin:20px auto;padding:0 14px">';
echo '<h2 style="color:#1b4fd8">InsiteCMS PHP 探针</h2>';
echo '<p style="color:#666;font-size:13px">生成时间：' . date('Y-m-d H:i:s') . '　|　本文件仅用于诊断，确认后请删除</p>';

// ============ 总体结论（先给答案） ============
echo '<div style="border:2px solid ' . ($verOk ? '#1e8449' : '#c0392b') . ';border-radius:8px;padding:12px 16px;margin:14px 0;background:' . ($verOk ? '#f0fbf4' : '#fdf2f0') . '">';
echo '<div style="font-size:22px;font-weight:bold;color:' . ($verOk ? '#1e8449' : '#c0392b') . '">' . ($verOk ? '✅ 可用' : '❌ 版本过低，不能用') . '</div>';
echo '<div style="font-size:13px;color:#555;margin-top:4px">当前 PHP <b>' . $ver . '</b>，本项目要求 <b>&gt;= 8.2.0</b>'
    . ($verOk ? '，满足要求。' : '，<b>请在 phpstudy 里把这个站点的 PHP 版本换成 8.2 或更高</b>。') . '</div>';
echo '</div>';

// ============ 1. 基础信息 ============
h('1. 基础信息');
tbl_open();
kv('PHP 版本', $ver, $verOk ? 'ok' : 'bad');
kv('PHP SAPI（运行方式）', PHP_SAPI, PHP_SAPI === 'cgi-fcgi' ? 'ok' : '');
kv('是否命令行运行', $isCli ? '是' : '否');
kv('服务器软件', $_SERVER['SERVER_SOFTWARE'] ?? '(无)');
kv('当前请求的脚本', $_SERVER['SCRIPT_FILENAME'] ?? '(无)');
kv('文档根目录', $_SERVER['DOCUMENT_ROOT'] ?? '(无)');
kv('请求 URI', $_SERVER['REQUEST_URI'] ?? '(无)');
kv('客户端 IP', $_SERVER['REMOTE_ADDR'] ?? '(无)');
tbl_close();

echo '<p style="font-size:12px;color:#888;margin:4px 0 0">'
    . (PHP_SAPI === 'cgi-fcgi'
        ? '✅ SAPI 是 <b>cgi-fcgi</b>，说明 nginx 已经成功把请求交给了 PHP —— 这就是之前 502 时的那个环节，现在通了。'
        : '⚠️ SAPI 不是 cgi-fcgi。如果是命令行跑的，说明你不是在浏览器环境里看的本文件。')
    . '</p>';

// ============ 2. 路径（最容易配错的地方） ============
h('2. 项目路径');
$rootDir = dirname(__DIR__);
tbl_open();
kv('public 目录', __DIR__);
kv('项目根目录', $rootDir);
kv('根目录是否存在', is_dir($rootDir) ? '是' : '否', is_dir($rootDir) ? 'ok' : 'bad');
kv('入口 index.php', is_file(__DIR__ . '/index.php') ? '存在' : '不存在', is_file(__DIR__ . '/index.php') ? 'ok' : 'bad');
kv('vendor/autoload.php', is_file($rootDir . '/vendor/autoload.php') ? '存在' : '不存在', is_file($rootDir . '/vendor/autoload.php') ? 'ok' : 'bad');
kv('.env 配置文件', is_file($rootDir . '/.env') ? '存在' : '不存在（必须建！）', is_file($rootDir . '/.env') ? 'ok' : 'bad');
tbl_close();

if (is_dir($rootDir)) {
    // 关键校验：nginx 根目录是否指到了 public
    $guessPublic = realpath(__DIR__);
    $guessRoot   = realpath($rootDir);
    echo '<p style="font-size:12px;color:#888;margin:4px 0 0">如果本文件是放在 <code>public/</code> 里被访问的，说明 <b>nginx 根目录指对了</b>（指向 public）。<br>'
        . '反之如果你把它放在了项目根目录也能访问，说明根目录指错了 —— 会暴露源码和 .env，有安全风险。</p>';
}

// ============ 3. 目录可写 ============
h('3. 目录可写（TP8 缓存与上传依赖）');
$needWrite = [
    'runtime（TP8 缓存，必须可写）' => $rootDir . '/runtime',
    'public/storage（图片上传）'    => __DIR__ . '/storage',
];
tbl_open();
foreach ($needWrite as $label => $dir) {
    if (!is_dir($dir)) {
        kv($label, '目录不存在 → 请手动创建', 'bad');
        continue;
    }
    if (is_writable($dir)) {
        kv($label, '存在且可写', 'ok');
    } else {
        kv($label, '存在但【不可写】→ 需改成 755 或给写入权限', 'bad');
    }
}
tbl_close();

// ============ 4. 扩展 ============
h('4. 必需扩展');
$needExt = [
    'pdo_mysql' => '数据库连接（必需）',
    'mbstring'   => '多字节字符串/中文处理（必需）',
    'openssl'    => '加密（必需）',
    'fileinfo'   => '文件类型判断（必需）',
    'gd'         => '图片处理（必需）',
    'json'       => 'JSON（必需）',
    'curl'       => '远程请求（建议）',
];
tbl_open();
$missExt = [];
foreach ($needExt as $ext => $why) {
    if (extension_loaded($ext)) {
        kv($ext, '已加载（' . $why . '）', 'ok');
    } else {
        kv($ext, '未加载 ← ' . $why, 'bad');
        $missExt[] = $ext;
    }
}
tbl_close();
if ($missExt) {
    echo '<p style="font-size:12px;color:#c0392b;margin:4px 0 0">缺少扩展：<b>' . implode('、', $missExt) . '</b>。'
        . 'phpstudy 一般默认全都有，若确实缺，去「软件管理 → PHP → 设置 → 扩展」里勾上并重启 php-cgi。</p>';
}

// ============ 5. php.ini 与限制 ============
h('5. php.ini 与运行限制');
tbl_open();
kv('php.ini 路径', php_ini_loaded_file() ?: '(未加载)');
kv('加载的配置文件', php_ini_scanned_files() ?: '(无)');
kv('memory_limit', ini_get('memory_limit'));
kv('upload_max_filesize', ini_get('upload_max_filesize'));
kv('post_max_size', ini_get('post_max_size'));
kv('max_execution_time', ini_get('max_execution_time'));
kv('date.timezone', ini_get('date.timezone') ?: '(未设置)');
kv('default_charset', ini_get('default_charset'));
tbl_close();

$tz = ini_get('date.timezone');
if (!$tz) {
    echo '<p style="font-size:12px;color:#e67e22;margin:4px 0 0">⚠️ 未设置时区（服务器多半是 UTC，日期会差 8 小时）。本项目已用 PHP 时间规避，但建议在 php.ini 里设 <code>date.timezone=Asia/Shanghai</code>。</p>';
}

// ============ 6. 数据库配置探测 ============
h('6. 数据库配置（读 .env，不显示密码）');
if (!is_file($rootDir . '/.env')) {
    echo '<p style="color:#c0392b;font-size:13px">未找到 <code>.env</code> —— 网站此时前台会报「数据库连接不上」。请在项目根目录新建该文件。</p>';
} else {
    $envRaw = (string)file_get_contents($rootDir . '/.env');
    $env = [];
    foreach (preg_split('/\R/', $envRaw) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim(trim($v), "\"'");
    }
    tbl_open();
    foreach (['APP_DEBUG' => '调试模式', 'DB_TYPE' => '类型', 'DB_HOST' => '主机', 'DB_PORT' => '端口',
              'DB_NAME' => '库名', 'DB_USER' => '用户名', 'DB_CHARSET' => '字符集', 'DB_PREFIX' => '表前缀'] as $k => $label) {
        kv($label . " ($k)", $env[$k] ?? '', '');
    }
    kv('DB_PASS（密码）', isset($env['DB_PASS']) && $env['DB_PASS'] !== '' ? '已填写（不显示）' : '未填写', (isset($env['DB_PASS']) && $env['DB_PASS'] !== '') ? 'ok' : 'bad');
    tbl_close();

    // 尝试真实连接
    if (!empty($env['DB_HOST']) && !empty($env['DB_NAME'])) {
        echo '<p style="font-size:13px;margin-top:8px"><b>正在尝试连接…</b></p>';
        $host = $env['DB_HOST']; $port = $env['DB_PORT'] ?: '3306';
        $errno = 0; $errstr = '';
        $conn = @fsockopen($host, (int)$port, $errno, $errstr, 3);
        if ($conn) {
            fclose($conn);
            kv('', '', '');
            echo '<p style="color:#1e8449;font-size:13px">✅ 端口 <b>' . $host . ':' . $port . '</b> 可以连通，MySQL 服务在跑。</p>';
            if (!empty($env['DB_NAME']) && !empty($env['DB_USER']) && class_exists('PDO')) {
                $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $env['DB_NAME'] . ';charset=utf8mb4';
                try {
                    $pdo = new PDO($dsn, $env['DB_USER'], $env['DB_PASS'] ?? '', [
                        PDO::ATTR_TIMEOUT => 3,
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    ]);
                    $ver = $pdo->query('SELECT VERSION()')->fetchColumn();
                    echo '<p style="color:#1e8449;font-size:13px">✅ 数据库连接成功！MySQL 版本：<b>' . $ver . '</b></p>';
                    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
                    $pfx = $env['DB_PREFIX'] ?? '';
                    $need = ['articles', 'categories', 'products', 'pages', 'settings', 'admin'];
                    echo '<p style="font-size:13px;color:#555">库中共 ' . count($tables) . ' 张表：<code>'
                        . implode('</code> <code>', array_slice($tables, 0, 30)) . '</code></p>';
                    echo '<p style="font-size:13px;margin-top:6px"><b>必需表检查：</b> ';
                    $allOk = true;
                    foreach ($need as $t) {
                        $has = in_array($pfx . $t, $tables, true) || in_array($t, $tables, true);
                        if (!$has) $allOk = false;
                        echo '<span style="color:' . ($has ? '#1e8449' : '#c0392b') . '">' . ($has ? '✓' : '✗') . ' ' . $t . '</span> ';
                    }
                    echo '</p>';
                    if (!$allOk) {
                        echo '<p style="color:#c0392b;font-size:13px">❌ 有缺失的表 → 请在 phpMyAdmin 导入 <code>database/schema.sql</code>（全新库用这一份即可，已含 products/pages）。</p>';
                    } else {
                        echo '<p style="color:#1e8449;font-size:13px">🎉 表结构齐全，部署基本完成。</p>';
                    }
                } catch (Throwable $e) {
                    echo '<p style="color:#c0392b;font-size:13px">❌ 端口通但数据库连不上：' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')
                        . '<br>→ 检查库名/用户名/密码是否与 phpstudy「数据库」页一致。</p>';
                }
            }
        } else {
            echo '<p style="color:#c0392b;font-size:13px">❌ 连不上 <b>' . $host . ':' . $port . '</b>（' . $errstr . '）
                → phpstudy 的 MySQL 服务没启动，或端口/密码不对。</p>';
        }
    }
}

// ============ 7. FastCGI 参数（排查 502 / 端口） ============
h('7. FastCGI 环境（排查 502 用）');
$fcgiKeys = ['SERVER_PORT', 'SERVER_ADDR', 'SERVER_NAME', 'SERVER_SOFTWARE',
             'DOCUMENT_ROOT', 'SCRIPT_FILENAME', 'GATEWAY_INTERFACE', 'QUERY_STRING', 'REQUEST_URI'];
tbl_open();
foreach ($fcgiKeys as $k) {
    kv($k, $_SERVER[$k] ?? '');
}
tbl_close();
echo '<p style="font-size:12px;color:#888;margin:4px 0 0">'
    . (($_SERVER['GATEWAY_INTERFACE'] ?? '') !== ''
        ? '✅ 由 FastCGI 提供服务（正常）。若这里有内容说明 nginx → PHP 转发成功。'
        : '⚠️ 没有 GATEWAY_INTERFACE，说明不是 FastCGI 模式，nginx 配置里 <code>fastcgi_pass</code> 可能没生效。')
    . '</p>';

// ============ 8. 结论 ============
h('8. 结论 / 待办');
$todo = [];
if (!$verOk)        $todo[] = 'PHP 版本换到 &gt;= 8.2.0（当前 ' . $ver . '）';
if (!is_file($rootDir . '/.env')) $todo[] = '在项目根目录新建 .env 并填数据库账号密码';
if (!is_dir($rootDir . '/runtime')) $todo[] = '创建 runtime/ 目录（TP8 缓存）';
if (!is_dir(__DIR__ . '/storage'))  $todo[] = '创建 public/storage/ 目录（图片上传）';
if ($missExt)       $todo[] = '在 php.ini 里补上扩展：' . implode('、', $missExt);

if ($todo) {
    echo '<ol style="font-size:13px;color:#333;line-height:1.9">';
    foreach ($todo as $t) echo '<li>' . $t . '</li>';
    echo '</ol>';
} else {
    echo '<p style="color:#1e8449;font-size:14px">✅ 环境检查全部通过，没有待办事项。可以直接访问 <a href="/">首页</a> 和 <a href="/admin">后台</a>（默认 admin / admin123，登录后请立刻改密码）。</p>';
}

echo '<p style="margin-top:24px;font-size:12px;color:#c0392b">⚠️ 看完请删除本文件：<code>' . basename(__FILE__) . '</code></p>';
echo '</div>';
