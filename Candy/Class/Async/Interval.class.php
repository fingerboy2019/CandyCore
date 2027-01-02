<?php
/**
 * Interval：可启停 / 销毁即停的定时器对象（吸收 Amp 设计）
 *
 * 与全局 Timer::add 相比：定时器的生命周期绑在对象上 ——
 * 对象销毁会自动取消定时器，不会在事件循环里留下泄漏。
 *
 * 运行环境：
 *  - Swoole 协程：Swoole\Timer::tick
 *  - Workerman Fiber（coroutine=true）：Revolt\EventLoop::repeat
 *  - Workerman 其他事件循环：Workerman\Timer::add（持久）
 *
 * @package Candy\Extend\Async
 * @author 刘森 (fingerboy@qq.com)
 * @date 2027-01-02 21:50:00
 */
declare(strict_types=1);

namespace Candy\Extend\Async;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class Interval
{
    private float $interval;

    private \Closure $callback;

    private bool $enabled = false;

    private int|string|null $timerId = null;

    /** swoole | revolt | workerman */
    private string $driver = '';

    /**
     * @param float $interval 间隔（秒，> 0）
     * @param callable $callback 每次触发（无参）
     */
    public function __construct(float $interval, callable $callback)
    {
        if (!is_finite($interval) || $interval <= 0) {
            throw new \InvalidArgumentException('Interval 间隔必须是大于 0 的有限秒数');
        }
        $this->interval = $interval;
        $this->callback = \Closure::fromCallable($callback);
        $this->enable();
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /** 启用定时器（已启用则无事发生） */
    public function enable(): void
    {
        if ($this->enabled) {
            return;
        }
        // 用弱引用回指 Interval：定时器回调不能强引用 $this，
        // 否则「循环的定时器 → tick → Interval」形成强引用，对象销毁不了、
        // __destruct 永远不执行、定时器永远停不下来。
        $weak = \WeakReference::create($this);
        $tick = static function () use ($weak): void {
            $self = $weak->get();
            if ($self === null) {
                return;
            }
            try {
                ($self->callback)();
            } catch (\Throwable $e) {
                // 回调异常：先停掉自己的定时器，再把异常交还事件循环
                $self->disable();
                throw $e;
            }
        };

        $mode = Runtime::mode();
        if ($mode === Runtime::MODE_SWOOLE) {
            $id = \Swoole\Timer::tick((int) max(1, (int) round($this->interval * 1000)), $tick);
            $this->driver = 'swoole';
            $this->timerId = $id;
        } elseif ($mode === Runtime::MODE_FIBER) {
            $id = \Revolt\EventLoop::repeat($this->interval, $tick);
            $this->driver = 'revolt';
            $this->timerId = $id;
        } else {
            if (!class_exists('\Workerman\Timer')) {
                throw new \RuntimeException('Interval 需要事件循环（Swoole 协程 / Workerman / Revolt），当前环境不可用');
            }
            try {
                $id = \Workerman\Timer::add($this->interval, $tick, [], true);
            } catch (\Throwable $e) {
                throw new \RuntimeException('Interval 需要事件循环（Swoole 协程 / Workerman / Revolt），当前环境不可用');
            }
            $this->driver = 'workerman';
            $this->timerId = $id;
        }
        $this->enabled = true;
    }

    /** 停用定时器（幂等） */
    public function disable(): void
    {
        if (!$this->enabled) {
            return;
        }
        $this->enabled = false;
        $id = $this->timerId;
        $this->timerId = null;
        try {
            if ($this->driver === 'swoole') {
                \Swoole\Timer::clear((int) $id);
            } elseif ($this->driver === 'revolt') {
                \Revolt\EventLoop::cancel((string) $id);
            } elseif ($this->driver === 'workerman') {
                \Workerman\Timer::del((int) $id);
            }
        } catch (\Throwable $e) {
            // 忽略取消失败（事件循环可能已退出）
        }
    }

    /** 对象销毁即自动停 */
    public function __destruct()
    {
        $this->disable();
    }
}
