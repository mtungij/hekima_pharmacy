<?php

namespace App\Observers;

use App\Models\GoodsReceivingNote;
use App\Models\Purchase;
use App\Services\WhatsAppPurchaseNotificationService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Throwable;

class PurchaseGoodsWhatsAppObserver implements ShouldHandleEventsAfterCommit
{
    public function created(object $model): void
    {
        if ($model instanceof Purchase) {
            $this->notify(fn () => app(WhatsAppPurchaseNotificationService::class)->queuePurchase($model));
        }

        if ($model instanceof GoodsReceivingNote && $model->status === 'posted') {
            $this->notify(fn () => app(WhatsAppPurchaseNotificationService::class)->queueReceipt($model));
        }
    }

    public function updated(object $model): void
    {
        if ($model instanceof GoodsReceivingNote && $model->wasChanged('status') && $model->status === 'posted') {
            $this->notify(fn () => app(WhatsAppPurchaseNotificationService::class)->queueReceipt($model));
        }
    }

    /** The record is already committed here, so a notification failure is logged instead of failing the request. */
    private function notify(callable $send): void
    {
        try {
            $send();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
