<?php
/**
 * 操作被取消异常
 *
 * @package Candy\Extend\Async\Cancellation
 * @author 刘森 (fingerboy@qq.com)
 * @date 2027-01-02 21:40:00
 */
declare(strict_types=1);

namespace Candy\Extend\Async\Cancellation;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

class CancelledException extends \RuntimeException
{
    public function __construct(string $message = '操作已取消', int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
