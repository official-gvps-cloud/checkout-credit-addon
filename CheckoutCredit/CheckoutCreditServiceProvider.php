<?php

namespace Modules\Addons\CheckoutCredit;

use App\Services\InvoiceService;
use App\Services\OrderService;
use Illuminate\Support\ServiceProvider;

class CheckoutCreditServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->app->bound(OrderService::class) || $this->app->bound(InvoiceService::class)) {
            logger()->warning('Checkout Credit skipped: another provider already binds OrderService or InvoiceService.');
            return;
        }

        $this->app->bind(OrderService::class, CheckoutOrders::class);
        $this->app->when(CheckoutOrders::class)
            ->needs(InvoiceService::class)
            ->give(CheckoutInvoices::class);
    }
}
