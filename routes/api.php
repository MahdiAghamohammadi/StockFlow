<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PermissionController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ReadinessController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\WarehouseController;
use App\Http\Middleware\EnsureActiveUser;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;

Route::bind('user', function (string $value): User {
    abort_unless(filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false, 404);

    return User::findOrFail($value);
});

Route::bind('role', function (string $value): Role {
    abort_unless(filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false, 404);

    return Role::findOrFail($value);
});

Route::bind('category', function (string $value): Category {
    abort_unless(filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false, 404);

    return Category::findOrFail($value);
});
Route::bind('product', function (string $value): Product {
    abort_unless(filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false, 404);

    return Product::findOrFail($value);
});
Route::bind('warehouse', function (string $value): Warehouse {
    abort_unless(filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false, 404);

    return Warehouse::findOrFail($value);
});

Route::bind('order', function (string $value): Order {
    abort_unless(filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false, 404);

    return Order::findOrFail($value);
});

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::get('health', HealthController::class)->name('health');
    Route::get('ready', ReadinessController::class)->name('ready');
    Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:registration')->name('auth.register');
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('auth.login');

    Route::middleware(['auth:sanctum', EnsureActiveUser::class])->group(function (): void {
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::apiResource('categories', CategoryController::class)->except('update');
        Route::patch('categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
        Route::apiResource('products', ProductController::class)->except('update');
        Route::patch('products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::apiResource('warehouses', WarehouseController::class)->except('update');
        Route::patch('warehouses/{warehouse}', [WarehouseController::class, 'update'])->name('warehouses.update');
        Route::prefix('inventory')->name('inventory.')->group(function (): void {
            Route::post('stock-in', [InventoryController::class, 'stockIn'])->name('stock-in');
            Route::post('stock-out', [InventoryController::class, 'stockOut'])->name('stock-out');
            Route::post('transfers', [InventoryController::class, 'transfer'])->name('transfers');
            Route::get('balances', [InventoryController::class, 'balances'])->name('balances');
            Route::get('movements', [InventoryController::class, 'movements'])->name('movements');
        });
        Route::apiResource('orders', OrderController::class)->only(['index', 'store', 'show']);
        Route::post('orders/{order}/confirm', [OrderController::class, 'confirm'])->name('orders.confirm');
        Route::post('orders/{order}/fulfill', [OrderController::class, 'fulfill'])->name('orders.fulfill');
        Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::get('users/{user}', [UserController::class, 'show'])->name('users.show');
        Route::patch('users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::put('users/{user}/roles', [UserController::class, 'syncRoles'])->name('users.roles.update');
        Route::apiResource('roles', RoleController::class)->except('show');
        Route::get('permissions', PermissionController::class)->name('permissions.index');
    });
});
