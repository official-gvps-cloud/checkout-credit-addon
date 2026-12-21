<?php

namespace Modules\Addons\CheckoutCredit;

use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Models\Client;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Support\Facades\Log;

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

        $orderId = $order->id;

        if (! $invoices->hasDeferredCredit()) {
            return $order;
        }

        if ($order->status !== OrderStatus::Pending->value) {
            Log::info('Checkout Credit: settlement skipped, order not pending', [
                'order_id' => $orderId,
                'status' => $order->status,
                'client_id' => $client->id,
            ]);

            return $order;
        }

        $invoice = $order->invoice()->first();
        if (! $invoice) {
            Log::warning('Checkout Credit: settlement skipped, invoice missing', [
                'order_id' => $orderId,
                'client_id' => $client->id,
            ]);

            return $order;
        }

        if ($invoice->status !== InvoiceStatus::Unpaid->value) {
            Log::info('Checkout Credit: settlement skipped, invoice not unpaid', [
                'order_id' => $orderId,
                'invoice_id' => $invoice->id,
                'status' => $invoice->status,
                'client_id' => $client->id,
            ]);

            return $order;
        }

        if ((int) $invoice->client_id !== (int) $client->id) {
            Log::warning('Checkout Credit: settlement skipped, invoice belongs to another client', [
                'order_id' => $orderId,
                'invoice_id' => $invoice->id,
                'invoice_client_id' => $invoice->client_id,
                'client_id' => $client->id,
            ]);

            return $order;
        }

        // A committed payment failure must never be swallowed.
        try {
            $invoices->settle($invoice);
        } catch (\Throwable $e) {
            Log::error('Checkout Credit: settlement failed', [
                'order_id' => $orderId,
                'invoice_id' => $invoice->id,
                'status' => $invoice->status,
                'client_id' => $client->id,
                'exception' => $e::class,
            ]);

            throw $e;
        }

        $order->refresh();

        return $order;
    }
}
