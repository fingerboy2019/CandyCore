<?php
/**
 * 异步全局函数（吸收 Amp 方案 · 第 2 步）
 *
 *  async(callable): Future   启动协程（同步环境直接执行返回已完成 Future）
 *  delay(seconds): void      挂起当前协程等待（同步环境为 usleep）
 *  weakClosure(Closure): Closure  弱引用闭包（对象销毁后调用抛 Error）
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

/**
 * 弱引用闭包：闭包内绑定 $this 的对象销毁后，调用它抛 Error
 *
 * 用途：对象持有定时器/事件回调时（如 new Interval(0.5, weakClosure(fn () => $this->x()))），
 * 避免"对象 → 回调 → 对象"的循环引用让对象无法被回收。
 *
 * @param \Closure $closure 已绑定 $this 的闭包（静态闭包原样返回）
 * @return \Closure
 */
function weakClosure(\Closure $closure): \Closure
{
    $reflection = new \ReflectionFunction($closure);

    $that = $reflection->getClosureThis();
    if (!$that) {
        return $closure;
    }

    $reference = \WeakReference::create($that);

    // 内部类（如 Swoole\Coroutine\Channel 等内置类型的闭包）用无 scope 的 bindTo
    $scope = $reflection->getClosureScopeClass();
    $useBindTo = !$scope || $that::class !== $scope->name || $scope->isInternal();

    $methodName = $reflection->getShortName();
    if (!\str_starts_with($methodName, '{closure')) {
        // 一等可调用语法 / Closure::fromCallable() 的闭包：重新声明一个匿名闭包再绑定
        $closure = fn (mixed ...$args): mixed => $this->{$methodName}(...$args);
        if ($useBindTo && $scope) {
            $closure = $closure->bindTo(null, $scope->name);
        }
    } else {
        // 把闭包重新绑定到 WeakReference 对象上：断开对原对象 $that 的强引用
        $closure = $closure->bindTo($reference);
    }

    if (!$closure) {
        throw new \RuntimeException('无法重新绑定闭包（作用域：' . ($scope ? $scope->name : $that::class) . '）');
    }

    return static function (mixed ...$args) use ($reference, $closure, $useBindTo): mixed {
        $that = $reference->get();
        if (!$that) {
            throw new \Error('weakClosure 所引用的对象已销毁');
        }

        if ($useBindTo) {
            $closure = $closure->bindTo($that);
            if (!$closure) {
                throw new \RuntimeException('无法把闭包重新绑定到对象：' . $that::class);
            }
            return $closure(...$args);
        }

        return $closure->call($that, ...$args);
    };
}
