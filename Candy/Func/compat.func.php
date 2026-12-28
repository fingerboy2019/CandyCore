<?php
/**
 * PHP 新版本内置函数的兼容实现（低版本可用，高版本自动跳过）
 *
 * 仅放「跨版本直接用得上」的纯函数；带版本门槛的新 API 走 class_exists/function_exists 探测。
 *
 * @package Candy\Func
 */

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

if (!function_exists('array_first')) {
	/**
	 * 返回数组第一个值（PHP 8.5 内置）；空数组返回 null
	 *
	 * @param array $array 数组
	 * @return mixed
	 */
	function array_first(array $array): mixed
	{
		foreach ($array as $value) {
			return $value;
		}
		return null;
	}
}

if (!function_exists('array_last')) {
	/**
	 * 返回数组最后一个值（PHP 8.5 内置）；空数组返回 null
	 *
	 * @param array $array 数组
	 * @return mixed
	 */
	function array_last(array $array): mixed
	{
		if ($array === []) {
			return null;
		}
		return $array[array_key_last($array)];
	}
}
