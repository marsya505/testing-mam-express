<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\Cashier\CustomerController;
use App\Http\Controllers\Cashier\OrderController;
use App\Http\Controllers\Cashier\ReceiptController;
use App\Http\Controllers\Owner\EmployeeController;
use App\Http\Controllers\Owner\DashboardController;
use App\Http\Controllers\Owner\InventoryController;
use App\Http\Controllers\Owner\RestockController;
use App\Http\Controllers\Owner\ReportController;
use App\Http\Controllers\Owner\ServicePricingController;
use App\Http\Controllers\Owner\SupplierController;
use App\Http\Controllers\Supplier\ProductController;
use App\Http\Controllers\Supplier\RestockOrderController;
use App\Http\Controllers\Supplier\ShipmentController;
use App\Http\Controllers\Processing\ProcessingController;
use App\Http\Controllers\Processing\ProcessingOrderController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('dashboard');
});

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.attempt');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->name('register.attempt');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/dashboard', function () {
        return match (auth()->user()->role) {
            'owner_admin'        => redirect()->route('owner.dashboard'),
            'kasir'              => redirect()->route('cashier.orders.create'),
            'petugas_processing' => redirect()->route('processing.home'),
            'supplier'           => redirect()->route('supplier.restock.index'),
            default              => abort(403, 'Halaman untuk role ini belum tersedia.'),
        };
    })->name('dashboard');
});

Route::middleware(['auth', 'role:owner_admin'])->prefix('owner')->name('owner.')->group(function () {
    // Dasboard
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/export', [DashboardController::class, 'export'])->name('dashboard.export');

    // Raw Material Inventory
    Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory.index');
    // Edit minimum stock (pop-up di tabel inventory)
    Route::patch('/inventory/{material}/minimum', [InventoryController::class, 'updateMinimum'])->whereNumber('material')->name('inventory.minimum');

    // Restock Supplier
    Route::get('/restock', [RestockController::class, 'index'])->name('restock.index');
    Route::get('/restock/create', [RestockController::class, 'create'])->name('restock.create');
    Route::post('/restock', [RestockController::class, 'store'])->name('restock.store');
    Route::post('/restock/{code}/receive', [RestockController::class, 'receive'])->where('code', '[A-Za-z0-9-]+')->name('restock.receive');

    // Supplier management
    Route::get('/suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
    Route::get('/suppliers/create', [SupplierController::class, 'create'])->name('suppliers.create');
    Route::post('/suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
    Route::get('/suppliers/{supplier}/edit', [SupplierController::class, 'edit'])->whereNumber('supplier')->name('suppliers.edit');
    Route::patch('/suppliers/{supplier}', [SupplierController::class, 'update'])->whereNumber('supplier')->name('suppliers.update');
    Route::patch('/suppliers/{supplier}/status', [SupplierController::class, 'toggleStatus'])->whereNumber('supplier')->name('suppliers.status');
    Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy'])->whereNumber('supplier')->name('suppliers.destroy');

    // Report
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
    Route::get('/reports/pdf', [ReportController::class, 'pdf'])->name('reports.pdf');
    Route::get('/reports/print', [ReportController::class, 'printView'])->name('reports.print');

    // Employee
    Route::get('/employees', [EmployeeController::class, 'index'])->name('employees.index');
    Route::get('/employees/create', [EmployeeController::class, 'create'])->name('employees.create');
    Route::post('/employees', [EmployeeController::class, 'store'])->name('employees.store');
    Route::patch('/employees/{user}', [EmployeeController::class, 'update'])->name('employees.update');
    Route::patch('/employees/{user}/status', [EmployeeController::class, 'toggleStatus'])->name('employees.status');

    // Service Pricing
    Route::get('/pricing', [ServicePricingController::class, 'index'])->name('pricing.index');
    Route::post('/pricing', [ServicePricingController::class, 'store'])->name('pricing.store');
    Route::patch('/pricing/additional', [ServicePricingController::class, 'updateAdditional'])->name('pricing.additional');
    Route::patch('/pricing/{service}', [ServicePricingController::class, 'update'])->name('pricing.update');
});

Route::middleware(['auth', 'role:kasir'])->prefix('cashier')->name('cashier.')->group(function () {
    Route::get('/orders/create', [OrderController::class, 'create'])->name('orders.create');
    Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
    Route::get('/orders/success', [OrderController::class, 'success'])->name('orders.success');
    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    // Order List -> View details (harus setelah /orders/create dan /orders/success)
    Route::get('/orders/{code}', [OrderController::class, 'show'])->where('code', '[A-Za-z0-9-]+')->name('orders.show');
    // Pelanggan mengambil cucian: kasir menandai pesanan Selesai (FR-09)
    Route::post('/orders/{code}/complete', [OrderController::class, 'complete'])->where('code', '[A-Za-z0-9-]+')->name('orders.complete');
    Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
    Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
    // Customer -> History: semua pesanan satu pelanggan
    Route::get('/customers/{customer}/history', [CustomerController::class, 'history'])->whereNumber('customer')->name('customers.history');
    // Dicek tiap kali kasir mengetik nomor di form pesanan; dibatasi supaya nomor tidak bisa ditebak beruntun
    Route::get('/customers/lookup', [CustomerController::class, 'lookup'])->middleware('throttle:60,1')->name('customers.lookup');
    Route::get('/receipt', [ReceiptController::class, 'index'])->name('receipt.index');
    Route::patch('/customers/{id}', [CustomerController::class, 'update'])->whereNumber('id')->name('customers.update');
    Route::delete('/customers/{id}', [CustomerController::class, 'destroy'])->whereNumber('id')->name('customers.destroy');
});

Route::middleware(['auth', 'role:petugas_processing'])->prefix('processing')->name('processing.')->group(function () {
    Route::get('/', [ProcessingController::class, 'home'])->name('home');
    Route::get('/orders', [ProcessingController::class, 'orders'])->name('orders');
    Route::get('/work-session', [ProcessingController::class, 'workSession'])->name('work-session');
    Route::post('/shift/start', [ProcessingController::class, 'startShift'])->name('shift.start');
    Route::post('/shift/finish', [ProcessingController::class, 'finishShift'])->name('shift.finish');

    // Endpoint JSON Work Session: cek pesanan (lookup) lalu ubah status (update)
    Route::get('/work-session/orders/{code}', [ProcessingOrderController::class, 'lookup'])->where('code', '[A-Za-z0-9-]+')->name('work-session.lookup');
    Route::post('/work-session/update-status', [ProcessingOrderController::class, 'update'])->name('work-session.update');
});

Route::middleware(['auth', 'role:supplier'])->prefix('supplier')->name('supplier.')->group(function () {
    // Restock orders
    Route::get('/restock', [RestockOrderController::class, 'index'])->name('restock.index');
    Route::get('/restock/{order}', [RestockOrderController::class, 'show'])->name('restock.show');
    Route::patch('/restock/{order}/confirm', [RestockOrderController::class, 'confirm'])->name('restock.confirm');

    // Kelola produk (harga satuan diatur supplier)
    Route::get('/products', [ProductController::class, 'index'])->name('products.index');
    Route::patch('/products/{material}', [ProductController::class, 'update'])->whereNumber('material')->name('products.update');
    Route::post('/products', [ProductController::class, 'store'])->name('products.store');
    Route::delete('/products/{material}', [ProductController::class, 'destroy'])->whereNumber('material')->name('products.destroy');

    // Shipments
    Route::get('/shipments', [ShipmentController::class, 'index'])->name('shipments.index');
    Route::get('/shipments/{order}', [ShipmentController::class, 'edit'])->name('shipments.edit');
    Route::patch('/shipments/{order}', [ShipmentController::class, 'update'])->name('shipments.update');
});