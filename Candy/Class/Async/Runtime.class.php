<?php
/**
 * 异步运行时适配：识别当前执行环境（Swoole 协程 / Workerman Fiber / 同步）
 *
 * 提供统一的「挂起等待」原语 wait()，供 Future::await() 使用。
 *  - swoole：Swoole\Coroutine\Channel 挂起 / 唤醒
 *  - fiber ：Revolt\EventLoop\Suspension（Workerman coroutine=true 模式下 Revolt 即事件循环）
 *  - sync  ：FPM / 无协程 —— 不能等待未完成的 Future（async() 会同步执行完）
 *
 * @package Candy\Extend\Async
 * @author 刘森 (fingerboy@qq.com)
 * @date 2027-01-02 21:40:00
 */
declare(strict_types=1);

namespace Candy\Extend\Async;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class Runtime
{
    public const MODE_SYNC = 'sync';
    public const MODE_SWOOLE = 'swoole';
    public const MODE_FIBER = 'fiber';

    /** 当前执行环境：swoole | fiber | sync */
    public static function mode(): string
    {
        if (self::isSwooleCoroutine()) {
            return self::MODE_SWOOLE;
        }
        if (self::isFiberLoop()) {
            return self::MODE_FIBER;
        }
        return self::MODE_SYNC;
    }

    /** 是否在协程环境（swoole/fiber） */
    public static function inCoroutine(): bool
    {
        return self::mode() !== self::MODE_SYNC;
    }

    /**
     * 挂起当前协程，直到 $subscribe 调用 $resume($result)
     *
     * @param callable $subscribe 形如 function (callable $resume): void —— 负责在就绪时调用 $resume($result)
     * @return mixed $resume 传入的结果
     */
    public static function wait(callable $subscribe): mixed
    {
        $mode = self::mode();
        if ($mode === self::MODE_SWOOLE) {
            $channel = new \Swoole\Coroutine\Channel(1);
            $subscribe(function (mixed $result) use ($channel): void {
                $channel->push($result);
            });
            return $channel->pop();
        }
        if ($mode === self::MODE_FIBER) {
            $suspension = \Revolt\EventLoop::getSuspension();
            $subscribe(function (mixed $result) use ($suspension): void {
                $suspension->resume($result);
            });
            return $suspension->suspend();
        }
        throw new \RuntimeException('当前为同步环境（FPM/非协程），不支持挂起等待');
    }

    private static function isSwooleCoroutine(): bool
    {
        return extension_loaded('swoole')
            && class_exists('\Swoole\Coroutine')
            && \Swoole\Coroutine::getCid() > 0;
    }

    private static function isFiberLoop(): bool
    {
        if (!class_exists('\Fiber') || \Fiber::getCurrent() === null) {
            return false;
        }
        if (!class_exists('\Revolt\EventLoop')) {
            return false;
        }
        if (class_exists('\Workerman\Worker')) {
            // 仅 Workerman 的 Fiber（Revolt）事件循环才可挂起；默认 Select 事件循环不行
            return (\Workerman\Worker::$eventLoopClass ?? null) === \Workerman\Events\Fiber::class;
        }
        return true;
    }
}
