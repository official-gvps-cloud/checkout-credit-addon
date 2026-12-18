<?php

namespace Modules\Addons\CheckoutCredit;

use App\Models\Invoice;
use App\Services\InvoiceService;

/** Private to a single processOrder call. Core still decides which invoices qualify. */
final class CheckoutInvoices extends InvoiceService
{
    private array $deferred = [];

    public function applyCredit(Invoice $invoice, float $amount): Invoice
    {
        $this->deferred[$invoice->getKey()] = $amount;
        return $invoice;
    }

    public function settle(Invoice $invoice): void
    {
        $amount = $this->deferred[$invoice->getKey()] ?? 0;
        if ($amount > 0) {
            // Core locks both rows, caps the debit and dispatches InvoicePaid.
            parent::applyCredit($invoice, $amount);
        }
    }
}
