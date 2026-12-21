<?php

namespace Modules\Addons\CheckoutCredit;

use App\Contracts\AddonModuleInterface;
use App\Services\OrderService;
use Illuminate\Http\Request;

class CheckoutCreditModule implements AddonModuleInterface
{
    public function getName(): string { return 'checkout_credit'; }
    public function getDisplayName(): string { return 'Checkout Credit'; }
    public function getVersion(): string { return '1.0.1'; }
    public function getAuthor(): string { return 'GVPS'; }
    public function getDescription(): string
    {
        return 'Apply account credit after new orders are linked to their invoices and screened.';
    }

    public function activate(): array
    {
        return ['success' => true, 'message' => 'Checkout Credit activated. Restart long-running workers.'];
    }

    public function deactivate(): array
    {
        return ['success' => true, 'message' => 'Checkout Credit disabled. Restart long-running workers.'];
    }

    public function upgrade(string $fromVersion): array { return ['success' => true]; }
    public function sidebar(): array { return []; }
    public function config(): array { return []; }

    public function output(Request $request): string
    {
        return app(OrderService::class) instanceof CheckoutOrders
            ? '<p>Checkout Credit is handling new orders. Existing invoices and orders are unchanged.</p>'
            : '<p>Checkout Credit is not handling orders. Check activation and other OrderService bindings.</p>';
    }
}
