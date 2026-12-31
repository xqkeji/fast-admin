<?php
/*
 * 站点入口路由：门面由站点自己决定，不依赖模块的注册次序。
 * 需要 xqkeji 扩展 >= 1.6.9，旧版本不读这个文件。
 * 路由名不能带 @（@ 是「模块@路由名」的来源标记），handler 写全 模块\控制器@动作。
 * 省略 method 会同时注册 GET 与 POST；同一条 rule 被这里顶掉时，php error_log 落一行覆盖记录。
 * 开发模式（XQ_DEVELOP）改完下一个请求即生效；生产模式要等配置缓存过期（XQ_CACHE_TTL）或手工删缓存。
 * 纯后台站开箱即用；装官网模块后把 handler 换成首页（如 home\index@index）即可一行换门面。
 */
return [
	'entry'=>[
		'rule'=>'/',
		'handler'=>'admin\user@login',
		'host'=>'',
	],
];