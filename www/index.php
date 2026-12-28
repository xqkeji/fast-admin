<?php
date_default_timezone_set ( "Asia/Shanghai" );
header ( 'Content-Type: text/html; charset=utf-8' );
define('XQ_DEVELOP',true);
// 配置缓存的有界陈旧上限（秒），需 xqkeji 扩展 >= 1.6.5；不放开则维持原行为
// define('XQ_CACHE_TTL', 600);
$app=new xqkeji\App();
$app->run();

