<?php
/**
 * RoadRunner HTTP worker（app 仓库文件，放 app 根）
 *
 * 与 www/index.php 的分工：index.php 里 new App()+run() 之前的那几行（autoload、XQ_DEVELOP 等
 * define）要搬到这里来，但绝不能 require index.php 本身——它尾部的 run() 走 FPM 出口 send()。
 *
 * 启动参数建议照给：
 *   php -d display_errors=0 -d log_errors=1 -d error_log=/var/log/rr-worker.log psr-worker.php
 * 实测纯 cli 下一旦有字节写进 stdout（含 display_errors 的 warning），headers_sent 永久为 true，
 * 本轮 session_start 自己就失败，框架层拦不住。
 *
 * Worker::create() 第一参数 interceptSideEffects 默认 true，SDK 会 ob_start(chunk_size=1) 并把
 * 缓冲内容改写去 php://stderr（worker/src/Internal/StdoutHandler.php），所以理论上有兜底；
 * 但那依赖 SDK 默认值，上面的 -d 参数仍然照给。
 */

use Spiral\RoadRunner\Http\HttpWorker;
use Spiral\RoadRunner\Http\Request as RrRequest;
use Spiral\RoadRunner\Worker;                     // roadrunner/worker >= 3.8（2.x 时代同名类在 spiral/roadrunner）
use xqkeji\App;
use xqkeji\http\Request as XqRequest;
use xqkeji\session\Manager as SessionManager;

// 与 www/index.php:2,4 同值：改那里要改这里，否则常驻与 FPM 两条路的时区和异常详略有差
date_default_timezone_set('Asia/Shanghai');
define('XQ_DEVELOP', true);
// 与 www/index.php 同：配置缓存的有界陈旧上限（秒），需 xqkeji 扩展 >= 1.6.5。
// 常驻进程里 App::reset() 每轮新建配置缓存实例，所以这个上限每轮都会重新判定
// define('XQ_CACHE_TTL', 600);

const APP_ROOT = __DIR__;
// C 请求初始化器对 SCRIPT_FILENAME 做 realpath，取不到就 zend_error(E_ERROR) 杀整个 worker，
// 所以这里必须指向一个真实存在的前端控制器
const FRONT_CONTROLLER = APP_ROOT . DIRECTORY_SEPARATOR . 'www' . DIRECTORY_SEPARATOR . 'index.php';

require APP_ROOT . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

// RR 不会自动建 multipart 的落盘目录（.rr.yaml 里 http.uploads.dir，改那里要改这里）。缺目录时
// 上传请求照样返回 200，文件却被丢掉，只在 RR 日志留一行 error opening the file。composer 钩子建的那次
// 会被 runtime 清理或老项目升级漏掉，所以 worker 起进程时再兜一次。
$rrUploads = APP_ROOT . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'rr-uploads';
if (!is_dir($rrUploads) && !@mkdir($rrUploads, 0777, true) && !is_dir($rrUploads)) {
    error_log('[psr-worker] 建不出上传临时目录 ' . $rrUploads . '，上传会静默丢文件：请手工创建并给写权限');
}

$http = new HttpWorker(Worker::create());
$baseServer = $_SERVER;   // CLI 快照：每轮从它派生，上一轮的请求级键不残留

while (($req = $http->waitRequest()) !== null) {
    $level = ob_get_level();   // 基线取在 try 外：App::handle 的注释要求入口负责按基线拍平

    try {
        $_SERVER = hydrateServer($req, $baseServer);
        $_GET    = $req->query;                                    // SDK 已 parse_str(rawQuery)
        $_POST   = resolvePost($req, $_SERVER['CONTENT_TYPE'] ?? '');
        $_COOKIE = $req->cookies;
        $_FILES  = toNativeFiles($req->uploads);

        // 顺序不可换：App::reset() 里的 xqkeji_request_initializer() 从 $_SERVER 重算
        // xq_http_host / xq_server_name / xq_request_time(_float)，早跑一步就是把上一轮再算一遍
        App::reset();
        $app = new App();                          // 构造期把实例绑进 App::$_app
        XqRequest::setBodyInput($req->body);       // 纯 cli 下 php://input 恒空
        http_response_code(200);                   // CLI 不重置该值，不复位就会把上一轮的 302 带进本轮

        $resp    = $app->handle(APP_ROOT);         // 实例方法：静态调用报 Non-static method
                                                   // 根要显式传，不传会用 xq_script_filename 推，
                                                   // 那是 worker 文件自己的位置，dirname(,2) 不是 app 根
        $status  = http_response_code() ?: 200;    // 返回对象的 getStatusCode() 恒为 200，真状态在 SAPI 侧
        $headers = $resp->getHeaders();            // 已是 name=>list<string>，respond 直接吃
        $body    = (string) $resp->getBody();      // 正文在对象里；run() 那条 echo+send 出口不适用
        // 会话的落盘与三个禁缓存头都由 App::handle() 在本轮末尾负责（fpm 下这三个头是 PHP
        // 会话模块自己发的）；X-Powered-By 不补：fpm 那句是 PHP 版本泄露，rr 少它是改进不是差距
    } catch (\Throwable $e) {
        // 异常从 App::handle() 里逃出来时，它末尾的 Manager::endRound() 被整段跳过：worker 里没有
        // FPM 那个"请求关闭自动写回"，本轮 read() 取到的会话排他锁就一直攥在这个进程里。
        // 持锁的 worker 之后可能一直空闲，同会话的请求落到别的 worker 上就要自旋满 10 秒再抛
        // Unable to lock（实测 /favicon.ico 也走会话，也跟着一起 500）。要等这个 worker 恰好
        // 再接到一次请求，才由下一轮开头的 App::reset() 顺手把锁放掉。
        SessionManager::endRound();
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        error_log('[psr-worker] ' . $e->getFile() . ':' . $e->getLine() . ' ' . $e->getMessage());
        $status  = 500;
        $headers = ['Content-Type' => ['text/plain; charset=UTF-8']];
        $body    = defined('XQ_DEVELOP') && XQ_DEVELOP ? $e->__toString() : 'Internal Server Error';
    }

    $http->respond($status, $body, $headers);
}

/**
 * RR 给的 $req->uri 是绝对式，而框架的 Request::getURI() 原样返回 REQUEST_URI，所以拆开再填
 */
function hydrateServer(RrRequest $req, array $base): array
{
    $parts  = parse_url($req->uri);
    $path   = $parts['path'] ?? '/';
    $query  = $parts['query'] ?? '';
    $scheme = $parts['scheme'] ?? 'http';
    // RR 只有自己终结 TLS 时才会把 uri 写成 https；dnmmp 的证书在 nginx 上，到 RR 这一段恒是
    // http，所以协议以 X-Forwarded-Proto 为准，否则框架推出来的 https 站点会按 http 生成绝对地址
    $scheme = forwardedProto($req->headers) ?? $scheme;
    $host   = $parts['host'] ?? 'localhost';
    $port   = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
    $https  = $scheme === 'https';

    $server = $base;
    $server['SCRIPT_FILENAME']    = FRONT_CONTROLLER;
    $server['DOCUMENT_ROOT']      = APP_ROOT . DIRECTORY_SEPARATOR . 'www';
    // Url::getBaseUri() 读 PHP_SELF 并取倒数两个斜杠之间的目录名（utils.c:29-59）。
    // "/index.php" 只有一个斜杠 → 返回空 → baseUri "/"，与 FPM 同值；子目录安装改成 "/子目录/index.php"
    $server['PHP_SELF']           = '/index.php';
    $server['SCRIPT_NAME']        = '/index.php';
    $server['REQUEST_URI']        = $path . ($query === '' ? '' : '?' . $query);
    $server['QUERY_STRING']       = $query;      // 不填则 Uri::getQuery() 恒空
    $server['REQUEST_METHOD']     = $req->method;
    $server['REQUEST_TIME']       = time();      // 缺这两个键 = E_ERROR 杀 worker
    $server['REQUEST_TIME_FLOAT'] = microtime(true);
    $server['REMOTE_ADDR']        = $req->getRemoteAddr();
    $server['SERVER_NAME']        = $host;
    $server['SERVER_PORT']        = $port;
    $server['HTTPS']              = $https ? 'on' : 'off';   // 不填方案默认 https
    $server['REQUEST_SCHEME']     = $scheme;
    // 只接受 HTTP/x.y，RR 可能给 "HTTP/2" → 非法值会抛，兜成 1.1
    $server['SERVER_PROTOCOL']    = preg_match('#^HTTP/\d\.\d$#', $req->protocol) ? $req->protocol : 'HTTP/1.1';
    $server['HTTP_HOST']          = $host . ($port === ($https ? 443 : 80) ? '' : ':' . $port); // 真 Host 头下面覆盖

    foreach ($req->headers as $name => $values) {
        $key = strtoupper(str_replace('-', '_', (string) $name));
        if ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
            $server[$key] = implode(', ', $values);
        } else {
            $server['HTTP_' . $key] = implode(', ', $values);
        }
    }

    // fpm 的 REMOTE_ADDR 是客户端（nginx 的 fastcgi_params 把 $remote_addr 传进来了），rr 的却是直连
    // 对端＝本站的 nginx 容器。框架的 getClientAddress() 只读 REMOTE_ADDR，所以不折这一步，IP 白名单、
    // 登录日志的 IP 列、封 IP 拿到的全是网关地址。
    $forwarded = forwardedClientIp($req->headers, peerIsTrusted($req->getRemoteAddr()));
    if ($forwarded !== null) {
        $server['REMOTE_ADDR'] = $forwarded;
    }

    return $server;
}

/**
 * 直连对端是否落在可信代理网段（XQ_TRUSTED_PROXIES，逗号分隔的 IPv4 CIDR）。
 * 没配、配错、对端非 IPv4 一律判不可信——不可信时转发头由客户端自己发，采信等于绕过白名单
 */
function peerIsTrusted(string $peer): bool
{
    $list = getenv('XQ_TRUSTED_PROXIES');
    if ($list === false || trim($list) === '') {
        return false;
    }

    // RR 给的是纯 IP，但换个传输层可能带端口，去掉再比
    $peer = preg_replace('#:\d+$#', '', $peer);
    if (filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        return false;
    }

    foreach (explode(',', $list) as $cidr) {
        if (inCidr($peer, trim($cidr))) {
            return true;
        }
    }

    return false;
}

function inCidr(string $ip, string $cidr): bool
{
    if ($cidr === '' || !preg_match('#^(\d+\.\d+\.\d+\.\d+)/(\d{1,2})$#', $cidr, $m) || (int) $m[2] > 32) {
        return false;
    }

    $mask = -1 << (32 - (int) $m[2]);

    return (ip2long($ip) & $mask) === (ip2long($m[1]) & $mask);
}

/**
 * 取 nginx 转来的真实客户端地址：X-Real-IP 是单值优先，否则取 X-Forwarded-For 最左一个
 * （多级代理会拼成 "客户端, 代理1, …"）。头名大小写不保证，和 forwardedProto 一样按名扫
 */
function forwardedClientIp(array $headers, bool $trusted): ?string
{
    if (!$trusted) {
        return null;
    }

    foreach (['x-real-ip', 'x-forwarded-for'] as $want) {
        foreach ($headers as $name => $values) {
            if (strcasecmp((string) $name, $want) !== 0) {
                continue;
            }

            $line = is_array($values) ? implode(',', $values) : (string) $values;
            $ip   = trim(explode(',', $line)[0]);

            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                return $ip;
            }
        }
    }

    return null;
}

/**
 * 取 X-Forwarded-Proto。多级代理会拼成 "https, http"，只看第一个；
 * 值不是 http/https 就当没这个头，交给 $req->uri 推。头名大小写不保证（RR 各传输层给过两种）
 */
function forwardedProto(array $headers): ?string
{
    foreach ($headers as $name => $values) {
        if (strcasecmp((string) $name, 'X-Forwarded-Proto') !== 0) {
            continue;
        }

        $line = is_array($values) ? implode(',', $values) : (string) $values;
        $first = trim(explode(',', $line)[0]);

        return $first === 'http' || $first === 'https' ? $first : null;
    }

    return null;
}

function resolvePost(RrRequest $req, string $contentType): array
{
    if ($req->parsed) {
        return (array) $req->getParsedBody();    // SDK 的 parsed 只对 JSON 置真
    }
    if (stripos($contentType, 'application/x-www-form-urlencoded') === 0) {
        parse_str($req->body, $post);            // 纯 cli 下 PHP 不填 $_POST
        return $post;
    }
    return [];
}

/**
 * RR 的 uploads 条目是 {name,error,tmpName,size,mime}；框架要原生 $_FILES 键名
 * （createUploadedFile 校验 tmp_name/size/error）。无 'name' 键＝同名字段多文件，递归
 */
function toNativeFiles(array $uploads): array
{
    $files = [];
    foreach ($uploads as $key => $item) {
        if (!isset($item['name'])) {
            $files[$key] = toNativeFiles((array) $item);
            continue;
        }
        $files[$key] = [
            'name'     => $item['name'],
            'type'     => $item['mime'],
            'tmp_name' => $item['tmpName'],
            'error'    => $item['error'],
            'size'     => $item['size'],
        ];
    }
    return $files;
}