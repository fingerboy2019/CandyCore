<?php
/**
 * 手动取消：调用方持有它并调用 cancel()，把 getCancellation() 交给被调方
 *
 * 注意：本实现 getCancellation() 返回自身，调用方应只把 CancellationInterface 传出去。
 *
 * @package Candy\Extend\Async\Cancellation
 * @author 刘森 (fingerboy@qq.com)
 * @date 2027-01-02 21:40:00
 */
declare(strict_types=1);

namespace Candy\Extend\Async\Cancellation;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class DeferredCancellation extends AbstractCancellation
{
    /** 触发取消（幂等） */
    public function cancel(): void
    {
        $this->notify();
    }

    /** 给被调方使用的取消对象（只读语义，建议只按接口传递） */
    public function getCancellation(): CancellationInterface
    {
        return $this;
    }
}
