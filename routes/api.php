<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\KitchenController;
use App\Http\Controllers\NoticeController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PrinterController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\ReferenceController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\WarehouseController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/auth/pin', [AuthController::class, 'pin']);

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/user', fn (Request $request) => $request->user());

    Route::get('/menu', [CatalogController::class, 'menu']);
    Route::get('/delete-reasons', [CatalogController::class, 'deleteReasons']);
    Route::get('/pay-types', [CatalogController::class, 'payTypes']);
    Route::get('/discounts', [CatalogController::class, 'discounts']);
    Route::get('/markups', [CatalogController::class, 'markups']);
    Route::get('/taxes', [CatalogController::class, 'taxes']);
    Route::get('/printers', [CatalogController::class, 'printers']);
    Route::get('/kitchen/stations', [CatalogController::class, 'stations']);
    Route::get('/halls', [CatalogController::class, 'halls']);
    Route::get('/stoplist', [CatalogController::class, 'stoplist']);
    Route::put('/stoplist/{dishId}', [CatalogController::class, 'updateStoplist'])->whereNumber('dishId');

    $refKinds = ['categories', 'dishes', 'modifierGroups', 'halls', 'tables', 'deleteReasons', 'payTypes', 'discounts', 'markups', 'deliveryZones', 'printers', 'taxes'];
    Route::get('/refs/{kind}', [ReferenceController::class, 'index'])->whereIn('kind', $refKinds);
    Route::post('/refs/{kind}', [ReferenceController::class, 'store'])->whereIn('kind', $refKinds);
    Route::patch('/refs/{kind}/{id}', [ReferenceController::class, 'update'])->whereIn('kind', $refKinds)->whereNumber('id');
    Route::delete('/refs/{kind}/{id}', [ReferenceController::class, 'destroy'])->whereIn('kind', $refKinds)->whereNumber('id');
    Route::get('/refs/employees', [ReferenceController::class, 'employees']);
    Route::post('/refs/employees', [ReferenceController::class, 'storeEmployee']);
    Route::patch('/refs/employees/{id}', [ReferenceController::class, 'updateEmployee'])->whereNumber('id');
    Route::get('/refs/roles', [ReferenceController::class, 'roles']);
    Route::put('/refs/roles/{id}', [ReferenceController::class, 'updateRole']);

    Route::get('/orders', [OrderController::class, 'index']);
    Route::post('/orders', [OrderController::class, 'store']);
    Route::get('/orders/{id}', [OrderController::class, 'show'])->whereNumber('id');
    Route::patch('/orders/{id}', [OrderController::class, 'update'])->whereNumber('id');
    Route::post('/orders/{id}/lines', [OrderController::class, 'storeLine'])->whereNumber('id');
    Route::patch('/orders/{id}/lines/{lineId}', [OrderController::class, 'updateLine'])->whereNumber(['id', 'lineId']);
    Route::patch('/orders/{id}/lines/{lineId}/seat', [OrderController::class, 'updateLineSeat'])->whereNumber(['id', 'lineId']);
    Route::delete('/orders/{id}/lines/{lineId}', [OrderController::class, 'destroyLine'])->whereNumber(['id', 'lineId']);
    Route::post('/orders/{id}/send', [OrderController::class, 'send'])->whereNumber('id');
    Route::post('/orders/{id}/courses/{course}/serve', [OrderController::class, 'serveCourse'])->whereNumber(['id', 'course']);
    Route::post('/orders/{id}/precheck', [OrderController::class, 'precheck'])->whereNumber('id');
    Route::post('/orders/{id}/precheck/cancel', [OrderController::class, 'cancelPrecheck'])->whereNumber('id');
    Route::post('/orders/{id}/discount', [OrderController::class, 'discount'])->whereNumber('id');
    Route::delete('/orders/{id}/discount', [OrderController::class, 'deleteDiscount'])->whereNumber('id');
    Route::post('/orders/{id}/markup', [OrderController::class, 'markup'])->whereNumber('id');
    Route::delete('/orders/{id}/markup', [OrderController::class, 'deleteMarkup'])->whereNumber('id');
    Route::post('/orders/{id}/split', [OrderController::class, 'split'])->whereNumber('id');
    Route::post('/orders/{id}/split-seats', [OrderController::class, 'splitSeats'])->whereNumber('id');
    Route::post('/orders/{id}/move', [OrderController::class, 'move'])->whereNumber('id');
    Route::post('/orders/{id}/cancel', [OrderController::class, 'cancel'])->whereNumber('id');
    Route::get('/orders/{id}/documents', [OrderController::class, 'documents'])->whereNumber('id');

    Route::post('/orders/{id}/pay', [PaymentController::class, 'pay'])->whereNumber('id');
    Route::post('/orders/{id}/prepay', [PaymentController::class, 'prepay'])->whereNumber('id');
    Route::post('/orders/{id}/refund', [PaymentController::class, 'refund'])->whereNumber('id');
    Route::post('/orders/{id}/void', [PaymentController::class, 'void'])->whereNumber('id');
    Route::post('/printers/{id}/print', [PrinterController::class, 'print'])->whereNumber('id');

    Route::get('/kitchen', [KitchenController::class, 'index']);
    Route::patch('/kitchen/lines/{lineId}', [KitchenController::class, 'updateLine'])->whereNumber('lineId');
    Route::post('/kitchen/tickets/{orderId}/{packageNo}/bump', [KitchenController::class, 'bump'])->whereNumber(['orderId', 'packageNo']);
    Route::post('/kitchen/recall', [KitchenController::class, 'recall']);

    Route::get('/shifts/current', [ShiftController::class, 'current']);
    Route::post('/shifts', [ShiftController::class, 'store']);
    Route::post('/shifts/current/cash', [ShiftController::class, 'cashMove']);
    Route::get('/shifts/current/x-report', [ReportController::class, 'xReport']);
    Route::post('/shifts/current/close', [ShiftController::class, 'close']);
    Route::get('/shifts/general-reports', [ReportController::class, 'generalReports']);
    Route::get('/cash-shifts/current', [ShiftController::class, 'currentCash']);
    Route::post('/cash-shifts/current/close', [ShiftController::class, 'closeCash']);
    Route::get('/shifts/z-reports', [ReportController::class, 'zReports']);
    Route::get('/shifts/{id}/report', [ReportController::class, 'ownerShiftReport'])->whereNumber('id');

    Route::get('/reports/period', [ReportController::class, 'period']);
    Route::get('/expense-categories', [ReportController::class, 'expenseCategories']);
    Route::get('/expenses', [ReportController::class, 'expenses']);
    Route::post('/expenses', [ReportController::class, 'expenses']);
    Route::delete('/expenses/{id}', [ReportController::class, 'destroyExpense'])->whereNumber('id');

    Route::get('/notices', [NoticeController::class, 'index']);
    Route::post('/notices/{id}/read', [NoticeController::class, 'read'])->whereNumber('id');

    Route::get('/warehouse/products', [WarehouseController::class, 'index'])->defaults('resource', 'products');
    Route::post('/warehouse/products', [WarehouseController::class, 'store'])->defaults('resource', 'products');
    Route::patch('/warehouse/products/{id}', [WarehouseController::class, 'update'])->defaults('resource', 'products')->whereNumber('id');
    Route::get('/warehouse/warehouses', [WarehouseController::class, 'index'])->defaults('resource', 'warehouses');
    Route::post('/warehouse/warehouses', [WarehouseController::class, 'store'])->defaults('resource', 'warehouses');
    Route::get('/warehouse/suppliers', [WarehouseController::class, 'index'])->defaults('resource', 'suppliers');
    Route::post('/warehouse/suppliers', [WarehouseController::class, 'store'])->defaults('resource', 'suppliers');
    Route::get('/warehouse/recipes', [WarehouseController::class, 'recipe']);
    Route::put('/warehouse/recipes/{dishId}', [WarehouseController::class, 'recipe'])->whereNumber('dishId');
    Route::get('/warehouse/docs', [WarehouseController::class, 'docs']);
    Route::post('/warehouse/docs', [WarehouseController::class, 'docs']);
    Route::get('/warehouse/docs/{id}', [WarehouseController::class, 'docs'])->whereNumber('id');
    Route::put('/warehouse/docs/{id}', [WarehouseController::class, 'docs'])->whereNumber('id');
    Route::delete('/warehouse/docs/{id}', [WarehouseController::class, 'docs'])->whereNumber('id');
    Route::post('/warehouse/docs/{id}/{action}', [WarehouseController::class, 'docAction'])->whereNumber('id')->whereIn('action', ['post', 'unpost']);
    Route::get('/warehouse/stock', [WarehouseController::class, 'stock']);
    Route::get('/warehouse/low-stock', [WarehouseController::class, 'lowStock']);
    Route::get('/warehouse/movement', [WarehouseController::class, 'movement']);

    Route::get('/delivery/zones', [DeliveryController::class, 'zones']);
    Route::get('/delivery/couriers', [DeliveryController::class, 'resource'])->defaults('resource', 'couriers');
    Route::get('/delivery/customers', [DeliveryController::class, 'resource'])->defaults('resource', 'customers');
    Route::get('/delivery/customers/by-phone', [DeliveryController::class, 'resource'])->defaults('resource', 'customers');
    Route::get('/delivery/customers/{id}/history', [DeliveryController::class, 'show'])->whereNumber('id');
    Route::get('/delivery/cancel-reasons', [DeliveryController::class, 'cancelReasons']);
    Route::get('/deliveries', [DeliveryController::class, 'resource'])->defaults('resource', 'deliveries');
    Route::post('/deliveries', [DeliveryController::class, 'resource'])->defaults('resource', 'deliveries');
    Route::get('/deliveries/{id}', [DeliveryController::class, 'show'])->whereNumber('id');
    Route::patch('/deliveries/{id}', [DeliveryController::class, 'update'])->whereNumber('id');
    Route::post('/deliveries/{id}/status', [DeliveryController::class, 'action'])->defaults('action', 'status')->whereNumber('id');
    Route::post('/deliveries/{id}/courier', [DeliveryController::class, 'action'])->defaults('action', 'courier')->whereNumber('id');
    Route::get('/courier/deliveries', [DeliveryController::class, 'courierDeliveries']);
    Route::get('/courier/available', [DeliveryController::class, 'courierDeliveries']);
    Route::post('/courier/deliveries/{id}/take', [DeliveryController::class, 'take'])->whereNumber('id');

    Route::post('/receipts/print', [ReceiptController::class, 'print']);
});
