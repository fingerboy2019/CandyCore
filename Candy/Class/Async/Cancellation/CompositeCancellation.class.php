<?php
/**
 * 组合取消：任一子取消被触发，整体即取消
 *
 * @package Candy\Extend\Async\Cancellation
 * @author 刘森 (fingerboy@qq.com)
 * @date 2027-01-02 21:40:00
 */
declare(strict_types=1);

namespace Candy\Extend\Async\Cancellation;

defined('CANDY') OR die('You Are A Bad Guy. o_O???');

final class CompositeCancellation extends AbstractCancellation
{
    /** @var CancellationInterface[] */
    private array $children = [];

    public function __construct(CancellationInterface ...$cancellations)
    {
        $this->children = $cancellations;
        foreach ($cancellations as $child) {
            if ($child->isRequested()) {
                $this->notify();
                break;
            }
            $child->subscribe(function (): void {
                $this->notify();
            });
        }
    }

    public function isRequested(): bool
    {
        if ($this->requested) {
            return true;
        }
        foreach ($this->children as $child) {
            if ($child->isRequested()) {
                $this->notify();
                break;
            }
        }
        return $this->requested;
    }
}
