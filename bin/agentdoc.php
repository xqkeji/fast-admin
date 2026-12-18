#!/usr/bin/env php
<?php
/**
 * bin/agentdoc.php —— 把同级仓的框架/资产清单「拉」进本仓
 *
 * 为什么是「拉」：框架仓的 post-receive 只自动写二进制，推送由维护者点头；让源仓反向推
 * 一个公开仓（本仓是 AGPL 双重授权）既需要跨仓凭据，也会在「每次 push」这种没有产物校验的
 * 时机自动发布内容。改成消费方装配，触发点天然落在「本仓要更新清单时」，且一条命令扫全部源。
 *
 * 产物（都带出处三元组，AGENTS.md 里对应区块只是这些 JSON 的摘要表）：
 *   docs/xqkeji-api.json     应用侧真引用到的框架类与方法（优先用框架仓的 tools/agentdoc.php 源码模式）
 *   docs/app-inventory.json  应用侧元素/表格/事件/模型/控制器名录
 *   docs/js-assets.json      xq-res/* 前端包的 composer 名、站点落点、window 全局
 *
 * 用法：
 *   php bin/agentdoc.php            生成三份 JSON 并重写 AGENTS.md 的三个标记区块
 *   php bin/agentdoc.php --check    只比对漂移（忽略 generated 时间戳），有差异退出 1
 *   php bin/agentdoc.php --top=20   AGENTS.md 里框架类摘要表的行数
 *   php bin/agentdoc.php --paths    打印各输入源解析到的位置与可用性（换机器第一步自检，不落盘）
 *
 * 谁需要跑：只有维护机要跑——三个输入源按同级 checkout 摆放，产物落进 docs/ 之后，装好 vendor 的
 * 消费者直接读 JSON。三个源里只有「应用引用扫描」「前端资产包」在 vendor 有等价物；框架源码永远没有
 * （框架是编译进 PHP 的扩展，vendor 里不含 `.zep`），缺它只会退回反射模式。
 *
 * 源仓位置（相对本仓根，可环境变量覆盖）：
 *   XQ_EXT_REPO=../../xqkeji  XQ_APP_REPOS=../xq-app-base/src,../xq-app-admin/src,app  XQ_RES_DIR=../../xq-res
 */

$opts = getopt('', ['check', 'top::', 'paths']);
$check = array_key_exists('check', $opts);
$top = (int) ($opts['top'] ?? 15);
$root = dirname(__DIR__);
$here = static function (string $p) use ($root): string {
    return normalize($p[0] === '/' || preg_match('#^[A-Za-z]:#', $p) ? $p : $root . '/' . $p);
};

// 源仓按「相对本仓根」的配置串解析。写进产物与提示的是这个串本身，展开后的绝对路径只出现在 --paths 的控制台输出里
$extCfg = getenv('XQ_EXT_REPO') ?: '../../xqkeji';
$appRepos = getenv('XQ_APP_REPOS') ?: '../xq-app-base/src,../xq-app-admin/src,app';
$resCfg = getenv('XQ_RES_DIR') ?: '../../xq-res';
$extRepo = $here($extCfg);
$resDir = $here($resCfg);

if (array_key_exists('paths', $opts)) {
    printf("本仓        : %s\n", $root);
    printf("框架源码仓  : %s -> %s｜%s\n", $extCfg, $extRepo ?: '未解析到',
        is_file($extRepo . '/tools/agentdoc.php')
            ? '在（xqkeji-api 走源码模式，带中文语义）' : '不在（xqkeji-api 退回反射：只有名录，中文语义丢）');
    foreach (preg_split('/[,;]/', $appRepos) as $d) {
        $d = trim($d);
        if ($d !== '') {
            printf("引用扫描源  : %s -> %s\n", $d, $here($d) ?: '不存在（used 按 0 计，--consumer 表可能整块空掉）');
        }
    }
    printf("资产包目录  : %s -> %s｜%s\n", $resCfg, $resDir ?: '未解析到',
        is_dir($resDir) ? '在（js-assets 表的来源）' : '不在（js-assets 表为空）');
    if (preg_match('#/vendor/#', $resDir)) {
        // composer 安装的包目录里没有 .git，git -C 会向上冒泡，取到的是消费方仓自己的 ref/标签
        fwrite(STDERR, "资产包目录在 vendor 下：包标签会冒泡成消费方仓的同一个值，装机版本要看 vendor/composer/installed.json\n");
    }
    printf("php         : %s｜ini=%s｜mbstring=%s\n", PHP_BINARY, php_ini_loaded_file() ?: '(默认)',
        extension_loaded('mbstring') ? 'on' : 'off');
    printf("xqkeji 扩展 : %s\n", extension_loaded('xqkeji') ? (string) phpversion('xqkeji') : '未装载（反射兜底也不可用）');
    exit(0);
}

$out = [
    'xqkeji-api' => extApi($extRepo, $extCfg, $top, $here, $appRepos),
    'app-inventory' => appInventory($appRepos, $here, $root),
    'js-assets' => jsAssets($resDir, $resCfg),
];

$drift = [];
if (!$check && !is_dir($root . '/docs')) {
    mkdir($root . '/docs', 0777, true);
    fwrite(STDERR, "已创建 docs/\n");
}
foreach ($out as $name => $block) {
    $file = $root . '/docs/' . $name . '.json';
    $json = json_encode($block['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    if ($check) {
        if (!sameJson(is_file($file) ? (string) file_get_contents($file) : '', $json)) {
            $drift[] = $name . '.json';
        }
    } elseif (file_put_contents($file, $json) === false) {
        fwrite(STDERR, "写入失败: {$file}\n");
        exit(1);
    }
}
rewriteAgents($root . '/AGENTS.md', $out, $check, $drift);
printf("%s 清单区块: %s%s\n", $check ? '校验' : '已生成', implode(', ', array_keys($out)),
    $drift ? "；漂移: " . implode(' ', $drift) : '');
exit($drift ? 1 : 0);

/** Windows 的 realpath 拒绝含 .. 的路径，先折段再解析 */
function normalize(string $path): string
{
    $abs = preg_match('#^([A-Za-z]:[\\\\/]|[\\\\/])#', $path) ? $path : (string) getcwd() . '/' . $path;
    $drive = '';
    if (preg_match('#^([A-Za-z]:)#', $abs, $m)) {
        $drive = $m[1];
        $abs = substr($abs, 2);
    }
    $rootSlash = $drive !== '' || (isset($abs[0]) && $abs[0] === '/') ? '/' : '';
    $parts = [];
    foreach (preg_split('#[\\\\/]+#', $abs) as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..' && $parts && end($parts) !== '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $seg;
    }
    $real = realpath($drive . $rootSlash . implode('/', $parts));
    return $real === false ? '' : str_replace('\\', '/', $real);
}

function repoMeta(string $dir): array
{
    if ($dir === '' || !is_dir($dir)) {
        return ['repo' => '', 'ref' => '', 'tag' => '', 'version' => ''];
    }
    $git = static function (string $cmd) use ($dir): string {
        // 重定向目标要分平台：cmd 下 /dev/null 会打成「找不到路径」
        $null = defined('PHP_WINDOWS_VERSION_BUILD') ? 'NUL' : '/dev/null';
        exec('git -C ' . escapeshellarg($dir) . ' ' . $cmd . ' 2>' . $null, $o, $c);
        return $c === 0 && isset($o[0]) ? trim($o[0]) : '';
    };
    $cfg = @json_decode((string) @file_get_contents($dir . '/config.json'), true);
    return [
        'repo' => basename($dir),
        'ref' => $git('rev-parse HEAD'),
        'tag' => $git('describe --tags --abbrev=0 HEAD'),
        'version' => is_array($cfg) && isset($cfg['version']) ? (string) $cfg['version'] : '',
    ];
}

/** 框架 API：源码模式优先（有中文语义），源码仓不在就退本进程反射（只有名录） */
function extApi(string $extRepo, string $extCfg, int $top, callable $here, string $appRepos): array
{
    $gen = $extRepo . '/tools/agentdoc.php';
    $mode = 'reflection';
    $data = null;
    // 引用扫描目录转发给子进程，让「被 app 引用」计数与 app-inventory 用同一套源；
    // 一个都不存在时不转发，让子进程用它自己的默认（相对框架仓的同级布局）
    $usedFrom = [];
    foreach (preg_split('/[,;]/', $appRepos) as $d) {
        $p = $here(trim($d));
        if ($p !== '' && is_dir($p)) {
            $usedFrom[] = $p;
        }
    }
    if ($extRepo === '' || !is_file($gen)) {
        // 这一档以前是完全静默的：别人布局不同就默默丢中文语义，所以必须点名
        fwrite(STDERR, "框架源码仓（XQ_EXT_REPO={$extCfg}）里没有 tools/agentdoc.php，已退回反射模式：产物只有名录、没有中文语义\n");
    } else {
        // 子进程不带 -c 时拿不到宿主的 extension_dir/mbstring，源码模式会当场 fatal
        // stderr 必须与 stdout 分流：并进来的「扫描目录不存在」告警会拼在 JSON 前面，让 json_decode 失败，
        // 看着像「生成器坏了」，实际只是布局差异
        $ini = php_ini_loaded_file();
        $errFile = (string) tempnam(sys_get_temp_dir(), 'xqad');
        $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '')
            . ' ' . escapeshellarg($gen)
            . ' --consumer --repo=' . escapeshellarg($extRepo)
            . ($usedFrom ? ' --used-from=' . escapeshellarg(implode(',', $usedFrom)) : '')
            . ' 2>' . escapeshellarg($errFile);
        exec($cmd, $lines, $code);
        $json = implode("\n", $lines);
        $decoded = json_decode($json, true);
        // 判定看产物结构，不看 exit code：子进程可能 exit=0 却只吐告警文本，也可能 exit=0 交出空类集
        if (is_array($decoded) && isset($decoded['classes'])) {
            $data = $decoded;
            $mode = (string) ($decoded['meta']['mode'] ?? 'zep-source');
            if ($top > 0 && count($decoded['classes']) === 0) {
                fwrite(STDERR, "源码模式返回 0 个类：多半是 XQ_APP_REPOS 指向的目录不存在，引用计数没有来源\n");
            }
        } else {
            fwrite(STDERR, "框架源码清单没解析出 JSON（exit={$code}，stdout 开头：" . cut($json, 120) . "），已退回反射\n");
        }
        $errs = is_file($errFile) ? array_values(array_filter(explode("\n", (string) file_get_contents($errFile)))) : [];
        @unlink($errFile);
        foreach (array_slice($errs, 0, 5) as $l) {
            fwrite(STDERR, "  子进程: " . rtrim($l) . "\n");   // 成功也要转述，否则布局差异被吞掉
        }
    }
    if ($data === null) {
        if (!extension_loaded('xqkeji')) {
            return ['data' => ['meta' => ['generator' => 'fast-admin/bin/agentdoc.php', 'mode' => 'unavailable',
                'source' => repoMeta($extRepo), 'generated' => date('c'), 'counts' => ['classes' => 0]],
                'classes' => []], 'md' => "（清单不可用：既没有框架源码仓，本进程也未装载 xqkeji 扩展）",
                'top' => $top];
        }
        $classes = [];
        foreach (array_merge(get_declared_classes(), get_declared_interfaces()) as $c) {
            if (strpos($c, 'xqkeji\\') !== 0) {
                continue;
            }
            $r = new ReflectionClass($c);
            $methods = [];
            foreach ($r->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
                if ($m->getDeclaringClass()->getName() !== $c) {
                    continue;
                }
                $methods[] = ['name' => $m->getName(), 'visibility' => 'public', 'static' => $m->isStatic(),
                    'signature' => $m->getName() . '()', 'doc' => ''];
            }
            $classes[] = ['fqn' => $c, 'kind' => $r->isInterface() ? 'interface' : 'class',
                'extends' => $r->getParentClass() ? $r->getParentClass()->getName() : null,
                'doc' => '', 'used' => 0, 'methods' => $methods];
        }
        $data = ['classes' => $classes];
    }
    $meta = repoMeta($extRepo);
    $data['meta'] = array_merge($data['meta'] ?? [], [
        'generator' => 'fast-admin/bin/agentdoc.php -> ' . basename($extRepo) . '/tools/agentdoc.php',
        'mode' => $mode,
        'source' => $meta,
        'ext_version' => $meta['version'],
        'generated' => date('c'),
    ]);
    return ['data' => $data, 'md' => extTable($data['classes'], $top, $meta), 'top' => $top];
}

function extTable(array $classes, int $top, array $meta): string
{
    usort($classes, fn ($a, $b) => [$b['used'] ?? 0, count($b['methods'])] <=> [$a['used'] ?? 0, count($a['methods'])]);
    $rows = [];
    foreach (array_slice($classes, 0, max(1, $top)) as $c) {
        $public = 0;
        foreach ($c['methods'] as $m) {
            $public += ($m['visibility'] ?? 'public') === 'public' ? 1 : 0;
        }
        $rows[] = sprintf("| `%s` | %d | %d | %s |", $c['fqn'], $public, $c['used'] ?? 0,
            cell($c['doc'] !== '' ? $c['doc'] : ($c['extends'] ?? '')));
    }
    return implode("\n", array_merge(
        ["出处：`xqkeji` " . ($meta['version'] ?: '?') . " / " . substr($meta['ref'], 0, 7) . " / 标签 " . ($meta['tag'] ?: '-')],
        ["", "| 类 | 公开方法 | 被 app 引用 | 说明 |", "|---|--:|--:|---|"],
        $rows
    ));
}

/** 应用侧名录：只按「路径即角色」归类，方法签名留给框架清单，这里解决「有什么可继承」 */
function appInventory(string $dirs, callable $here, string $root): array
{
    $seen = [];
    foreach (preg_split('/[,;]/', $dirs) as $d) {
        $dir = $here(trim($d));
        if ($dir === '' || !is_dir($dir)) {
            fwrite(STDERR, "应用侧引用扫描目录不存在，已跳过: {$d}（app-inventory 少一块来源）\n");
            continue;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || strtolower($f->getExtension()) !== 'php') {
                continue;
            }
            $c = phpClassOf($f->getPathname(), $dir);
            if ($c === null) {
                continue;
            }
            $seen[] = $c;
        }
    }
    $roles = [];
    foreach ($seen as $c) {
        $roles[$c['role']] = ($roles[$c['role']] ?? 0) + 1;
    }
    $meta = repoMeta($root);
    usort($seen, fn ($a, $b) => strcmp($a['fqn'], $b['fqn']));
    $md = ["出处：本仓 " . substr($meta['ref'], 0, 7) . "；扫描目录 {$dirs}", "",
        "| 角色 | 数量 | 代表类 |", "|---|--:|---|"];
    foreach ($roles as $role => $n) {
        $pick = '';
        foreach ($seen as $c) {
            if ($c['role'] === $role) {
                $pick = $c['fqn'];
                break;
            }
        }
        $md[] = sprintf("| %s | %d | `%s` |", $role, $n, $pick);
    }
    return ['data' => ['meta' => ['generator' => 'fast-admin/bin/agentdoc.php', 'mode' => 'php-source',
        'source' => $meta, 'scanned' => $dirs, 'generated' => date('c'),
        'counts' => ['classes' => count($seen), 'roles' => count($roles)]], 'classes' => $seen],
        'md' => implode("\n", $md)];
}

function phpClassOf(string $file, string $rootDir): ?array
{
    $src = (string) file_get_contents($file);
    if (!preg_match('/^[ \t]*(?:(?:abstract|final)[ \t]+)?(class|interface|trait)[ \t]+([A-Za-z0-9_]+)/m', $src, $m)) {
        return null;
    }
    $ns = preg_match('/^[ \t]*namespace[ \t]+([A-Za-z0-9_\\\\]+)/m', $src, $n) ? rtrim($n[1], '\\') : '';
    $ext = preg_match('/^[ \t]*(?:(?:abstract|final)[ \t]+)?(?:class|interface)[ \t]+[A-Za-z0-9_]+[ \t]+extends[ \t]+([A-Za-z0-9_\\\\]+)/m', $src, $e) ? $e[1] : null;
    $methods = [];
    if (preg_match_all('/^[ \t]*(?:final[ \t]+|static[ \t]+)*public[ \t]+(?:static[ \t]+)?function[ \t]+([A-Za-z0-9_]+)/m', $src, $mm)) {
        $methods = $mm[1];
    }
    $doc = '';
    /** 取紧邻声明的那段注释：文件头常另有许可证注释，抓第一个 /** 会拿错 */
    preg_match('#^[ \t]*(?:(?:abstract|final)[ \t]+)?(?:class|interface|trait)[ \t]+' . preg_quote($m[2], '#') . '#m', $src, $head, PREG_OFFSET_CAPTURE);
    $blocks = [];
    if (preg_match_all('#/\*\*(.*?)\*/#s', substr($src, 0, (int) ($head[0][1] ?? strlen($src))), $all, PREG_SET_ORDER)) {
        $doc = firstLine($all[count($all) - 1][1]);
    }
    $rel = str_replace('\\', '/', substr($file, strlen($rootDir) + 1));
    return ['fqn' => $ns === '' ? $m[2] : $ns . '\\' . $m[2], 'kind' => $m[1], 'extends' => $ext,
        'role' => roleOf($rel), 'file' => $rel, 'doc' => $doc, 'methods' => $methods];
}

/** 路径即角色：form/element、table、event、model、controller、middleware… */
function roleOf(string $rel): string
{
    $segs = explode('/', strtolower($rel));
    array_pop($segs);
    foreach (['form/element', 'table/element', 'form/template', 'form', 'table', 'event', 'model', 'controller',
        'middleware', 'midware', 'validator', 'view', 'config', 'lang', 'service'] as $role) {
        if (in_array($role, $segs, true) || in_array(str_replace('/', '-', $role), $segs, true)) {
            return $role;
        }
    }
    return $segs ? implode('/', array_slice($segs, -2)) : 'root';
}

/** xq-res 前端包：站点落点取自 composer 的 post-package-install 映射，全局取自源码里的 window.xq*，
 *  契约小节取自 README 里标题含「契约」的那几节（已有约定，不额外造手写文档） */
function jsAssets(string $resDir, string $resCfg): array
{
    if ($resDir === '' || !is_dir($resDir)) {
        fwrite(STDERR, "找不到前端资产包目录（XQ_RES_DIR={$resCfg}），已跳过：js-assets 表会是空的\n");
        return ['data' => ['meta' => ['generator' => 'fast-admin/bin/agentdoc.php', 'source' => ['repo' => basename($resDir),
            'ref' => '', 'tag' => '', 'version' => ''], 'generated' => date('c'), 'counts' => ['packages' => 0]],
            'packages' => []], 'md' => '（资产包目录 `' . $resCfg . '` 不存在，未生成清单：用 XQ_RES_DIR 指到同级 xq-res 仓）'];
    }
    $pkgs = [];
    foreach (glob($resDir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (!is_file($dir . '/composer.json')) {
            continue;
        }
        $cfg = @json_decode((string) file_get_contents($dir . '/composer.json'), true);
        if (!is_array($cfg) || strpos((string) ($cfg['name'] ?? ''), 'xqkeji/') !== 0) {
            continue;
        }
        $meta = repoMeta($dir);
        $dest = [];
        foreach ((array) ($cfg['extra']['post-package-install'] ?? []) as $step) {
            foreach ((array) ($step['param'][0] ?? []) as $to) {
                $dest[] = trim((string) $to, '/');
            }
        }
        $globals = [];
        if (is_dir($dir . '/src')) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir . '/src', FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && strtolower($f->getExtension()) === 'js') {
                    $js = (string) file_get_contents($f->getPathname());
                    if (preg_match_all('/window\.(xq[A-Za-z0-9_]+)\s*=/', $js, $gm)) {
                        $globals = array_values(array_unique(array_merge($globals, $gm[1])));
                    }
                }
            }
        }
        sort($globals);
        $rules = [];
        if (is_file($dir . '/README.md')
            && preg_match_all('/^#{2,3}[ \t]+(.*)$/m', (string) file_get_contents($dir . '/README.md'), $rh)) {
            foreach ($rh[1] as $h) {
                if (strpos($h, '契约') !== false) {
                    $rules[] = trim($h);
                }
            }
        }
        $pkgs[] = ['package' => $cfg['name'], 'dir' => basename($dir), 'tag' => $meta['tag'],
            'ref' => substr($meta['ref'], 0, 7), 'site_path' => $dest, 'globals' => $globals,
            'contract_sections' => $rules,
            'description' => cut((string) ($cfg['description'] ?? ''), 60)];
    }
    usort($pkgs, fn ($a, $b) => strcmp($a['package'], $b['package']));
    // 出处写配置串而不是展开后的绝对路径：产物要跨机器可比，否则两人各跑一次就各写各的盘符
    $md = ['出处：`' . $resCfg . '`（相对本仓根，`XQ_RES_DIR` 可覆盖；「标签」列是逐包 `git describe` 现取，'
        . '包目录自己没有 `.git` 时会向上冒泡成宿主仓的同一个标签，vendor 安装下不可信，装机版本看 `vendor/composer/installed.json`）', '',
        '| 包 | 标签 | 站点目录 | window 全局 | README 契约小节 |', '|---|---|---|---|---|'];
    $withRules = 0;
    foreach ($pkgs as $p) {
        $n = count($p['contract_sections']);
        $withRules += $n > 0 ? 1 : 0;
        $md[] = sprintf("| `%s` | %s | %s | %s | %s |", $p['package'], $p['tag'] ?: '-',
            cell(implode(' ', $p['site_path'])), cell(implode(' ', $p['globals'])),
            $n === 0 ? '' : $n . '：' . cell(implode('、', array_map(fn ($h) => cut($h, 14), array_slice($p['contract_sections'], 0, 2)))));
    }
    return ['data' => ['meta' => ['generator' => 'fast-admin/bin/agentdoc.php', 'source' => ['repo' => basename($resDir)],
        'generated' => date('c'), 'counts' => ['packages' => count($pkgs), 'with_contract' => $withRules]],
        'packages' => $pkgs],
        'md' => implode("\n", $md)];
}

function cut(string $s, int $n): string
{
    return mb_strlen($s) > $n ? mb_substr($s, 0, $n) . '…' : $s;
}

/** 注释块里第一行有正文的（许可证头、@tag 行都不算） */
function firstLine(string $block): string
{
    foreach (preg_split('/\r\n|\r|\n/', $block) as $l) {
        $l = trim((string) preg_replace('/^\s*\*\s?/', '', $l));
        if ($l !== '' && $l[0] !== '@') {
            return cut($l, 80);
        }
    }
    return '';
}

function cell(string $s): string
{
    return str_replace('|', '\\|', trim($s));
}

/** 忽略生成时间戳比较两份 JSON */
function sameJson(string $a, string $b): bool
{
    $na = json_decode($a, true);
    $nb = json_decode($b, true);
    if (!is_array($na) || !is_array($nb)) {
        return false;
    }
    $strip = static function (array $n): array {
        unset($n['meta']['generated']);
        return $n;
    };
    return $strip($na) == $strip($nb);
}

/** 标记区块整体替换；二进制读写避免任何换行转换，缺标记就报错而不是静默追加 */
function rewriteAgents(string $file, array $out, bool $check, array &$drift): bool
{
    if (!is_file($file)) {
        fwrite(STDERR, "找不到 {$file}\n");
        exit(1);
    }
    $text = (string) file_get_contents($file);
    $next = $text;
    foreach ($out as $name => $block) {
        $begin = "<!-- BEGIN {$name} -->";
        $end = "<!-- END {$name} -->";
        $p = strpos($next, $begin);
        $q = strpos($next, $end);
        if ($p === false || $q === false || $q < $p) {
            fwrite(STDERR, "AGENTS.md 缺少 {$begin} / {$end} 标记，未做任何改动\n");
            exit(1);
        }
        $body = $begin . "\n<!-- 由 bin/agentdoc.php 生成，勿手改 -->\n" . $block['md'] . "\n" . $end;
        $next = substr($next, 0, $p) . $body . substr($next, $q + strlen($end));
    }
    if ($next !== $text) {
        if ($check) {
            $drift[] = 'AGENTS.md';
        } else {
            file_put_contents($file, $next);
            fwrite(STDERR, "AGENTS.md 区块已更新（生成模式下不算漂移）\n");
        }
    }
    return true;
}
