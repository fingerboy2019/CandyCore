<?php
/**
 * 超时自动取消
 *
 * 有事件循环（Swoole 协程 / Workerman）时注册一次性定时器；
 * 无事件循环（FPM / 普通 CLI）时退化为「检查时按时间判断」。
 *
 * @package Candy\Extend\Async\Cancellation
 * @author 刘森 (fingerboy@qq.com)
 * @date 2027-01-02 21:40:00
 */
declare(strict_types=1);

namespace Candy\Extend\Async\Cancellation;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class TimeoutCancellation extends AbstractCancellation
{
    private float $deadline;

    public function __construct(float $timeout)
    {
        if (!is_finite($timeout)) {
            throw new \InvalidArgumentException('TimeoutCancellation 超时必须是有限秒数');
        }
        $this->deadline = microtime(true) + $timeout;
        if ($timeout <= 0) {
            $this->notify();
            return;
        }
        $this->schedule($timeout);
    }

    public function isRequested(): bool
    {
        if ($this->requested) {
            return true;
        }
        if (microtime(true) >= $this->deadline) {
            $this->notify();
        }
        return $this->requested;
    }

    /** 按当前运行时登记一次性定时器（失败则退化为时间判断） */
    private function schedule(float $timeout): void
    {
        // Swoole（协程内或 Swoole 事件循环）
        if (extension_loaded('swoole') && class_exists('\Swoole\Timer')) {
            try {
                \Swoole\Timer::after((int) max(1, ceil($timeout * 1000)), function (): void {
                    $this->notify();
                });
                return;
            } catch (\Throwable $e) {
                // 无事件循环 → 退化
            }
        }
        // Fiber（Workerman coroutine=true，Revolt 即事件循环）
        if (class_exists('\Revolt\EventLoop')
            && class_exists('\Fiber') && \Fiber::getCurrent() !== null
            && class_exists('\Workerman\Worker')
            && (\Workerman\Worker::$eventLoopClass ?? null) === \Workerman\Events\Fiber::class) {
            try {
                \Revolt\EventLoop::delay($timeout, function (): void {
                    $this->notify();
                });
                return;
            } catch (\Throwable $e) {
                // 退化
            }
        }
        // Workerman 其他事件循环（event/select，已启动时 Timer::add 可用）
        if (class_exists('\Workerman\Timer')) {
            try {
                \Workerman\Timer::add($timeout, function (): void {
                    $this->notify();
                }, [], false);
            } catch (\Throwable $e) {
                // 无事件循环 → 退化
            }
        }
    }
}
