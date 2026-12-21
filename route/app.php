<?php
declare(strict_types=1);

use app\controller\api\v1\AccountController;
use app\controller\api\v1\AuthController;
use app\controller\api\v1\PaymentController;
use app\controller\api\v1\ServiceController;
use app\controller\Portal;
use app\controller\Install;
use app\controller\AdminPortal;
use app\controller\api\admin\AdminAuthController;
use app\controller\api\admin\AdminController;
use app\controller\api\admin\AdminPaymentController;
use app\middleware\BearerAuth;
use app\middleware\AdminAuth;
use think\facade\Route;

Route::get('install', [Install::class, 'index']);
Route::post('install/test-connection', [Install::class, 'testConnection']);
Route::post('install/complete', [Install::class, 'complete']);
Route::get('portal', [Portal::class, 'index']);
Route::get('services/aigc-check', [\app\controller\ServicesPortal::class, 'aigcCheck']);
Route::get('services/reduce-aigc', [\app\controller\ServicesPortal::class, 'reduceAigc']);
Route::get('services/paper-rewrite', [\app\controller\ServicesPortal::class, 'rewritePaper']);
Route::get('admin', [AdminPortal::class, 'index']);
Route::get('think', static function () {
    return '智检学术 AIGC 开放平台';
});

Route::post('api/admin/auth/login', [AdminAuthController::class, 'login']);
Route::post('api/payment/alipay/notify', [\app\controller\api\payment\AlipayNotifyController::class, '__invoke']);
Route::post('api/payment/wechat/notify', [\app\controller\api\payment\WechatNotifyController::class, '__invoke']);

Route::group('api/admin', static function () {
    Route::post('auth/logout', [AdminAuthController::class, 'logout']);
    Route::get('me', [AdminAuthController::class, 'me']);
    Route::get('dashboard', [AdminController::class, 'dashboard']);
    Route::get('users', [AdminController::class, 'users']);
    Route::patch('users/:id', [AdminController::class, 'updateUser'])->pattern(['id' => '\\d+']);
    Route::get('orders', [AdminController::class, 'orders']);
    Route::get('prices', [AdminController::class, 'prices']);
    Route::patch('prices/:id', [AdminController::class, 'updatePrice'])->pattern(['id' => '\\d+']);
    Route::get('packages', [AdminController::class, 'packages']);
    Route::post('packages', [AdminController::class, 'savePackage']);
    Route::patch('packages/:id', [AdminController::class, 'savePackage'])->pattern(['id' => '\\d+']);
    Route::get('payment/providers', [AdminPaymentController::class, 'providers']);
    Route::patch('payment/providers/:provider', [AdminPaymentController::class, 'save'])->pattern(['provider' => 'alipay|wechat']);
    Route::get('upstream', [AdminController::class, 'upstream']);
    Route::patch('upstream', [AdminController::class, 'updateUpstream']);
    Route::post('upstream/test', [AdminController::class, 'testUpstream']);
    Route::get('marketing', [AdminController::class, 'marketing']);
    Route::patch('marketing', [AdminController::class, 'updateMarketing']);
    Route::get('signin-config', [AdminController::class, 'signinConfig']);
    Route::patch('signin-config', [AdminController::class, 'updateSigninConfig']);
    Route::get('signins', [AdminController::class, 'signins']);
    Route::get('cards', [AdminController::class, 'cards']);
    Route::post('cards', [AdminController::class, 'createCards']);
    Route::get('audit-logs', [AdminController::class, 'auditLogs']);
})->middleware(AdminAuth::class);

Route::group('api/v1', static function () {
    Route::post('auth/register', [AuthController::class, 'register']);
    Route::post('auth/login', [AuthController::class, 'login']);

    Route::group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('me', [AccountController::class, 'me']);
        Route::get('usage', [AccountController::class, 'usage']);
        Route::get('wallet', [AccountController::class, 'wallet']);
        Route::get('packages', [AccountController::class, 'packages']);
        Route::get('payment-methods', [PaymentController::class, 'methods']);
        Route::post('payment/recharge', [PaymentController::class, 'createRecharge']);
        Route::get('payment/orders/:orderNo', [PaymentController::class, 'orderStatus']);
        Route::get('recharge-orders', [AccountController::class, 'rechargeOrders']);
        Route::get('referral', [AccountController::class, 'referral']);
        Route::post('signin', [AccountController::class, 'signin']);
        Route::get('signins', [AccountController::class, 'signins']);
        Route::post('redeem-card', [AccountController::class, 'redeemCard']);
        Route::post('services/aigc/check', [ServiceController::class, 'aigcCheck']);
        Route::post('services/aigc/check/upload', [ServiceController::class, 'aigcCheckUpload']);
        Route::post('services/aigc/reduce', [ServiceController::class, 'reduceAigc']);
        Route::post('services/aigc/reduce/upload', [ServiceController::class, 'reduceAigcUpload']);
        Route::post('services/paper/rewrite', [ServiceController::class, 'rewritePaper']);
        Route::post('services/paper/rewrite/upload', [ServiceController::class, 'rewritePaperUpload']);
    })->middleware(BearerAuth::class);
});
