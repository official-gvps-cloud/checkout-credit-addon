<?php

namespace Modules\Addons\CheckoutCredit;

use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Models\Client;
use App\Models\Order;
use App\Services\OrderService;

final class CheckoutOrders extends OrderService
{
    public function processOrder(Client $client, array $items, string $paymentMethod, ?string $promoCode = null): Order
    {
        $original = $this->invoiceService;
        if (! $original instanceof CheckoutInvoices) {
            throw new \LogicException('Missing Checkout Credit invoice binding.');
        }

        // Scope the deferred amount even if the caller reuses this service
        // or an OrderPlaced listener starts another checkout.
        $this->invoiceService = $invoices = clone $original;
        try {
            $order = parent::processOrder($client, $items, $paymentMethod, $promoCode);
        } finally {
            $this->invoiceService = $original;
        }

        if ($order->status !== OrderStatus::Pending->value) {
            return $order;
        }

        $invoice = $order->invoice()->first();
        if ($invoice && $invoice->status === InvoiceStatus::Unpaid->value && $invoice->client_id == $client->id) {
            $invoices->settle($invoice);
            $order->refresh();
        }

        return $order;
    }
}
