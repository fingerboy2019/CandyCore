<?php
/***
 * SSO 初始化器
 *
 * 业务说明：框架能力不带登录表单，开发者执行一次即可拥有可用的 SSO 服务端：
 *   ① 发布 Source/Inc/Sso.inc.php 配置（含自动生成的端点令牌与 JWT 密钥）
 *   ② 建表（sso_client / sso_request / sso_code / sso_token / sso_session）
 *   ③ 注册默认客户端 admin_console 与回调白名单
 *
 * 不做的事：不生成登录页、不改 Middleware、不写入任何账号。
 *
 * $Author: 刘森 (fingerboy@qq.com) $
 * $Date: 2026-12-29 $
 *
 * @package Candy\Extend\OAuth
 */
declare(strict_types=1);

namespace Candy\Extend\OAuth;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class Installer
{
    /** 默认回调地址（站内相对路径） */
    public const DEFAULT_CALLBACK = '/Admin/Login/ssoCallback.shtml';

    /**
     * 配置文件模板路径
     *
     * @return string
     * @static
     */
    public static function templatePath(): string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . 'Sso.inc.php';
    }

    /**
     * 项目配置文件路径
     *
     * @return string
     * @static
     */
    public static function configPath(): string
    {
        $inc = function_exists('C') ? (string)C('INCPATH') : '';
        if ($inc === '' && defined('INCPATH')) {
            $inc = (string)INCPATH;
        }
        if ($inc === '' && defined('CANDYROOT')) {
            $inc = rtrim((string)CANDYROOT, '/\\') . DIRECTORY_SEPARATOR . 'Source' . DIRECTORY_SEPARATOR . 'Inc' . DIRECTORY_SEPARATOR;
        }
        return rtrim($inc, '/\\') . DIRECTORY_SEPARATOR . 'Sso.inc.php';
    }

    /**
     * 执行初始化
     *
     * @param bool $force 覆盖已有配置
     * @param string $callback 默认客户端回调地址
     * @return array{code:int,message:string,data:array<string,mixed>}
     * @static
     */
    public static function install(bool $force = false, string $callback = self::DEFAULT_CALLBACK): array
    {
        $steps = [];

        $steps['config'] = self::publishConfig($force);
        if ((int)($steps['config']['code'] ?? 1) !== 0 && empty($steps['config']['skipped'])) {
            return ['code' => 1, 'message' => (string)$steps['config']['message'], 'data' => ['steps' => $steps]];
        }

        try {
            Store::migrate();
            $steps['schema'] = ['code' => 0, 'message' => 'SSO 数据表已就绪'];
        } catch (\Throwable $e) {
            $steps['schema'] = ['code' => 1, 'message' => '建表失败：' . $e->getMessage()];
            return ['code' => 1, 'message' => '建表失败', 'data' => ['steps' => $steps]];
        }

        try {
            $client = Store::ensureDefaultClient($callback);
            $steps['client'] = [
                'code'    => 0,
                'skipped' => !$client['created'],
                'message' => $client['created']
                    ? '已注册默认客户端 ' . $client['client_id'] . '，密钥：' . $client['client_secret'] . '（仅显示一次）'
                    : '默认客户端已存在：' . $client['client_id'],
            ];
        } catch (\Throwable $e) {
            $steps['client'] = ['code' => 1, 'message' => '注册客户端失败：' . $e->getMessage()];
            return ['code' => 1, 'message' => '注册客户端失败', 'data' => ['steps' => $steps]];
        }

        return [
            'code'    => 0,
            'message' => 'SSO 初始化完成',
            'data'    => [
                'steps'  => $steps,
                'config' => self::configPath(),
                'hint'   => '授权入口 /sys/sso?do=authorize；令牌接口 /sys/sso?do=token；'
                    . '项目侧需实现 ssoService() 钩子完成账号校验',
            ],
        ];
    }

    /**
     * 发布配置
     *
     * @param bool $force 覆盖
     * @return array{code:int,message:string,skipped?:bool,path?:string}
     * @static
     */
    public static function publishConfig(bool $force = false): array
    {
        $src = self::templatePath();
        $dst = self::configPath();
        if (!is_file($src)) {
            return ['code' => 1, 'message' => '模板缺失：' . $src];
        }
        if (is_file($dst) && !$force) {
            return ['code' => 0, 'skipped' => true, 'message' => '配置已存在：' . $dst, 'path' => $dst];
        }
        $dir = dirname($dst);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return ['code' => 1, 'message' => '无法创建目录：' . $dir];
        }

        $raw = (string)file_get_contents($src);
        // 模板里的占位符替换为真实随机值，避免所有项目共用同一密钥
        $raw = str_replace('__ENDPOINT_TOKEN__', bin2hex(random_bytes(16)), $raw);
        $raw = str_replace('__ACCESS_SECRET__', bin2hex(random_bytes(32)), $raw);
        $raw = str_replace('__REFRESH_SECRET__', bin2hex(random_bytes(32)), $raw);

        if (file_put_contents($dst, $raw) === false) {
            return ['code' => 1, 'message' => '写入失败：' . $dst];
        }
        // 与同目录其它 inc 保持一致：属主取目录属主，权限 0644（Web 进程必须可读）
        @chmod($dst, 0644);
        $owner = @fileowner($dir);
        $group = @filegroup($dir);
        if ($owner !== false && $group !== false) {
            @chown($dst, $owner);
            @chgrp($dst, $group);
        }

        return ['code' => 0, 'message' => '已发布配置：' . $dst, 'path' => $dst];
    }
}
