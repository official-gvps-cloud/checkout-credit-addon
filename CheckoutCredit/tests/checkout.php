<?php

// CLI integration test for the Checkout Credit addon against a disposable
// MariaDB (checkout_<10 lowercase hex>). Cases:
//   full, partial, ordinary, manual, failure, fraud - the checkout paths.
//   no-deferred      - a fraud hold without credit is not a settlement decision.
//   duplicate        - settling the same invoice twice applies the credit once.
//   skipped-status   - settling an already-paid invoice is a logged no-op.
//   listener-exception - a throwing InvoicePaid listener leaves the invoice
//                         paid, surfaces the exception and logs the failure.
// --stock runs the six checkout cases against stock core services and expects
// stock's own early-payment behaviour; the four extended cases need the addon
// binding and are skipped in that mode.

use App\Events\InvoicePaid;
use App\Listeners\AutoAcceptOrderListener;
use App\Listeners\RenewOnPaymentListener;
use App\Models\Client;
use App\Models\Order;
use App\Models\Service;
use App\Services\{FraudDetectionService,InvoiceService,NotificationService,OrderService,ProvisioningService};
use Illuminate\Support\Facades\{Artisan,DB,Event,Http,Mail};
use Modules\Addons\CheckoutCredit\CheckoutInvoices;
use Modules\Addons\CheckoutCredit\CheckoutOrders;

if (PHP_SAPI !== 'cli') {
    exit;
}

$database = $_ENV['DB_DATABASE'] ?? getenv('DB_DATABASE');
if (!preg_match('/^checkout_[a-f0-9]{10}$/D', (string) $database) || is_file('bootstrap/cache/config.php')) {
    throw new RuntimeException('Use a disposable checkout database and uncached configuration.');
}
foreach (['QUEUE_CONNECTION'=>'database','CACHE_STORE'=>'array','MAIL_MAILER'=>'array',
    'SESSION_DRIVER'=>'array','LOG_CHANNEL'=>'stderr'] as $key=>$value) {
    $_SERVER[$key] = $_ENV[$key] = $value;
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function checkCheckout(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$stock = in_array('--stock', $argv, true);
$connection = DB::selectOne('select database() as db, substring_index(current_user(), "@", 1) as account');
checkCheckout($connection->db === $database && $connection->account === $database, 'Unsafe database');
foreach (['orders','jobs','servers','failed_jobs'] as $table) {
    checkCheckout(!DB::table($table)->exists(), "Expected empty $table");
}
checkCheckout(get_class(app(InvoiceService::class)) === InvoiceService::class, 'Global invoices changed');
checkCheckout(get_class(app(OrderService::class)) === ($stock ? OrderService::class : CheckoutOrders::class), 'Unexpected binding');
config(['logging.default'=>'null']);
Http::preventStrayRequests();
Mail::fake();
$app->instance(NotificationService::class, new class extends NotificationService {
    public function dispatch(string $eventType, array $data = []): void {}
});
$screen = new class extends FraudDetectionService {
    public bool $done = false;
    public bool $hold = false;
    public function evaluate(Order $order): array
    {
        $this->done = true;
        return ['score'=>$this->hold ? 90 : 0];
    }
};
$app->instance(FraudDetectionService::class, $screen);
$module = new class extends ProvisioningService {
    public int $calls = 0;
    public bool $fail = false;
    public function __construct() {}
    public function createAccount(Service $service, bool $queueOnFail = true): array
    {
        ++$this->calls;
        if ($this->fail) {
            return ['success'=>false,'message'=>'Simulated failure'];
        }
        $service->update(['status'=>'active']);
        return ['success'=>true];
    }
    public function renewAccount(Service $service, bool $queueOnFail = true): ?array
    {
        throw new LogicException('Unexpected renewal');
    }
};
$app->instance(ProvisioningService::class, $module);
Event::forget(InvoicePaid::class);
$payments = 0;
$earlyPayments = 0;
Event::listen(InvoicePaid::class, function ($event) use ($screen, &$payments, &$earlyPayments, $stock) {
    ++$payments;
    $afterScreenAndLink = $screen->done && Order::where('invoice_id',$event->invoice->id)->exists();
    if (! $afterScreenAndLink) {
        ++$earlyPayments;
    }
    checkCheckout($stock || $afterScreenAndLink, 'Paid too early');
});
Event::listen(InvoicePaid::class, [AutoAcceptOrderListener::class,'handleInvoicePaid']);
Event::listen(InvoicePaid::class, [RenewOnPaymentListener::class,'handleInvoicePaid']);
Illuminate\Support\Carbon::setTestNow('2026-12-18 10:00:00');
$orders = app(OrderService::class);
foreach (['full'=>100,'partial'=>1,'ordinary'=>0,'manual'=>100,'failure'=>100,'fraud'=>100] as $case=>$credit) {
    $module->calls = $payments = $earlyPayments = 0;
    $screen->done = false;
    $screen->hold = $case === 'fraud';
    $module->fail = $case === 'failure';
    DB::table('products')->where('id',1)->update(['auto_setup'=>$case === 'manual'?'manual':'payment']);
    DB::table('clients')->where('id',1)->update(['credit'=>$credit]);
    $order = $orders->processOrder(Client::findOrFail(1), [[
        'product_id'=>1,'type'=>'service','domain'=>"$case.example",'billing_cycle'=>'monthly','amount'=>3.99
    ]], $credit >= 3.99 ? 'credit' : 'manual');
    $invoice = $order->invoice;
    if ($screen->hold) {
        if ($stock) {
            // Stock core applies credit inside invoice creation, before the
            // fraud screen, so the held order's invoice is paid and the
            // balance spent.
            checkCheckout($order->status==='fraud' && $payments===1 && $earlyPayments===1 && !$module->calls, 'Fraud hold');
            checkCheckout(round((float)$invoice->credit,2)===3.99
                && round((float)Client::find(1)->credit,2)===96.01 && !DB::table('jobs')->exists(), 'Fraud side effects');
        } else {
            checkCheckout($order->status==='fraud' && !$payments && !$module->calls, 'Fraud hold');
            checkCheckout((float)Client::find(1)->credit===100.0 && !DB::table('jobs')->exists(), 'Fraud side effects');
        }
        echo "PASS fraud\n";
        continue;
    }
    checkCheckout(round((float)$invoice->credit,2) === min((float)$credit,3.99), "$case credit");
    if ($credit < 3.99) {
        checkCheckout(!$payments && !$module->calls && $order->status==='pending', "$case premature acceptance");
        app(InvoiceService::class)->markPaid($invoice);
    }
    $svc = Service::where('order_id',$order->id)->firstOrFail();
    checkCheckout(!$module->calls && $svc->status==='pending', "$case checkout blocked on provisioning");
    // Stock fires InvoicePaid during invoice creation, before the order link
    // and screening: the acceptance listener finds no order and the early
    // payment advances the new service's due date by a cycle.
    $slow = in_array($case, ['full','manual','failure'], true);
    $stockEarly = $stock && $credit >= 3.99;
    [$expectedStatus, $expectedJobs] = $stock
        ? ($slow ? ['pending', 0] : ['active', 1])
        : [$case === 'manual' ? 'pending' : 'active', $case === 'manual' ? 0 : 1];
    checkCheckout($order->fresh()->status===$expectedStatus, "$case acceptance before worker");
    $jobs = DB::table('jobs')->where('payload','like','%ProvisionOrderedService%')->count();
    checkCheckout($jobs===$expectedJobs, "$case queued job count");
    Artisan::call('queue:work', ['connection'=>'database','--stop-when-empty'=>true,'--sleep'=>0,'--tries'=>1]);
    checkCheckout(!DB::table('failed_jobs')->exists(), "$case worker failure");
    $svc->refresh();
    checkCheckout($invoice->fresh()->status==='paid' && $payments===1, "$case payment");
    $expectedCalls = $stock ? ($slow ? 0 : 1) : ($case === 'manual' ? 0 : 1);
    checkCheckout($module->calls===$expectedCalls, "$case provisioning calls");
    $expectedService = $stock
        ? ($slow ? 'pending' : 'active')
        : (in_array($case, ['manual','failure'], true) ? 'pending' : 'active');
    checkCheckout($svc->status===$expectedService, "$case service");
    $expectedDue = $stockEarly ? '2027-02-18' : '2027-01-18';
    checkCheckout($svc->next_due_date->toDateString()===$expectedDue, "$case renewal date");
    checkCheckout(round((float)Client::find(1)->credit,2)===max(0.0,round($credit-3.99,2)), "$case balance");
    if ($stock) {
        checkCheckout($earlyPayments === ($stockEarly ? 1 : 0), "$case stock early payment");
    }
    echo "PASS $case\n";
}

// Extended coverage: no deferred credit on a fraud hold, idempotent
// settlement, skipped status, listener failure. These cases exercise the
// addon's own behaviour and are skipped with --stock.
if (! in_array('--stock', $argv, true)) {
    config([
        'logging.channels.capture' => [
            'driver' => 'monolog',
            'handler' => \Monolog\Handler\TestHandler::class,
            'level' => 'debug',
        ],
        'logging.default' => 'capture',
    ]);
    $capture = app('log')->channel('capture')->getHandlers()[0];

    // no-deferred: a fraud hold without credit is not a settlement decision.
    $capture->clear();
    DB::table('clients')->where('id', 1)->update(['credit' => 0]);
    $screen->done = false;
    $screen->hold = true;
    $module->fail = false;
    $withoutDeferred = $orders->processOrder(Client::findOrFail(1), [[
        'product_id' => 1, 'type' => 'service', 'domain' => 'no-deferred.example',
        'billing_cycle' => 'monthly', 'amount' => 3.99,
    ]], 'manual');
    checkCheckout($withoutDeferred->status === 'fraud', 'no-deferred fraud hold');
    checkCheckout(
        ! $capture->hasInfoThatContains('settlement skipped')
            && ! $capture->hasWarningThatContains('settlement skipped'),
        'no deferred credit settlement skip not logged'
    );
    echo "PASS no-deferred\n";
    $capture->clear();
    $screen->hold = false;

    // duplicate: settle the same invoice twice, credit applied exactly once.
    DB::table('products')->where('id', 1)->update(['auto_setup' => 'payment']);
    DB::table('clients')->where('id', 1)->update(['credit' => 0]);
    $module->calls = $payments = 0;
    $screen->done = false;
    $screen->hold = false;
    $module->fail = false;
    $duplicate = $orders->processOrder(Client::findOrFail(1), [[
        'product_id' => 1, 'type' => 'service', 'domain' => 'duplicate.example',
        'billing_cycle' => 'monthly', 'amount' => 3.99,
    ]], 'manual');
    $invoice = $duplicate->invoice;
    checkCheckout($invoice->status === 'unpaid' && $duplicate->status === 'pending', 'duplicate prep');
    DB::table('clients')->where('id', 1)->update(['credit' => 100]);
    $settler = new CheckoutInvoices();
    $settler->applyCredit($invoice, 3.99);
    $settler->settle($invoice);
    $invoice->refresh();
    checkCheckout(round((float) $invoice->credit, 2) === 3.99, 'duplicate credit applied once');
    checkCheckout($invoice->status === 'paid', 'duplicate invoice paid');
    checkCheckout($payments === 1, 'duplicate single event');
    checkCheckout(round((float) Client::find(1)->credit, 2) === 96.01, 'duplicate balance after first settle');
    $settler->settle($invoice->fresh());
    checkCheckout($payments === 1, 'duplicate second settle no event');
    checkCheckout(round((float) Client::find(1)->credit, 2) === 96.01, 'duplicate second settle no deduction');
    echo "PASS duplicate\n";

    // skipped-status: settling an already-paid invoice is a logged no-op.
    $skipped = new CheckoutInvoices();
    $skipped->applyCredit($invoice->fresh(), 3.99);
    $skipped->settle($invoice->fresh());
    checkCheckout($payments === 1, 'skipped no event');
    checkCheckout(round((float) Client::find(1)->credit, 2) === 96.01, 'skipped no deduction');
    checkCheckout($capture->hasInfoThatContains('not unpaid'), 'skipped logged');
    echo "PASS skipped-status\n";

    // listener-exception: a throwing InvoicePaid listener surfaces after payment.
    DB::table('clients')->where('id', 1)->update(['credit' => 100]);
    $module->calls = $payments = 0;
    $screen->done = false;
    $screen->hold = false;
    $module->fail = false;
    Event::listen(InvoicePaid::class, function () {
        throw new RuntimeException('Simulated listener failure');
    });
    $threw = false;
    try {
        $orders->processOrder(Client::findOrFail(1), [[
            'product_id' => 1, 'type' => 'service', 'domain' => 'listener.example',
            'billing_cycle' => 'monthly', 'amount' => 3.99,
        ]], 'credit');
    } catch (RuntimeException $e) {
        $threw = $e->getMessage() === 'Simulated listener failure';
    }
    checkCheckout($threw, 'listener exception surfaced');
    $invoice = Order::where('client_id', 1)->orderByDesc('id')->firstOrFail()->invoice->fresh();
    checkCheckout($invoice->status === 'paid', 'listener invoice remains paid');
    checkCheckout(round((float) Client::find(1)->credit, 2) === 96.01, 'listener credit applied');
    checkCheckout($payments === 1, 'listener event once');
    $failureRecords = array_values(array_filter(
        $capture->getRecords(),
        static fn (\Monolog\LogRecord $record): bool => str_contains($record->message, 'settlement failed')
    ));
    $failureRecord = $failureRecords[array_key_last($failureRecords)] ?? null;
    checkCheckout($failureRecord instanceof \Monolog\LogRecord, 'listener failure logged');
    checkCheckout(($failureRecord->context['client_id'] ?? null) === 1, 'listener failure logs client id');
    checkCheckout(
        ! str_contains(serialize($failureRecord->context), 'Simulated listener failure'),
        'listener failure raw message omitted'
    );
    echo "PASS listener-exception\n";
}

Http::assertNothingSent();
