<?php
/**
 * 信号取消（仅 CLI / 常驻进程；需要 pcntl 扩展）
 *
 * 例：new SignalCancellation(SIGTERM) —— 收到信号即取消。
 * 注意：会通过 pcntl_signal 覆盖这些信号的现有处理器（Workerman 等自行管理信号时慎用）。
 *
 * @package Candy\Extend\Async\Cancellation
 * @author 刘森 (fingerboy@qq.com)
 * @date 2027-01-02 21:40:00
 */
declare(strict_types=1);

namespace Candy\Extend\Async\Cancellation;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class SignalCancellation extends AbstractCancellation
{
    /** @param int|int[] $signals 信号编号 */
    public function __construct(int|array $signals)
    {
        if (!function_exists('pcntl_signal')) {
            throw new \RuntimeException('SignalCancellation 需要 pcntl 扩展');
        }
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
        }
        foreach ((array) $signals as $signal) {
            if (!is_int($signal)) {
                throw new \InvalidArgumentException('SignalCancellation 信号编号必须是整数');
            }
            pcntl_signal($signal, function (): void {
                $this->notify();
            });
        }
    }
}
