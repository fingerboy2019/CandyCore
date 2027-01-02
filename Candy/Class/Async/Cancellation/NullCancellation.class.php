<?php
/**
 * 永不取消（可选参数的默认值，省去 if ($cancellation) 判断）
 *
 * @package Candy\Extend\Async\Cancellation
 * @author 刘森 (fingerboy@qq.com)
 * @date 2027-01-02 21:40:00
 */
declare(strict_types=1);

namespace Candy\Extend\Async\Cancellation;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class NullCancellation extends AbstractCancellation
{
    public function subscribe(callable $callback): string
    {
        return '';
    }

    public function throwIfRequested(): void
    {
        // 永不取消
    }
}
