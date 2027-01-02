<?php
/**
 * 取消契约（异步原语）
 *
 * 任何可取消的操作接受一个 CancellationInterface：调用方随时取消，
 * 被调方用 throwIfRequested() 中断或 subscribe() 注册清理逻辑。
 *
 * @package Candy\Extend\Async\Cancellation
 * @author 刘森 (fingerboy@qq.com)
 * @date 2027-01-02 21:40:00
 */
declare(strict_types=1);

namespace Candy\Extend\Async\Cancellation;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

interface CancellationInterface
{
    /** 是否已被取消 */
    public function isRequested(): bool;

    /** 已取消则抛 CancelledException */
    public function throwIfRequested(): void;

    /**
     * 注册取消回调；已取消时立即执行
     *
     * @param callable $callback 取消时调用（无参）
     * @return string 订阅 id（unsubscribe 用）
     */
    public function subscribe(callable $callback): string;

    /** 取消订阅 */
    public function unsubscribe(string $id): void;
}
