<?php
/**
 * 当前上下文的取消对象（作用域）
 *
 * 让没有显式接收 CancellationInterface 参数的回调（如队列 handler、Cron handler）
 * 也能拿到"本次执行"的取消/超时/停机信号：
 *
 * ```php
 * CancellationContext::scope($cancellation, function () use ($args) {
 *     // 这里 CancellationContext::current() 就是 $cancellation
 * });
 * ```
 *
 * 作用域按 Fiber 隔离（WeakMap），同步环境退回单例槽位；
 * 因此协程并发时各任务互不串扰，退出作用域自动还原。
 *
 * @package Candy\Extend\Async\Cancellation
 * @author 刘森 (fingerboy@qq.com)
 * @date 2027-01-02 23:40:00
 */
declare(strict_types=1);

namespace Candy\Extend\Async\Cancellation;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class CancellationContext
{
    /** 同步环境（无 Fiber）下的当前取消对象 */
    private static ?CancellationInterface $main = null;

    /** @var \WeakMap<\Fiber, CancellationInterface>|null 协程（Fiber）环境下的当前取消对象 */
    private static ?\WeakMap $fibers = null;

    /** 当前生效的取消对象（没有则 null） */
    public static function current(): ?CancellationInterface
    {
        $fiber = self::fiber();
        if ($fiber !== null) {
            return self::$fibers[$fiber] ?? null;
        }
        return self::$main;
    }

    /**
     * 在 $cancellation 作用域内执行 $callback（可嵌套；结束自动还原）
     *
     * @param CancellationInterface $cancellation
     * @param callable $callback
     * @return mixed
     */
    public static function scope(CancellationInterface $cancellation, callable $callback): mixed
    {
        $fiber = self::fiber();
        if ($fiber !== null) {
            if (self::$fibers === null) {
                self::$fibers = new \WeakMap();
            }
            $previous = self::$fibers[$fiber] ?? null;
            self::$fibers[$fiber] = $cancellation;
            try {
                return $callback();
            } finally {
                if ($previous === null) {
                    unset(self::$fibers[$fiber]);
                } else {
                    self::$fibers[$fiber] = $previous;
                }
            }
        }

        $previous = self::$main;
        self::$main = $cancellation;
        try {
            return $callback();
        } finally {
            self::$main = $previous;
        }
    }

    /** 清除当前上下文的取消对象 */
    public static function clear(): void
    {
        $fiber = self::fiber();
        if ($fiber !== null) {
            if (self::$fibers !== null) {
                unset(self::$fibers[$fiber]);
            }
            return;
        }
        self::$main = null;
    }

    private static function fiber(): ?\Fiber
    {
        if (!class_exists('\Fiber')) {
            return null;
        }
        $fiber = \Fiber::getCurrent();
        return $fiber instanceof \Fiber ? $fiber : null;
    }
}
