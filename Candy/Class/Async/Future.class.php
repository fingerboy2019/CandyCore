<?php
/**
 * Future：异步结果的占位（pending / completed / errored）
 *
 * 设计吸收自 Amp：
 *  - await() 挂起等待（协程内）；协程外/FPM 只在已完成时可用
 *  - map() / catch() / finally() 链式
 *  - 组合器 awaitAll / awaitFirst / awaitAny / awaitAnyN
 *
 * @package Candy\Extend\Async
 * @author 刘森 (fingerboy@qq.com)
 * @date 2027-01-02 21:40:00
 */
declare(strict_types=1);

namespace Candy\Extend\Async;

use Candy\Extend\Async\Cancellation\CancellationInterface;
use Candy\Extend\Async\Cancellation\CancelledException;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class Future
{
    private const PENDING = 0;
    private const COMPLETED = 1;
    private const ERRORED = 2;

    private int $state = self::PENDING;
    private mixed $value = null;
    private ?\Throwable $error = null;

    /** @var array<int,callable(bool,mixed)> */
    private array $listeners = [];

    public function __construct()
    {
    }

    /** 已完成的 Future */
    public static function complete(mixed $value = null): self
    {
        $future = new self();
        $future->resolve($value);
        return $future;
    }

    /** 已失败的 Future */
    public static function error(\Throwable $throwable): self
    {
        $future = new self();
        $future->reject($throwable);
        return $future;
    }

    public function isComplete(): bool
    {
        return $this->state !== self::PENDING;
    }

    public function isPending(): bool
    {
        return $this->state === self::PENDING;
    }

    /**
     * 完成（DeferredFuture 用；重复完成抛 Error）
     *
     * @param mixed $value
     * @return void
     */
    public function resolve(mixed $value = null): void
    {
        if ($this->state !== self::PENDING) {
            throw new \Error('Future 已完成，不能重复完成');
        }
        $this->state = self::COMPLETED;
        $this->value = $value;
        $this->fire(true, $value);
    }

    /** 失败（DeferredFuture 用；重复完成抛 Error） */
    public function reject(\Throwable $throwable): void
    {
        if ($this->state !== self::PENDING) {
            throw new \Error('Future 已完成，不能重复完成');
        }
        $this->state = self::ERRORED;
        $this->error = $throwable;
        $this->fire(false, $throwable);
    }

    /** 触发全部完成回调（只触发一次） */
    private function fire(bool $ok, mixed $v): void
    {
        $listeners = $this->listeners;
        $this->listeners = [];
        foreach ($listeners as $listener) {
            try {
                $listener($ok, $v);
            } catch (\Throwable $e) {
                // 监听方异常不影响其它监听
            }
        }
    }

    /** 注册完成回调（已完成则立即调用） */
    public function onComplete(callable $listener): void
    {
        if ($this->state === self::COMPLETED) {
            $listener(true, $this->value);
            return;
        }
        if ($this->state === self::ERRORED) {
            $listener(false, $this->error);
            return;
        }
        $this->listeners[] = $listener;
    }

    /**
     * 等待结果：成功返回结果，失败抛原异常，取消抛 CancelledException
     *
     * @param CancellationInterface|null $cancellation
     * @return mixed
     */
    public function await(?CancellationInterface $cancellation = null): mixed
    {
        if ($this->state === self::COMPLETED) {
            return $this->value;
        }
        if ($this->state === self::ERRORED) {
            throw $this->error;
        }
        $cancellation?->throwIfRequested();

        $mode = Runtime::mode();
        if ($mode === Runtime::MODE_SYNC) {
            throw new \RuntimeException('当前为同步环境（FPM/非协程），不能等待未完成的 Future');
        }

        $done = false;
        $result = Runtime::wait(function (callable $resume) use (&$done, $cancellation): void {
            $once = static function (array $outcome) use (&$done, $resume): void {
                if ($done) {
                    return;
                }
                $done = true;
                $resume($outcome);
            };
            $this->onComplete(static function (bool $ok, mixed $value) use ($once): void {
                $once([$ok, $value, false]);
            });
            if ($cancellation !== null) {
                $cancellation->subscribe(static function () use ($once): void {
                    $once([false, new CancelledException(), true]);
                });
            }
        });

        [$ok, $value, $cancelled] = $result;
        if ($cancelled) {
            throw $value;
        }
        if (!$ok) {
            throw $value;
        }
        // 醒来时如果取消条件已满足（如无事件循环时的懒超时），也按取消处理
        $cancellation?->throwIfRequested();
        return $value;
    }

    /** 成功时映射结果；原 Future 失败则透传失败 */
    public function map(\Closure $map): self
    {
        $next = new self();
        $this->onComplete(static function (bool $ok, mixed $value) use ($map, $next): void {
            if (!$ok) {
                $next->reject($value);
                return;
            }
            try {
                $next->resolve($map($value));
            } catch (\Throwable $e) {
                $next->reject($e);
            }
        });
        return $next;
    }

    /** 失败时处理；成功则透传 */
    public function catch(\Closure $catch): self
    {
        $next = new self();
        $this->onComplete(static function (bool $ok, mixed $value) use ($catch, $next): void {
            if ($ok) {
                $next->resolve($value);
                return;
            }
            try {
                $next->resolve($catch($value));
            } catch (\Throwable $e) {
                $next->reject($e);
            }
        });
        return $next;
    }

    /** 无论成败都执行；不影响结果（除非 $finally 抛异常） */
    public function finally(\Closure $finally): self
    {
        $next = new self();
        $this->onComplete(static function (bool $ok, mixed $value) use ($finally, $next): void {
            try {
                $finally();
            } catch (\Throwable $e) {
                $next->reject($e);
                return;
            }
            if ($ok) {
                $next->resolve($value);
            } else {
                $next->reject($value);
            }
        });
        return $next;
    }

    // ------------------------------------------------------------------
    // 组合器
    // ------------------------------------------------------------------

    /**
     * 等待全部：返回 [errors, values]（按键保留，容忍失败）
     *
     * @param iterable<array-key,self> $futures
     * @return array{0: array<array-key,\Throwable>, 1: array<array-key,mixed>}
     */
    public static function awaitAll(iterable $futures, ?CancellationInterface $cancellation = null): array
    {
        $futures = self::normalize($futures);
        $errors = [];
        $values = [];
        if ($futures === []) {
            return [$errors, $values];
        }
        $aggregate = new self();
        $remaining = count($futures);
        $settled = false;
        foreach ($futures as $key => $future) {
            $future->onComplete(static function (bool $ok, mixed $value) use (&$errors, &$values, &$remaining, &$settled, $key, $aggregate): void {
                if ($settled) {
                    return;
                }
                if ($ok) {
                    $values[$key] = $value;
                } else {
                    $errors[$key] = $value;
                }
                if (--$remaining === 0) {
                    $settled = true;
                    $aggregate->resolve([$errors, $values]);
                }
            });
        }
        return $aggregate->await($cancellation);
    }

    /** 第一个完成（成败都算） */
    public static function awaitFirst(iterable $futures, ?CancellationInterface $cancellation = null): mixed
    {
        $futures = self::normalize($futures);
        if ($futures === []) {
            throw new \InvalidArgumentException('awaitFirst 至少需要一个 Future');
        }
        $aggregate = new self();
        $settled = false;
        foreach ($futures as $future) {
            $future->onComplete(static function (bool $ok, mixed $value) use ($aggregate, &$settled): void {
                if ($settled) {
                    return;
                }
                $settled = true;
                $aggregate->resolve([$ok, $value]);
            });
        }
        [$ok, $value] = $aggregate->await($cancellation);
        if (!$ok) {
            throw $value;
        }
        return $value;
    }

    /** 第一个成功（全部失败则抛最后一个失败） */
    public static function awaitAny(iterable $futures, ?CancellationInterface $cancellation = null): mixed
    {
        $futures = self::normalize($futures);
        if ($futures === []) {
            throw new \InvalidArgumentException('awaitAny 至少需要一个 Future');
        }
        $aggregate = new self();
        $settled = false;
        $remaining = count($futures);
        foreach ($futures as $future) {
            $future->onComplete(static function (bool $ok, mixed $value) use ($aggregate, &$settled, &$remaining): void {
                if ($settled) {
                    return;
                }
                if ($ok) {
                    $settled = true;
                    $aggregate->resolve($value);
                    return;
                }
                if (--$remaining === 0) {
                    $settled = true;
                    $aggregate->reject($value);
                }
            });
        }
        return $aggregate->await($cancellation);
    }

    /**
     * 任意 N 个成功即返回（返回成功结果的数组，按键保留）
     *
     * @param int $count 需要的成功数
     * @return array<array-key,mixed>
     */
    public static function awaitAnyN(int $count, iterable $futures, ?CancellationInterface $cancellation = null): array
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('awaitAnyN 的 count 必须 >= 1');
        }
        $futures = self::normalize($futures);
        $total = count($futures);
        if ($total < $count) {
            throw new \InvalidArgumentException('awaitAnyN 的 count 大于 Future 总数');
        }
        $aggregate = new self();
        $results = [];
        $success = 0;
        $failure = 0;
        $settled = false;
        foreach ($futures as $key => $future) {
            $future->onComplete(static function (bool $ok, mixed $value) use (&$results, &$success, &$failure, &$settled, $key, $aggregate, $count, $total): void {
                if ($settled) {
                    return;
                }
                if ($ok) {
                    $results[$key] = $value;
                    $success++;
                    if ($success >= $count) {
                        $settled = true;
                        $aggregate->resolve($results);
                    }
                    return;
                }
                $failure++;
                if ($total - $failure < $count) {
                    $settled = true;
                    $aggregate->reject($value);
                }
            });
        }
        return $aggregate->await($cancellation);
    }

    /**
     * @param iterable<array-key,mixed> $futures
     * @return array<array-key,self>
     */
    private static function normalize(iterable $futures): array
    {
        $list = is_array($futures) ? $futures : iterator_to_array($futures);
        foreach ($list as $key => $future) {
            if (!$future instanceof self) {
                throw new \InvalidArgumentException('Future 组合器的元素必须是 Future，第 ' . var_export($key, true) . ' 个不是');
            }
        }
        return $list;
    }
}
