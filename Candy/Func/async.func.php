<?php
/**
 * 异步全局函数（吸收 Amp 方案 · 第 2 步）
 *
 *  async(callable): Future   启动协程（同步环境直接执行返回已完成 Future）
 *  delay(seconds): void      挂起当前协程等待（同步环境为 usleep）
 *
 * @package Candy\Extend\Async
 * @author 刘森 (fingerboy@qq.com)
 * @date 2027-01-02 21:40:00
 */
defined('CANDY') OR die('You Are A Bad Guy. o_O???');

use Candy\Extend\Async\Future;
use Candy\Extend\Async\Runtime;
use Candy\Extend\Async\Cancellation\CancellationInterface;

/**
 * 并发执行回调，返回 Future
 *
 * - Swoole 协程：新协程（Swoole\Coroutine::create）
 * - Workerman Fiber：Revolt 事件循环 queue（新 Fiber）
 * - 同步环境（FPM）：立即执行完，返回已完成 Future
 *
 * @param callable $callback
 * @return Future
 */
function async(callable $callback): Future
{
	$future = new Future();
	$runner = static function () use ($callback, $future): void {
		try {
			$future->resolve($callback());
		} catch (\Throwable $e) {
			$future->reject($e);
		}
	};

	$mode = Runtime::mode();
	if ($mode === Runtime::MODE_SYNC) {
		$runner();
		return $future;
	}
	if ($mode === Runtime::MODE_SWOOLE) {
		\Swoole\Coroutine::create($runner);
		return $future;
	}
	// fiber（Revolt）
	\Revolt\EventLoop::queue($runner);
	return $future;
}

/**
 * 挂起当前协程 $seconds 秒（同步环境 usleep）；可取消
 *
 * @param float $seconds
 * @param bool $reference 仅 Revolt 用：定时器是否保持事件循环存活（默认 true）
 * @param CancellationInterface|null $cancellation
 * @return void
 */
function delay(float $seconds, bool $reference = true, ?CancellationInterface $cancellation = null): void
{
	$cancellation?->throwIfRequested();
	if ($seconds <= 0) {
		return;
	}
	$mode = Runtime::mode();
	if ($mode === Runtime::MODE_SYNC) {
		usleep((int) round($seconds * 1_000_000));
		$cancellation?->throwIfRequested();
		return;
	}
	if ($mode === Runtime::MODE_SWOOLE) {
		\Swoole\Coroutine::sleep($seconds);
		$cancellation?->throwIfRequested();
		return;
	}
	// fiber（Revolt）
	$suspension = \Revolt\EventLoop::getSuspension();
	$done = false;
	$resume = static function () use (&$done, $suspension): void {
		if ($done) {
			return;
		}
		$done = true;
		$suspension->resume(null);
	};
	$timerId = \Revolt\EventLoop::delay($seconds, $resume);
	if (!$reference) {
		\Revolt\EventLoop::unreference($timerId);
	}
	$cancelId = null;
	if ($cancellation !== null) {
		$cancelId = $cancellation->subscribe($resume);
	}
	$suspension->suspend();
	\Revolt\EventLoop::cancel($timerId);
	if ($cancelId !== null) {
		$cancellation->unsubscribe($cancelId);
	}
	$cancellation?->throwIfRequested();
}
