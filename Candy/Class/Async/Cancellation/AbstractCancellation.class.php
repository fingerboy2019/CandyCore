<?php
/**
 * 取消实现基类：维护「是否已取消 + 取消回调表」
 *
 * @package Candy\Extend\Async\Cancellation
 * @author 刘森 (fingerboy@qq.com)
 * @date 2027-01-02 21:40:00
 */
declare(strict_types=1);

namespace Candy\Extend\Async\Cancellation;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

abstract class AbstractCancellation implements CancellationInterface
{
    protected bool $requested = false;

    /** @var array<string,callable> */
    protected array $callbacks = [];

    protected int $sequence = 0;

    public function isRequested(): bool
    {
        return $this->requested;
    }

    public function throwIfRequested(): void
    {
        if ($this->isRequested()) {
            throw new CancelledException();
        }
    }

    public function subscribe(callable $callback): string
    {
        if ($this->isRequested()) {
            $callback();
            return '';
        }
        $id = 'c' . (++$this->sequence);
        $this->callbacks[$id] = $callback;
        return $id;
    }

    public function unsubscribe(string $id): void
    {
        unset($this->callbacks[$id]);
    }

    /**
     * 标记取消并触发全部回调（幂等）
     *
     * @return void
     */
    protected function notify(): void
    {
        if ($this->requested) {
            return;
        }
        $this->requested = true;
        $callbacks = $this->callbacks;
        $this->callbacks = [];
        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (\Throwable $e) {
                // 回调异常不阻断其它回调与主流程
            }
        }
    }
}
