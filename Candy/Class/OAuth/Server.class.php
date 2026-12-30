<?php
/***
 * OAuth2 授权码 + PKCE 服务端
 *
 * 业务说明：框架内置的 SSO 服务端实现，供 /sys/sso 调用。共五个动作：
 *   authorize —— 校验客户端/回调/scope/PKCE，未登录时 302 到项目登录页（带回跳），
 *                已登录则签发一次性 code 并 302 回客户端回调
 *   token     —— 授权码换令牌（code + verifier）或刷新令牌轮换（refresh_token）
 *   verify    —— 校验访问令牌，返回账号信息（供资源服务器调用）
 *   userinfo  —— 同 verify，按 scope 裁剪字段
 *   revoke    —— 撤销令牌（按家族撤销全部派生令牌）
 *
 * 账号来源：项目实现全局函数 ssoAccount(string $clientId, array $session): ?array
 * 返回 ['id'=>账号id,'username'=>...,'nickname'=>...,'email'=>...]，未登录返回 null。
 * 未实现该钩子时视为未登录。
 *
 * $Author: 刘森 (fingerboy@qq.com) $
 * $Date: 2026-12-29 $
 *
 * @package Candy\Extend\OAuth
 */
declare(strict_types=1);

namespace Candy\Extend\OAuth;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class Server
{
    /**
     * SSO 是否启用
     *
     * @return bool
     * @static
     */
    public static function enabled(): bool
    {
        $config = self::config();
        return !empty($config['enabled']);
    }

    /**
     * 读取配置
     *
     * @return array<string,mixed>
     * @static
     */
    public static function config(): array
    {
        static $cache = null;
        if (is_array($cache)) {
            return $cache;
        }
        $config = [];
        if (function_exists('loadConfig')) {
            $config = (array)loadConfig('Sso');
        }
        if ($config === []) {
            // 端点早期执行时 INCPATH 尚未写入常量，按约定路径直接读项目覆盖文件
            $root = defined('CANDYROOT') ? rtrim((string)CANDYROOT, '/\\') : '';
            $file = $root === '' ? '' : $root . DIRECTORY_SEPARATOR . 'Source' . DIRECTORY_SEPARATOR . 'Inc' . DIRECTORY_SEPARATOR . 'Sso.inc.php';
            if ($file !== '' && is_file($file)) {
                $loaded = include $file;
                if (is_array($loaded)) {
                    $config = $loaded;
                }
            }
        }
        return $cache = $config;
    }

    /**
     * 分发动作
     *
     * @param string $action authorize|token|verify|userinfo|revoke
     * @return string
     * @static
     */
    public static function handle(string $action): string
    {
        return match ($action) {
            'authorize' => self::authorize(),
            'token'     => self::token(),
            'verify'    => self::verify(),
            'userinfo'  => self::userinfo(),
            'revoke'    => self::revoke(),
            default     => Protocol::error('unsupported_response_type', '未知动作：' . $action),
        };
    }

    /**
     * 授权入口
     *
     * @return string
     * @static
     */
    private static function authorize(): string
    {
        // 登录完成后回跳：带上授权请求哈希，参数从已落盘的请求里恢复
        $resumeHash = Protocol::input('sso_request');
        if ($resumeHash !== '') {
            return self::resume($resumeHash);
        }

        $clientId = Protocol::input('client_id');
        $client = $clientId === '' ? null : Store::client($clientId);
        if ($client === null || (int)$client['status'] !== 1) {
            return Protocol::error('invalid_client', '客户端不存在或已停用');
        }

        $redirectUri = Protocol::input('redirect_uri');
        $whitelist = self::splitList((string)($client['redirect_uris'] ?? ''));
        if (!Protocol::redirectAllowed($redirectUri, $whitelist)) {
            return Protocol::error('invalid_request', 'redirect_uri 不在白名单内');
        }

        $responseType = Protocol::input('response_type', 'code');
        if ($responseType !== 'code') {
            return self::redirectError($redirectUri, 'unsupported_response_type', '仅支持授权码模式', Protocol::input('state'));
        }

        $state = Protocol::input('state');
        if (!Protocol::validState($state)) {
            return self::redirectError($redirectUri, 'invalid_request', 'state 缺失或不合法', '');
        }

        $challenge = Protocol::input('code_challenge');
        $method = strtoupper(Protocol::input('code_challenge_method', 'S256'));
        if ($challenge === '' || !in_array($method, ['S256', 'PLAIN'], true)) {
            return self::redirectError($redirectUri, 'invalid_request', '缺少 PKCE code_challenge', $state);
        }

        $scope = Protocol::normalizeScopes(Protocol::input('scope'), self::allowedScopes($client));
        $nonce = Protocol::input('nonce');
        if ($nonce !== '' && !Protocol::validState($nonce)) {
            return self::redirectError($redirectUri, 'invalid_request', 'nonce 不合法', $state);
        }

        $requestHash = Protocol::hash($clientId . '|' . $redirectUri . '|' . $state . '|' . $challenge);
        $request = Store::request($requestHash);
        $account = self::currentAccount($clientId);

        if ($account === null) {
            // 未登录：先落盘授权请求，再回登录页（登录成功后带 request 回跳）
            Store::saveRequest([
                'request_hash'          => $requestHash,
                'client_id'             => $clientId,
                'redirect_uri'          => $redirectUri,
                'response_type'         => $responseType,
                'scope'                 => $scope,
                'state'                 => $state,
                'code_challenge'        => $challenge,
                'code_challenge_method' => $method,
                'nonce'                 => $nonce,
                'account_id'            => 0,
                'status'                => 'pending',
                'expires_at'            => time() + (int)($config['request_ttl'] ?? Protocol::REQUEST_TTL),
            ]);
            return self::redirectLogin($requestHash);
        }

        // 已登录：签发一次性授权码
        $code = Protocol::randomToken(32);
        Store::saveCode([
            'code_hash'             => Protocol::hash($code),
            'client_id'             => $clientId,
            'account_id'            => (int)$account['id'],
            'redirect_uri'          => $redirectUri,
            'scope'                 => $scope,
            'code_challenge'        => $challenge,
            'code_challenge_method' => $method,
            'nonce'                 => $nonce,
            'app_id'                => (string)($client['app_id'] ?? ''),
            'expires_at'            => time() + (int)(self::config()['code_ttl'] ?? Protocol::CODE_TTL),
        ]);
        if ($request !== null) {
            Store::markRequest($requestHash, 'approved', (int)$account['id']);
        }

        $params = ['code' => $code, 'state' => $state];
        return self::redirectTo($redirectUri, $params);
    }

    /**
     * 从已落盘的授权请求继续（登录完成后回跳）
     *
     * @param string $requestHash
     * @return string
     * @static
     */
    private static function resume(string $requestHash): string
    {
        if (preg_match('/^[a-f0-9]{64}$/', $requestHash) !== 1) {
            return Protocol::error('invalid_request', 'sso_request 不合法');
        }
        $request = Store::request($requestHash);
        if ($request === null) {
            return Protocol::error('invalid_request', '授权请求不存在');
        }
        if ((int)$request['expires_at'] < time()) {
            return Protocol::error('invalid_request', '授权请求已过期，请重新发起');
        }
        if ((string)$request['status'] === 'approved') {
            return Protocol::error('invalid_request', '授权请求已处理，请重新发起');
        }

        $account = self::currentAccount((string)$request['client_id']);
        if ($account === null) {
            // 仍未登录：回登录页
            return self::redirectLogin($requestHash);
        }

        $code = Protocol::randomToken(32);
        Store::saveCode([
            'code_hash'             => Protocol::hash($code),
            'client_id'             => (string)$request['client_id'],
            'account_id'            => (int)$account['id'],
            'redirect_uri'          => (string)$request['redirect_uri'],
            'scope'                 => (string)$request['scope'],
            'code_challenge'        => (string)$request['code_challenge'],
            'code_challenge_method' => (string)$request['code_challenge_method'],
            'nonce'                 => (string)$request['nonce'],
            'app_id'                => (string)(Store::client((string)$request['client_id'])['app_id'] ?? ''),
            'expires_at'            => time() + (int)(self::config()['code_ttl'] ?? Protocol::CODE_TTL),
        ]);
        Store::markRequest($requestHash, 'approved', (int)$account['id']);

        return self::redirectTo((string)$request['redirect_uri'], [
            'code'  => $code,
            'state' => (string)$request['state'],
        ]);
    }

    /**
     * 令牌端点：授权码兑换 / 刷新令牌轮换
     *
     * @return string
     * @static
     */
    private static function token(): string
    {
        $clientId = Protocol::input('client_id');
        $client = $clientId === '' ? null : Store::client($clientId);
        if ($client === null || (int)$client['status'] !== 1) {
            return Protocol::error('invalid_client', '客户端不存在或已停用');
        }
        if (!self::verifySecret($client, Protocol::input('client_secret'))) {
            return Protocol::error('invalid_client', 'client_secret 不正确');
        }

        $grantType = Protocol::input('grant_type');
        if ($grantType === 'authorization_code') {
            return self::grantByCode($client);
        }
        if ($grantType === 'refresh_token') {
            return self::grantByRefresh($client);
        }
        return Protocol::error('unsupported_grant_type', '仅支持 authorization_code 与 refresh_token');
    }

    /**
     * 授权码换令牌
     *
     * @param array $client 客户端行
     * @return string
     * @static
     */
    private static function grantByCode(array $client): string
    {
        $code = Protocol::input('code');
        $row = $code === '' ? null : Store::code(Protocol::hash($code));
        if ($row === null) {
            return Protocol::error('invalid_grant', '授权码不存在');
        }
        if ((int)$row['consumed_at'] !== 0) {
            // 授权码重放：撤销该账号在该客户端下的全部令牌
            Store::revokeAccount((int)$row['account_id'], (string)$client['client_id']);
            return Protocol::error('invalid_grant', '授权码已被使用');
        }
        if ((int)$row['expires_at'] < time()) {
            return Protocol::error('invalid_grant', '授权码已过期');
        }
        if (Protocol::input('redirect_uri') !== (string)$row['redirect_uri']) {
            return Protocol::error('invalid_grant', 'redirect_uri 与授权时不一致');
        }
        if (!Protocol::verifyPkce(Protocol::input('code_verifier'), (string)$row['code_challenge'], (string)$row['code_challenge_method'])) {
            return Protocol::error('invalid_grant', 'PKCE 校验失败');
        }
        if (Store::consumeCode(Protocol::hash($code)) === 0) {
            return Protocol::error('invalid_grant', '授权码并发消费失败');
        }

        $config = self::config();
        $accessTtl = (int)($config['access_ttl'] ?? 7200);
        $refreshTtl = (int)($config['refresh_ttl'] ?? 2592000);

        $sessionId = Protocol::randomToken(16);
        Store::saveSession([
            'session_id' => $sessionId,
            'account_id' => (int)$row['account_id'],
            'client_id'  => (string)$client['client_id'],
            'ip'         => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            'user_agent' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            'expires_at' => time() + $refreshTtl,
        ]);

        return self::issueTokens(
            (string)$client['client_id'],
            (int)$row['account_id'],
            $sessionId,
            (string)$row['scope'],
            Protocol::randomToken(16),
            $accessTtl,
            $refreshTtl
        );
    }

    /**
     * 刷新令牌轮换
     *
     * @param array $client 客户端行
     * @return string
     * @static
     */
    private static function grantByRefresh(array $client): string
    {
        $refresh = Protocol::input('refresh_token');
        $row = $refresh === '' ? null : Store::token(Protocol::hash($refresh), 'refresh');
        if ($row === null) {
            return Protocol::error('invalid_grant', '刷新令牌不存在');
        }
        if ((int)$row['revoked_at'] !== 0) {
            // 已撤销的刷新令牌被使用：判定为泄露，整家族作废
            Store::revokeFamily((string)$row['family_id']);
            return Protocol::error('invalid_grant', '刷新令牌已失效');
        }
        if ((int)$row['expires_at'] < time()) {
            return Protocol::error('invalid_grant', '刷新令牌已过期');
        }

        // 旧 refresh 立即作废，再签发同家族的新一对令牌
        Store::revokeFamily((string)$row['family_id']);

        $config = self::config();
        return self::issueTokens(
            (string)$client['client_id'],
            (int)$row['account_id'],
            (string)$row['session_id'],
            (string)$row['scope'],
            (string)$row['family_id'],
            (int)($config['access_ttl'] ?? 7200),
            (int)($config['refresh_ttl'] ?? 2592000)
        );
    }

    /**
     * 签发 access/refresh 令牌
     *
     * @param string $clientId
     * @param int $accountId
     * @param string $sessionId
     * @param string $scope
     * @param string $familyId
     * @param int $accessTtl
     * @param int $refreshTtl
     * @return string
     * @static
     */
    private static function issueTokens(
        string $clientId,
        int $accountId,
        string $sessionId,
        string $scope,
        string $familyId,
        int $accessTtl,
        int $refreshTtl
    ): string {
        $access = Protocol::randomToken(32);
        $refresh = Protocol::randomToken(32);

        Store::saveToken([
            'token_hash' => Protocol::hash($access),
            'token_type' => 'access',
            'family_id'  => $familyId,
            'client_id'  => $clientId,
            'account_id' => $accountId,
            'session_id' => $sessionId,
            'scope'      => $scope,
            'expires_at' => time() + $accessTtl,
        ]);
        Store::saveToken([
            'token_hash' => Protocol::hash($refresh),
            'token_type' => 'refresh',
            'family_id'  => $familyId,
            'client_id'  => $clientId,
            'account_id' => $accountId,
            'session_id' => $sessionId,
            'scope'      => $scope,
            'expires_at' => time() + $refreshTtl,
        ]);

        return (string)json_encode([
            'access_token'  => $access,
            'token_type'    => 'Bearer',
            'expires_in'    => $accessTtl,
            'refresh_token' => $refresh,
            'scope'         => $scope,
            'account_id'    => $accountId,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * 校验访问令牌
     *
     * @return string
     * @static
     */
    private static function verify(): string
    {
        $bearer = self::bearer();
        $row = $bearer === '' ? null : Store::token(Protocol::hash($bearer), 'access');
        if ($row === null || (int)$row['revoked_at'] !== 0) {
            return Protocol::error('invalid_token', '访问令牌无效');
        }
        if ((int)$row['expires_at'] < time()) {
            return Protocol::error('invalid_token', '访问令牌已过期');
        }
        return (string)json_encode([
            'active'     => true,
            'account_id' => (int)$row['account_id'],
            'client_id'  => (string)$row['client_id'],
            'scope'      => (string)$row['scope'],
            'exp'        => (int)$row['expires_at'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * 账号信息（按 scope 裁剪）
     *
     * @return string
     * @static
     */
    private static function userinfo(): string
    {
        $bearer = self::bearer();
        $row = $bearer === '' ? null : Store::token(Protocol::hash($bearer), 'access');
        if ($row === null || (int)$row['revoked_at'] !== 0 || (int)$row['expires_at'] < time()) {
            return Protocol::error('invalid_token', '访问令牌无效或已过期');
        }
        $account = self::accountById((int)$row['account_id']);
        if ($account === null) {
            return Protocol::error('invalid_token', '账号不存在或已停用');
        }

        $scopes = self::splitList((string)$row['scope'], ' ');
        $info = ['sub' => (string)$account['id']];
        if (in_array('profile', $scopes, true)) {
            $info['username'] = (string)($account['username'] ?? '');
            $info['nickname'] = (string)($account['nickname'] ?? '');
        }
        if (in_array('email', $scopes, true)) {
            $info['email'] = (string)($account['email'] ?? '');
        }
        return (string)json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * 撤销令牌
     *
     * @return string
     * @static
     */
    private static function revoke(): string
    {
        $token = Protocol::input('token') ?: self::bearer();
        if ($token === '') {
            return Protocol::error('invalid_request', '缺少 token');
        }
        foreach (['access', 'refresh'] as $type) {
            $row = Store::token(Protocol::hash($token), $type);
            if ($row !== null) {
                Store::revokeFamily((string)$row['family_id']);
                Store::revokeSession((string)$row['session_id']);
                return (string)json_encode(['revoked' => true]);
            }
        }
        return (string)json_encode(['revoked' => false, 'error_description' => '令牌不存在']);
    }

    /**
     * 当前登录账号
     *
     * @param string $clientId
     * @return array|null
     * @static
     */
    private static function currentAccount(string $clientId): ?array
    {
        $hook = self::projectHook('ssoAccount');
        if ($hook === null) {
            return null;
        }
        try {
            $account = $hook($clientId, $_SESSION ?? []);
        } catch (\Throwable) {
            return null;
        }
        return is_array($account) && !empty($account['id']) ? $account : null;
    }

    /**
     * 按账号 id 取账号
     *
     * @param int $accountId
     * @return array|null
     * @static
     */
    private static function accountById(int $accountId): ?array
    {
        $hook = self::projectHook('ssoAccountById');
        if ($hook === null) {
            return null;
        }
        try {
            $account = $hook($accountId);
        } catch (\Throwable) {
            return null;
        }
        return is_array($account) ? $account : null;
    }

    /**
     * 取项目钩子
     *
     * @param string $name 函数名
     * @return callable|null
     * @static
     */
    private static function projectHook(string $name): ?callable
    {
        if (function_exists($name)) {
            return $name;
        }
        $source = function_exists('C') ? (string)C('SOURCEPATH') : '';
        if ($source === '') {
            return null;
        }
        $file = rtrim($source, '/\\') . DIRECTORY_SEPARATOR . 'Func' . DIRECTORY_SEPARATOR . 'sso.func.php';
        if (is_file($file)) {
            require_once $file;
        }
        return function_exists($name) ? $name : null;
    }

    /**
     * 校验客户端密钥
     *
     * @param array $client 客户端行
     * @param string $secret 明文密钥
     * @return bool
     * @static
     */
    private static function verifySecret(array $client, string $secret): bool
    {
        if ((string)($client['client_kind'] ?? 'confidential') === 'public') {
            return true;
        }
        $hash = (string)($client['secret_hash'] ?? '');
        if ($hash === '' || $secret === '') {
            return false;
        }
        return hash_equals($hash, Protocol::hash($secret));
    }

    /**
     * 客户端允许的 scope
     *
     * @param array $client 客户端行
     * @return string[]
     * @static
     */
    private static function allowedScopes(array $client): array
    {
        $own = self::splitList((string)($client['scopes'] ?? ''), ' ');
        $global = (array)(self::config()['scopes'] ?? []);
        if ($own === []) {
            return $global;
        }
        return $global === [] ? $own : array_values(array_intersect($own, $global));
    }

    /**
     * 取 Bearer 令牌
     *
     * @return string
     * @static
     */
    private static function bearer(): string
    {
        $header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($header === '' && function_exists('getallheaders')) {
            $headers = getallheaders();
            foreach ((array)$headers as $key => $value) {
                if (strtolower((string)$key) === 'authorization') {
                    $header = (string)$value;
                    break;
                }
            }
        }
        if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $m) === 1) {
            return trim($m[1]);
        }
        return '';
    }

    /**
     * 拆列表
     *
     * @param string $value
     * @param string $by 分隔符（默认空白）
     * @return string[]
     * @static
     */
    private static function splitList(string $value, string $by = ''): array
    {
        $items = $by === '' ? preg_split('/[\s,\r\n]+/', trim($value)) : explode($by, $value);
        return array_values(array_filter(array_map('trim', (array)$items), static fn($i) => $i !== ''));
    }

    /**
     * 302 到项目登录页，带授权请求回跳
     *
     * @param string $requestHash
     * @return string
     * @static
     */
    private static function redirectLogin(string $requestHash): string
    {
        $login = (string)(self::config()['login_url'] ?? '/Admin/Login/index');
        $sep = str_contains($login, '?') ? '&' : '?';
        $url = $login . $sep . 'sso_request=' . rawurlencode($requestHash);
        self::sendRedirect($url);
        return '';
    }

    /**
     * 302 回客户端回调
     *
     * @param string $redirectUri
     * @param array $params
     * @return string
     * @static
     */
    private static function redirectTo(string $redirectUri, array $params): string
    {
        $sep = str_contains($redirectUri, '?') ? '&' : '?';
        self::sendRedirect($redirectUri . $sep . http_build_query($params));
        return '';
    }

    /**
     * 302 带错误回客户端
     *
     * @param string $redirectUri
     * @param string $error
     * @param string $description
     * @param string $state
     * @return string
     * @static
     */
    private static function redirectError(string $redirectUri, string $error, string $description, string $state): string
    {
        $params = ['error' => $error, 'error_description' => $description];
        if ($state !== '') {
            $params['state'] = $state;
        }
        return self::redirectTo($redirectUri, $params);
    }

    /**
     * 发送 302
     *
     * 用 Respond 显式发响应并中断：端点派发器会在返回后追加 JSON 输出，
     * 只设置 header 而不中断会被后续响应覆盖成 200。
     *
     * @param string $url
     * @return void
     * @static
     */
    private static function sendRedirect(string $url): void
    {
        if (class_exists('\Candy\Core\Respond')) {
            \Candy\Core\Respond::create('', 'html', 302)
                ->header(['Location' => $url, 'Cache-Control' => 'no-store'])
                ->send();
        }
        if (function_exists('stop')) {
            stop();
        }
    }
}
