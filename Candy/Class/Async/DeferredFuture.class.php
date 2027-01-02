<?php
/**
 * DeferredFuture：手动完成一个 Future（把回调式 API 包成 Future）
 *
 * @package Candy\Extend\Async
 * @author 刘森 (fingerboy@qq.com)
 * @date 2027-01-02 21:40:00
 */
declare(strict_types=1);

namespace Candy\Extend\Async;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class DeferredFuture
{
    private Future $future;

    public function __construct()
    {
        $this->future = new Future();
    }

    public function getFuture(): Future
    {
        return $this->future;
    }

    public function complete(mixed $value = null): void
    {
        $this->future->resolve($value);
    }

    public function error(\Throwable $throwable): void
    {
        $this->future->reject($throwable);
    }

    public function isComplete(): bool
    {
        return $this->future->isComplete();
    }
}
