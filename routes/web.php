<?php

use App\Http\Controllers\Staff\AuthController;
use App\Http\Controllers\Staff\CallController;
use App\Http\Controllers\Staff\CarrierController;
use App\Http\Controllers\Staff\BillingCodeController;
use App\Http\Controllers\Staff\CarrierPlanController;
use App\Http\Controllers\Staff\CustomerController;
use App\Http\Controllers\Staff\HomeController;
use App\Http\Controllers\Staff\InventoryController;
use App\Http\Controllers\Staff\LineController;
use App\Http\Controllers\Staff\PlanController;
use App\Http\Controllers\Staff\QueueController;
use App\Http\Controllers\Staff\ServiceAreaController;
use App\Http\Controllers\Staff\SettingsController;
use App\Http\Controllers\Staff\TaxRuleController;
use App\Http\Controllers\Staff\SimController;
use Illuminate\Support\Facades\Route;

/*
| The BSS staff site (EcoMobile staff only). Sign-in: password + two-factor code. The API is in routes/api.php;
| the health check is /up.
*/

Route::get('/login', [AuthController::class, 'showLogin'])->name('staff.login');
// Payflow sends the browser back here after the card form (a cross-site post: no staff session, no CSRF token).
// The answer is trusted only after the BSS asks Payflow about it (App\Payments\PayflowCards::finish).
// No session here: the browser does not send the staff cookie on a cross-site post, and a new session would replace it
// (signing the staff member out). The next page (staff.cards.done) is on the staff session again.
Route::match(['get', 'post'], '/payments/payflow/return', [\App\Http\Controllers\Staff\CardController::class, 'payflowReturn'])
    ->withoutMiddleware([\Illuminate\Session\Middleware\StartSession::class, \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class])
    ->middleware('throttle:20,1')->name('payments.payflow.return');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:20,1')->name('staff.login.post');
Route::get('/login/code', [AuthController::class, 'showTwoFactor'])->name('staff.2fa');
Route::post('/login/code', [AuthController::class, 'twoFactor'])->middleware('throttle:20,1')->name('staff.2fa.post');
Route::get('/login/setup', [AuthController::class, 'showSetup'])->name('staff.2fa.setup');
Route::post('/login/setup', [AuthController::class, 'setup'])->middleware('throttle:20,1')->name('staff.2fa.setup.post');

Route::middleware(['auth', 'staff'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('staff.logout');
    Route::get('/password', [AuthController::class, 'showPassword'])->name('staff.password');
    Route::post('/password', [AuthController::class, 'savePassword'])->name('staff.password.save');
    Route::post('/computers/forget', [AuthController::class, 'forgetDevices'])->name('staff.devices.forget');

    Route::get('/', [HomeController::class, 'home'])->name('staff.home');
    Route::get('/health', [HomeController::class, 'health'])->name('staff.health');

    Route::get('/sims/lookup', [SimController::class, 'lookupForm'])->name('staff.sims.lookup');
    Route::post('/sims/lookup', [SimController::class, 'lookup'])->middleware('throttle:30,1')->name('staff.sims.lookup.post');

    Route::middleware('staff.role:csr')->group(function () {
        Route::get('/sims/codes', [SimController::class, 'codesForm'])->name('staff.sims.codes');
        Route::post('/sims/codes', [SimController::class, 'codes'])->middleware('throttle:20,1')->name('staff.sims.codes.post');
    });

    Route::middleware('staff.role:csr,inventory')->group(function () {
        Route::get('/devices/check', [\App\Http\Controllers\Staff\DeviceCheckController::class, 'form'])->name('staff.devices.check');
        Route::post('/devices/check', [\App\Http\Controllers\Staff\DeviceCheckController::class, 'check'])->middleware('throttle:30,1')->name('staff.devices.check.post');
        Route::get('/inventory', [InventoryController::class, 'index'])->name('staff.inventory');
    });
    Route::middleware('staff.role:inventory')->group(function () {
        Route::get('/inventory/import', [InventoryController::class, 'importForm'])->name('staff.inventory.import');
        Route::post('/inventory/import', [InventoryController::class, 'check'])->name('staff.inventory.check');
        Route::post('/inventory/import/apply', [InventoryController::class, 'apply'])->name('staff.inventory.apply');
        Route::post('/inventory/import/cancel', [InventoryController::class, 'cancel'])->name('staff.inventory.cancel');
    });

    Route::middleware('staff.role:csr')->group(function () {
        Route::get('/calls', [CallController::class, 'index'])->name('staff.calls');
        Route::get('/calls/{call}', [CallController::class, 'show'])->whereNumber('call')->name('staff.calls.show');
    });
    Route::middleware('staff.role:admin')->group(function () {
        Route::post('/calls/{call}/full', [CallController::class, 'full'])->whereNumber('call')->name('staff.calls.full');
    });

    // Customers and their lines (owner, Dec 4 2026): view and show a PIN (logged) csr; create, edit, activate, top up, suspend: admin.
    Route::middleware('staff.role:csr')->group(function () {
        Route::get('/customers', [\App\Http\Controllers\Staff\LookupController::class, 'index'])->middleware('throttle:60,1')->name('staff.customers');
        Route::get('/customers/{customer}', [CustomerController::class, 'show'])->whereNumber('customer')->name('staff.customers.show');
        Route::post('/customers/{customer}/pin', [CustomerController::class, 'pin'])->whereNumber('customer')->middleware('throttle:20,1')->name('staff.customers.pin');
        Route::post('/customers/{customer}/port-out-pin', [\App\Http\Controllers\Staff\AccountController::class, 'portOutPin'])->whereNumber('customer')->middleware('throttle:20,1')->name('staff.accounts.port-out-pin');
        Route::get('/lines', [LineController::class, 'index'])->name('staff.lines');
        Route::get('/lines/{line}', [LineController::class, 'show'])->whereNumber('line')->name('staff.lines.show');
        Route::get('/port-ins', [LineController::class, 'portIns'])->name('staff.port-ins');
        Route::post('/lines/{line}/esim', [LineController::class, 'esim'])->whereNumber('line')->middleware('throttle:20,1')->name('staff.lines.esim');
        Route::get('/lookup', fn (\Illuminate\Http\Request $r) => redirect()->route('staff.customers', array_filter(['q' => $r->query('q')])))->name('staff.lookup');   // merged into Customers
        Route::get('/lookup/{customer}', [\App\Http\Controllers\Staff\LookupController::class, 'show'])->whereNumber('customer')->name('staff.lookup.show');
        Route::get('/telgoo5/lookup', [\App\Http\Controllers\Staff\Telgoo5Controller::class, 'lookup'])->middleware('throttle:30,1')->name('staff.telgoo5.lookup');
        Route::post('/lines/{line}/ild', [LineController::class, 'ildEnsure'])->whereNumber('line')->middleware('throttle:20,1')->name('staff.lines.ild.ensure');
        Route::post('/lines/{line}/port/check', [LineController::class, 'portCheck'])->whereNumber('line')->middleware('throttle:20,1')->name('staff.lines.port.check');
        Route::post('/lines/{line}/telgoo5/check', [\App\Http\Controllers\Staff\Telgoo5Controller::class, 'check'])->whereNumber('line')->middleware('throttle:30,1')->name('staff.lines.telgoo5.check');
        // Customer profile (owner, Dec 9 2026): verify the caller, notes, notifications, live status, send the eSIM QR
        Route::post('/customers/{customer}/verify', [\App\Http\Controllers\Staff\ProfileController::class, 'verify'])->whereNumber('customer')->middleware('throttle:20,1')->name('staff.profile.verify');
        Route::post('/customers/{customer}/verify/end', [\App\Http\Controllers\Staff\ProfileController::class, 'endVerification'])->whereNumber('customer')->name('staff.profile.verify.end');
        Route::post('/customers/{customer}/notes', [\App\Http\Controllers\Staff\ProfileController::class, 'addNote'])->whereNumber('customer')->middleware('throttle:30,1')->name('staff.profile.notes.add');
        Route::post('/customers/{customer}/notes/{note}/void', [\App\Http\Controllers\Staff\ProfileController::class, 'voidNote'])->whereNumber(['customer', 'note'])->name('staff.profile.notes.void');
        Route::post('/customers/{customer}/notifications', [\App\Http\Controllers\Staff\ProfileController::class, 'notifications'])->whereNumber('customer')->name('staff.profile.notifications');
        Route::get('/customers/{customer}/cards/new', [\App\Http\Controllers\Staff\CardController::class, 'create'])->whereNumber('customer')->middleware('throttle:10,1')->name('staff.cards.new');
        Route::post('/customers/{customer}/cards/telgoo5', [\App\Http\Controllers\Staff\CardController::class, 'storeT5'])->whereNumber('customer')->middleware('throttle:10,1')->name('staff.cards.t5.store');
        Route::post('/cards/stripe-done', [\App\Http\Controllers\Staff\CardController::class, 'stripeDone'])->middleware('throttle:10,1')->name('staff.cards.stripe-done');
        Route::post('/customers/{customer}/charge', [\App\Http\Controllers\Staff\CardController::class, 'charge'])->whereNumber('customer')->middleware('throttle:10,1')->name('staff.cards.charge');
        Route::get('/cards/done/{id}', [\App\Http\Controllers\Staff\CardController::class, 'done'])->where('id', '[a-z0-9]+')->name('staff.cards.done');
        Route::post('/customers/{customer}/cards/{card}/primary', [\App\Http\Controllers\Staff\CardController::class, 'primary'])->whereNumber(['customer', 'card'])->name('staff.cards.primary');
        Route::post('/customers/{customer}/resync', [\App\Http\Controllers\Staff\ProfileController::class, 'resync'])->whereNumber('customer')->middleware('throttle:6,1')->name('staff.profile.resync');
        Route::post('/customers/{customer}/lines/{line}/live', [\App\Http\Controllers\Staff\ProfileController::class, 'live'])->whereNumber(['customer', 'line'])->middleware('throttle:20,1')->name('staff.profile.live');
        Route::post('/lines/{line}/swap-request', [\App\Http\Controllers\Staff\LineRequestController::class, 'store'])->whereNumber('line')->middleware('throttle:10,1')->name('staff.lines.swap-request');
        Route::post('/approvals/{lineRequest}/reject', [\App\Http\Controllers\Staff\LineRequestController::class, 'reject'])->whereNumber('lineRequest')->name('staff.approvals.reject');
        Route::post('/customers/{customer}/lines/{line}/send-qr', [\App\Http\Controllers\Staff\ProfileController::class, 'sendQr'])->whereNumber(['customer', 'line'])->middleware('throttle:5,1')->name('staff.profile.send-qr');
    });
    // CSR Manager (owner, Dec 9 2026): changes lines (top-ups, plans, features, swaps, cancel) and approves SIM swaps; admin too
    Route::middleware('staff.role:csr_manager')->group(function () {
        Route::post('/customers/{customer}/telgoo5/autopay', [\App\Http\Controllers\Staff\Telgoo5PaymentController::class, 'autopayOn'])->whereNumber('customer')->middleware('throttle:10,1')->name('staff.t5pay.autopay-on');
        Route::post('/customers/{customer}/telgoo5/autopay/cancel', [\App\Http\Controllers\Staff\Telgoo5PaymentController::class, 'autopayOff'])->whereNumber('customer')->middleware('throttle:10,1')->name('staff.t5pay.autopay-off');
        Route::post('/customers/{customer}/telgoo5/pay', [\App\Http\Controllers\Staff\Telgoo5PaymentController::class, 'pay'])->whereNumber('customer')->middleware('throttle:10,1')->name('staff.t5pay.pay');
        Route::post('/customers/{customer}/autopay', [\App\Http\Controllers\Staff\AccountController::class, 'autopay'])->whereNumber('customer')->middleware('throttle:10,1')->name('staff.accounts.autopay');
        Route::post('/customers/{customer}/charges/{charge}/refund', [\App\Http\Controllers\Staff\CardController::class, 'refund'])->whereNumber(['customer', 'charge'])->middleware('throttle:10,1')->name('staff.cards.refund');
        Route::post('/customers/{customer}/cards/{card}/remove', [\App\Http\Controllers\Staff\CardController::class, 'remove'])->whereNumber(['customer', 'card'])->name('staff.cards.remove');
        Route::post('/telgoo5/line-change', [\App\Http\Controllers\Staff\Telgoo5Controller::class, 'lineChange'])->middleware('throttle:10,1')->name('staff.telgoo5.line-change');
        Route::post('/customers/{customer}/lines/move-in', [\App\Http\Controllers\Staff\AccountLinesController::class, 'moveIn'])->whereNumber('customer')->middleware('throttle:20,1')->name('staff.account-lines.in');
        Route::post('/customers/{customer}/lines/{line}/move-out', [\App\Http\Controllers\Staff\AccountLinesController::class, 'moveOut'])->whereNumber(['customer', 'line'])->middleware('throttle:20,1')->name('staff.account-lines.out');
        Route::post('/telgoo5/port-in', [\App\Http\Controllers\Staff\Telgoo5Controller::class, 'portIn'])->middleware('throttle:10,1')->name('staff.telgoo5.port-in');
        Route::post('/telgoo5/port-in/{port}/check', [\App\Http\Controllers\Staff\Telgoo5Controller::class, 'portInCheck'])->whereNumber('port')->middleware('throttle:20,1')->name('staff.telgoo5.port-in.check');
        Route::post('/telgoo5/port-in/{port}/cancel', [\App\Http\Controllers\Staff\Telgoo5Controller::class, 'portInCancel'])->whereNumber('port')->middleware('throttle:10,1')->name('staff.telgoo5.port-in.cancel');
        Route::post('/telgoo5/plan', [\App\Http\Controllers\Staff\Telgoo5Controller::class, 'plan'])->middleware('throttle:20,1')->name('staff.telgoo5.plan');
        Route::get('/approvals', [\App\Http\Controllers\Staff\LineRequestController::class, 'index'])->name('staff.approvals');
        Route::post('/approvals/{lineRequest}/approve', [\App\Http\Controllers\Staff\LineRequestController::class, 'approve'])->whereNumber('lineRequest')->middleware('throttle:20,1')->name('staff.approvals.approve');
        Route::post('/telgoo5/give-top-up', [\App\Http\Controllers\Staff\Telgoo5Controller::class, 'giveTopup'])->middleware('throttle:10,1')->name('staff.telgoo5.give-topup');
        Route::post('/telgoo5/top-up', [\App\Http\Controllers\Staff\Telgoo5Controller::class, 'topUp'])->middleware('throttle:10,1')->name('staff.telgoo5.top-up');
        Route::post('/lines/{line}/ild/top-up', [LineController::class, 'ildTopUp'])->whereNumber('line')->middleware('throttle:20,1')->name('staff.lines.ild.top-up');
        Route::post('/lines/{line}/top-up', [LineController::class, 'topUp'])->whereNumber('line')->middleware('throttle:20,1')->name('staff.lines.top-up');
        Route::post('/lines/{line}/suspend', [LineController::class, 'suspend'])->whereNumber('line')->middleware('throttle:20,1')->name('staff.lines.suspend');
        Route::post('/lines/{line}/wifi-calling', [LineController::class, 'wifiCalling'])->whereNumber('line')->middleware('throttle:20,1')->name('staff.lines.wifi-calling');
        Route::post('/lines/{line}/take-over', [LineController::class, 'takeOver'])->whereNumber('line')->middleware('throttle:20,1')->name('staff.lines.take-over');
        Route::post('/lines/{line}/change', [\App\Http\Controllers\Staff\LineChangeController::class, 'change'])->whereNumber('line')->middleware('throttle:20,1')->name('staff.lines.change');
        Route::post('/lines/{line}/unsuspend', [LineController::class, 'unsuspend'])->whereNumber('line')->middleware('throttle:20,1')->name('staff.lines.unsuspend');
    });
    Route::middleware('staff.role:admin')->group(function () {
        Route::post('/customers/{customer}/identity', [\App\Http\Controllers\Staff\ProfileController::class, 'identity'])->whereNumber('customer')->name('staff.profile.identity');
        Route::post('/customers/{customer}/lines/{line}/details', [\App\Http\Controllers\Staff\ProfileController::class, 'lineDetails'])->whereNumber(['customer', 'line'])->name('staff.profile.line');
        Route::get('/customers/new', [CustomerController::class, 'create'])->name('staff.customers.new');
        // Activation orders (owner, Dec 8 2026: the dealer portal's flow, docs/portal-activation-spec.md).
        Route::get('/activation', [\App\Http\Controllers\Staff\OrderController::class, 'create'])->name('staff.orders.new');
        Route::post('/activation', [\App\Http\Controllers\Staff\OrderController::class, 'store'])->middleware('throttle:10,1')->name('staff.orders.store');
        Route::get('/activation/add-line', [\App\Http\Controllers\Staff\OrderController::class, 'addLine'])->middleware('throttle:30,1')->name('staff.orders.add-line');
        Route::post('/activation/add-line/{customer}', [\App\Http\Controllers\Staff\OrderController::class, 'storeAdd'])->whereNumber('customer')->middleware('throttle:10,1')->name('staff.orders.store-add');
        Route::post('/activation/check', [\App\Http\Controllers\Staff\OrderController::class, 'check'])->middleware('throttle:60,1')->name('staff.orders.check');
        Route::get('/orders/{order}', [\App\Http\Controllers\Staff\OrderController::class, 'show'])->whereNumber('order')->name('staff.orders.show');
        Route::get('/orders', [\App\Http\Controllers\Staff\OrderController::class, 'queue'])->name('staff.orders.queue');
        Route::post('/orders/{order}/cancel', [\App\Http\Controllers\Staff\OrderController::class, 'cancelDraft'])->whereNumber('order')->name('staff.orders.cancel');
        Route::post('/orders/{order}/lines/{orderLine}/release', [\App\Http\Controllers\Staff\OrderController::class, 'releaseLine'])->whereNumber(['order', 'orderLine'])->middleware('throttle:20,1')->name('staff.orders.line.release');
        Route::post('/orders/{order}/lines/{orderLine}/check', [\App\Http\Controllers\Staff\OrderController::class, 'checkLine'])->whereNumber(['order', 'orderLine'])->middleware('throttle:20,1')->name('staff.orders.line.check');
        Route::post('/customers', [CustomerController::class, 'store'])->middleware('throttle:30,1')->name('staff.customers.store');
        Route::get('/customers/{customer}/edit', [CustomerController::class, 'edit'])->whereNumber('customer')->name('staff.customers.edit');
        Route::post('/customers/{customer}', [CustomerController::class, 'update'])->whereNumber('customer')->name('staff.customers.update');
        Route::get('/customers/{customer}/activate', [CustomerController::class, 'activateForm'])->whereNumber('customer')->name('staff.customers.activate');
        // Account structure (docs/accounts-design.md, step 1).
        Route::post('/customers/{customer}/wallet/payment', [\App\Http\Controllers\Staff\AccountController::class, 'payment'])->whereNumber('customer')->middleware('throttle:30,1')->name('staff.accounts.payment');
        Route::post('/customers/{customer}/wallet/adjust', [\App\Http\Controllers\Staff\AccountController::class, 'adjust'])->whereNumber('customer')->middleware('throttle:30,1')->name('staff.accounts.adjust');
        Route::post('/customers/{customer}/details', [\App\Http\Controllers\Staff\AccountController::class, 'details'])->whereNumber('customer')->name('staff.accounts.details');
        Route::post('/customers/{customer}/contacts', [\App\Http\Controllers\Staff\AccountController::class, 'addContact'])->whereNumber('customer')->name('staff.accounts.contacts.add');
        Route::post('/customers/{customer}/contacts/{contact}/remove', [\App\Http\Controllers\Staff\AccountController::class, 'removeContact'])->whereNumber(['customer', 'contact'])->name('staff.accounts.contacts.remove');
        Route::post('/customers/{customer}/physical-address', [\App\Http\Controllers\Staff\AccountController::class, 'savePhysical'])->whereNumber('customer')->name('staff.accounts.physical');
        Route::post('/customers/{customer}/addresses/{kind}', [\App\Http\Controllers\Staff\AccountController::class, 'saveAddress'])->whereNumber('customer')->whereIn('kind', ['mailing', 'billing', 'shipping'])->name('staff.accounts.addresses.save');
        Route::post('/customers/{customer}/addresses/{kind}/remove', [\App\Http\Controllers\Staff\AccountController::class, 'removeAddress'])->whereNumber('customer')->whereIn('kind', ['mailing', 'billing', 'shipping'])->name('staff.accounts.addresses.remove');
        Route::post('/customers/{customer}/lines', [CustomerController::class, 'activate'])->whereNumber('customer')->middleware('throttle:20,1')->name('staff.customers.lines.store');
        Route::get('/lines/new', [LineController::class, 'create'])->name('staff.lines.new');
        Route::post('/lines/{line}/telgoo5/take', [\App\Http\Controllers\Staff\Telgoo5Controller::class, 'take'])->whereNumber('line')->middleware('throttle:30,1')->name('staff.lines.telgoo5.take');
        Route::post('/lines/{line}/suspend-unpaid', [LineController::class, 'suspendUnpaid'])->whereNumber('line')->middleware('throttle:20,1')->name('staff.lines.suspend-unpaid');
        Route::post('/lines/{line}/port/fix', [LineController::class, 'portFix'])->whereNumber('line')->middleware('throttle:20,1')->name('staff.lines.port.fix');
        Route::post('/lines/{line}/port/cancel', [LineController::class, 'portCancel'])->whereNumber('line')->middleware('throttle:20,1')->name('staff.lines.port.cancel');
        Route::post('/lines/{line}/number', [LineController::class, 'number'])->whereNumber('line')->name('staff.lines.number');
    });

    // Carriers (docs/carrier-structure.md): everyone who sees the call log can view; changes are admin only.
    Route::middleware('staff.role:csr')->group(function () {
        Route::get('/carriers', [CarrierController::class, 'index'])->name('staff.carriers');
        Route::get('/carriers/{carrier:code}', [CarrierController::class, 'show'])->name('staff.carriers.show');
        Route::get('/carriers/{carrier:code}/plans', [CarrierPlanController::class, 'index'])->name('staff.carriers.plans');
        Route::get('/carriers/{carrier:code}/billing-codes', [BillingCodeController::class, 'index'])->name('staff.carriers.billing-codes');
        Route::get('/carriers/{carrier:code}/billing-codes/{code}', [BillingCodeController::class, 'show'])->whereNumber('code')->name('staff.carriers.billing-codes.show');
        Route::get('/queue', [QueueController::class, 'index'])->name('staff.queue');
        Route::get('/plans', [PlanController::class, 'index'])->name('staff.plans');
        Route::get('/top-ups', [PlanController::class, 'index'])->defaults('kind', 'addon')->name('staff.topups');
        Route::get('/plans/compare', [PlanController::class, 'compare'])->name('staff.plans.compare');
        Route::get('/plans/telgoo5', [\App\Http\Controllers\Staff\Telgoo5Controller::class, 'plans'])->middleware('throttle:20,1')->name('staff.plans.telgoo5');
        Route::post('/plans/telgoo5', [\App\Http\Controllers\Staff\Telgoo5Controller::class, 'syncPrices'])->middleware(['staff.role:admin', 'throttle:10,1'])->name('staff.plans.telgoo5.sync');
        Route::get('/plans/{plan:code}', [PlanController::class, 'show'])->where('plan', '(?!new$|compare$|telgoo5$|grid$)[A-Za-z0-9-]+')->name('staff.plans.show');
        Route::get('/tax-rules', [TaxRuleController::class, 'index'])->name('staff.tax-rules');
        Route::get('/service-area', [ServiceAreaController::class, 'index'])->name('staff.service-area');
        Route::get('/queue/{carrierRequest:uuid}', [QueueController::class, 'show'])->name('staff.queue.show');
    });
    Route::middleware('staff.role:admin')->group(function () {
        Route::post('/carriers/{carrier:code}/status', [CarrierController::class, 'status'])->name('staff.carriers.status');
        Route::post('/carriers/{carrier:code}/handled-by', [CarrierController::class, 'handledBy'])->name('staff.carriers.handled-by');
        Route::post('/carriers/{carrier:code}/settings', [CarrierController::class, 'settings'])->name('staff.carriers.settings');
        Route::post('/carriers/{carrier:code}/contacts', [CarrierController::class, 'contacts'])->name('staff.carriers.contacts');
        Route::post('/carriers/{carrier:code}/functions/{function}', [CarrierController::class, 'function'])->name('staff.carriers.function');
        Route::get('/carriers/{carrier:code}/plans/new', [CarrierPlanController::class, 'form'])->name('staff.carriers.plans.new');
        Route::post('/carriers/{carrier:code}/plans', [CarrierPlanController::class, 'save'])->name('staff.carriers.plans.create');
        Route::get('/carriers/{carrier:code}/plans/{plan}', [CarrierPlanController::class, 'form'])->whereNumber('plan')->name('staff.carriers.plans.edit');
        Route::post('/carriers/{carrier:code}/plans/{plan}', [CarrierPlanController::class, 'save'])->whereNumber('plan')->name('staff.carriers.plans.update');
        Route::post('/carriers/{carrier:code}/plans/{plan}/cost', [CarrierPlanController::class, 'cost'])->whereNumber('plan')->name('staff.carriers.plans.cost');
        Route::post('/carriers/{carrier:code}/features', [CarrierPlanController::class, 'feature'])->name('staff.carriers.features.create');
        Route::post('/carriers/{carrier:code}/features/{feature}', [CarrierPlanController::class, 'feature'])->whereNumber('feature')->name('staff.carriers.features.update');
        Route::post('/carriers/{carrier:code}/billing-codes', [BillingCodeController::class, 'save'])->name('staff.carriers.billing-codes.create');
        Route::post('/carriers/{carrier:code}/billing-codes/{code}', [BillingCodeController::class, 'save'])->whereNumber('code')->name('staff.carriers.billing-codes.update');
        Route::post('/carriers/{carrier:code}/billing-codes/{code}/cost', [BillingCodeController::class, 'cost'])->whereNumber('code')->name('staff.carriers.billing-codes.cost');
        Route::post('/queue/{carrierRequest:uuid}', [QueueController::class, 'act'])->name('staff.queue.act');

        // Plans (docs/plan-structure.md)
        Route::get('/plans/new', [PlanController::class, 'form'])->name('staff.plans.new');
        Route::post('/plans', [PlanController::class, 'store'])->name('staff.plans.store');
        Route::match(['get', 'post'], '/plans/grid', [PlanController::class, 'grid'])->name('staff.plans.grid');
        Route::get('/plans/{plan:code}/edit', [PlanController::class, 'form'])->name('staff.plans.edit');
        Route::post('/plans/{plan:code}', [PlanController::class, 'update'])->name('staff.plans.update');
        Route::post('/plans/{plan:code}/price', [PlanController::class, 'price'])->name('staff.plans.price');
        Route::post('/plans/{plan:code}/state-price', [PlanController::class, 'statePrice'])->name('staff.plans.state-price');
        Route::post('/plans/{plan:code}/discounts', [PlanController::class, 'discounts'])->name('staff.plans.discounts');
        Route::post('/plans/{plan:code}/linked', [PlanController::class, 'link'])->name('staff.plans.linked');
        Route::post('/plans/{plan:code}/linked/{addon:code}/remove', [PlanController::class, 'unlink'])->withoutScopedBindings()->name('staff.plans.linked.remove');
        Route::post('/plans/{plan:code}/mappings', [PlanController::class, 'mapping'])->name('staff.plans.mapping');
        Route::post('/plans/{plan:code}/mappings/{mapping}/end', [PlanController::class, 'endMapping'])->whereNumber('mapping')->name('staff.plans.mapping.end');
        Route::post('/plans/{plan:code}/status', [PlanController::class, 'status'])->name('staff.plans.status');
        Route::post('/plans/{plan:code}/clone', [PlanController::class, 'clone'])->name('staff.plans.clone');
        Route::post('/tax-rules', [TaxRuleController::class, 'save'])->name('staff.tax-rules.create');
        Route::post('/tax-rules/{rule}', [TaxRuleController::class, 'save'])->whereNumber('rule')->name('staff.tax-rules.update');
        Route::post('/tax-rules/{rule}/toggle', [TaxRuleController::class, 'toggle'])->whereNumber('rule')->name('staff.tax-rules.toggle');
        Route::post('/service-area/upload', [ServiceAreaController::class, 'upload'])->middleware('throttle:10,1')->name('staff.service-area.upload');
        Route::post('/service-area/apply', [ServiceAreaController::class, 'apply'])->middleware('throttle:10,1')->name('staff.service-area.apply');
        Route::post('/service-area/{zip}/toggle', [ServiceAreaController::class, 'toggle'])->where('zip', '\d{5}')->name('staff.service-area.toggle');

        // Back-office settings (admin): one page per group.
        Route::get('/settings/integrations', [\App\Http\Controllers\Staff\IntegrationController::class, 'index'])->name('staff.integrations');
        Route::post('/settings/integrations/api-clients/new', [\App\Http\Controllers\Staff\IntegrationController::class, 'newChannel'])->name('staff.integrations.channel.new');
        Route::post('/settings/integrations/api-clients/{channel}/ips', [\App\Http\Controllers\Staff\IntegrationController::class, 'channelIps'])->whereNumber('channel')->name('staff.integrations.channel.ips');
        Route::post('/settings/integrations/api-clients/{channel}', [\App\Http\Controllers\Staff\IntegrationController::class, 'channel'])->whereNumber('channel')->name('staff.integrations.channel');
        Route::get('/settings/integrations/{key}', [\App\Http\Controllers\Staff\IntegrationController::class, 'show'])->where('key', '[a-z0-9_]+')->name('staff.integrations.show');
        Route::post('/settings/integrations/{key}', [\App\Http\Controllers\Staff\IntegrationController::class, 'save'])->where('key', '[a-z0-9_]+')->name('staff.integrations.save');
        Route::post('/settings/integrations/{key}/test', [\App\Http\Controllers\Staff\IntegrationController::class, 'test'])->where('key', '[a-z0-9_]+')->middleware('throttle:10,1')->name('staff.integrations.test');
        Route::post('/settings/integrations/networkip/account', [\App\Http\Controllers\Staff\IntegrationController::class, 'networkipAccount'])->middleware('throttle:20,1')->name('staff.integrations.networkip-account');
        Route::post('/settings/integrations/telispire/password', [\App\Http\Controllers\Staff\IntegrationController::class, 'telispirePassword'])->middleware('throttle:5,1')->name('staff.integrations.telispire-password');
        Route::post('/settings/integrations/{key}/keys', [\App\Http\Controllers\Staff\IntegrationController::class, 'keys'])->where('key', '[a-z0-9_]+')->name('staff.integrations.keys');
        Route::post('/settings/security/people/{user}', [SettingsController::class, 'actionCode'])->whereNumber('user')->name('staff.settings.action-code');
        Route::get('/settings/{group}', [SettingsController::class, 'show'])->name('staff.settings');
        Route::post('/settings/{group}', [SettingsController::class, 'save'])->name('staff.settings.save');
    });
});
