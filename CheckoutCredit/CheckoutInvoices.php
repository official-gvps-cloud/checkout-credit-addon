<?php

namespace Modules\Addons\CheckoutCredit;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Services\InvoiceService;
use Illuminate\Support\Facades\Log;

/** Private to a single processOrder call. Core still decides which invoices qualify. */
final class CheckoutInvoices extends InvoiceService
{
    private array $deferred = [];

    public function applyCredit(Invoice $invoice, float $amount): Invoice
    {
        $this->deferred[$invoice->getKey()] = $amount;

        return $invoice;
    }

    public function hasDeferredCredit(): bool
    {
        return $this->deferred !== [];
    }

    public function settle(Invoice $invoice): void
    {
        // Consume the deferred entry before calling parent: a repeated settle()
        // for the same invoice finds nothing and is a no-op, so a committed
        // credit is never applied twice.
        $key = $invoice->getKey();
        $amount = $this->deferred[$key] ?? 0;
        unset($this->deferred[$key]);

        if ($amount <= 0) {
            return;
        }

        // Defensive: the invoice may have been settled in the meantime.
        if ($invoice->status !== InvoiceStatus::Unpaid->value) {
            Log::info('Checkout Credit: settlement skipped, invoice not unpaid', [
                'invoice_id' => $key,
                'status' => $invoice->status,
                'amount' => $amount,
            ]);

            return;
        }

        // Core locks both rows, caps the debit and dispatches InvoicePaid.
        parent::applyCredit($invoice, $amount);
    }
}
