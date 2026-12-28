<?php
/**
 * 认证配置（框架默认）
 *
 * 项目覆盖：Source/Inc/Auth.inc.php（同名键覆盖）
 *
 * - open_id_secret：open_id 按应用派生的 HMAC 密钥（≥32 字符，启用后不能更换，
 *   否则所有 open_id 都会变，应用里的绑定全部失效）。为空时退回纯 sha256 派生。
 *   生成：bin2hex(random_bytes(32))
 *
 * @package Candy\Extend\Tools\Inc
 */
defined('CANDY') OR die('You Are A Bad Guy. o_O???');

return [
    'open_id_secret' => '',
];
