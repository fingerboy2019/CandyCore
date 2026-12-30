<?php
/**
 * SSO / OAuth2 服务端配置（由 sso:init 发布）
 *
 * 本文件由 `php candy sso:init` 生成，占位符已替换为随机密钥。
 * 修改密钥会使已签发的令牌与已注册客户端失效。
 */
defined('CANDY') OR die('You Are A Bad Guy. o_O???');

return [
    // 服务端开关：初始化后置 true，/sys/sso 才对外提供授权与令牌接口
    'enabled' => true,

    // 端点访问令牌（/sys/sso 必须携带，防匿名爆破）
    'endpoint_token' => '__ENDPOINT_TOKEN__',

    // 授权码与刷新令牌签名密钥
    'access_secret'  => '__ACCESS_SECRET__',
    'refresh_secret' => '__REFRESH_SECRET__',

    // 允许的 scope（未列出的会被过滤）
    'scopes' => ['openid', 'profile', 'email'],

    // 授权码 / 授权请求有效期（秒）
    'code_ttl'    => 60,
    'request_ttl' => 300,

    // 令牌有效期（秒）
    'access_ttl'  => 7200,
    'refresh_ttl' => 2592000,

    // 本项目自身的客户端 id（回调白名单在 sso_client.redirect_uris）
    'default_client' => 'admin_console',

    // 默认客户端密钥（sso:init 输出后填入；留空则仅公开客户端可用）
    'default_client_secret' => '',

    // 未登录时的登录页（授权请求会以 sso_request 参数带回跳）
    'login_url' => '/Admin/Login/index.shtml',
];
