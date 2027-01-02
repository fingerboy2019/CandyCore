<?php
/**
 * Amp 并发原语函数（amphp/amp，vendor 于 Candy/Vendor/Amp）
 *
 * 只加载 Amp 的函数定义（async / delay / trapSignal / now / weakClosure、
 * Future\await* 组合器）；类由 Candy 自动加载器按 Amp\ 命名空间加载。
 *
 * 版本：amphp/amp v3.1.3（MIT）
 * 依赖：revolt/event-loop（已在 Candy/Vendor/Revolt）
 */
defined('CANDY') OR die('You Are A Bad Guy. o_O???');

foreach (['functions.php', 'Future/functions.php', 'Internal/functions.php'] as $__ampFunc) {
	$__ampFile = CANDYPATH . 'Candy/Vendor/Amp/' . $__ampFunc;
	if (is_file($__ampFile)) {
		require_once $__ampFile;
	}
}
unset($__ampFunc, $__ampFile);
