<?php

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

/**
 * URL组装 支持不同URL模式
 *
 * 委托 {@see \Candy\Core\Trait\Url\UrlGenerator::build()} 实现；实例由 {@see N()} 容器解析。
 * 支持PATHINFO、REWRITE、GET等多种URL模式，并兼容各种特殊格式的URL构建需求。
 *
 * 使用示例：
 * - 基本URL: U('Index/index') - 生成控制器/操作的URL
 * - 带参数: U('User/detail', ['id' => 1]) - 生成带参数的URL
 * - 锚点和域名: U('Article/read#section1@blog.example.com') - 生成带锚点和指定域名的URL
 * - 跨应用: U('Admin://User/index') - 生成跨应用的URL
 * - 二维数组参数: U(['Index/index', ['id' => 1], 'html', true]) - 使用数组方式传递所有参数
 *
 * @param mixed ...$params 可变参数列表，支持多种传参方式：
 *                        - 单参数模式: U('Index/index')
 *                        - 双参数模式: U('Index/index', ['id' => 1])
 *                        - 数组模式: U(['Index/index', ['id' => 1], 'html', true])
 * @return string 组装好的URL字符串
 */
function U(...$params): string
{
	return N(\Candy\Core\Trait\Url\UrlGenerator::class)->build(...$params);
}

/**
 * 解析 URL 组件（PHP 8.5+ 优先走标准 URI 扩展，低版本回退 parse_url）
 *
 * 返回结构与 parse_url() 一致（scheme/user/pass/host/port/path/query/fragment），
 * 仅保留有值的键；解析失败返回空数组。
 *
 * @param string $url 待解析 URL
 * @return array<string,int|string> URL 组件
 */
function urlParse(string $url): array
{
	if (class_exists('Uri\\Rfc3986\\Uri')) {
		try {
			$uri = new \Uri\Rfc3986\Uri($url);
			$out = [];
			$items = [
				'scheme' => $uri->getScheme(),
				'user' => $uri->getUsername(),
				'pass' => $uri->getPassword(),
				'host' => $uri->getHost(),
				'port' => $uri->getPort(),
				'path' => $uri->getPath(),
				'query' => $uri->getQuery(),
				'fragment' => $uri->getFragment(),
			];
			foreach ($items as $key => $val) {
				if ($val !== null && $val !== '') {
					$out[$key] = $val;
				}
			}
			return $out;
		} catch (\Throwable $e) {
			// 非法 URI 退回 parse_url（保持旧行为，不抛）
		}
	}
	$parts = @parse_url($url);
	return is_array($parts) ? $parts : [];
}
