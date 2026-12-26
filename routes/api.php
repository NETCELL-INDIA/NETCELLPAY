<?php
////////ApiPartner APis Controllers Start
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ApiPartner\ApiController;
use App\Http\Controllers\Users\RechargeController;
use App\Http\Controllers\Users\addMoneyController;
use App\Http\Controllers\Users\allUpiMoneyController;
use App\Http\Controllers\Users\YoupiPaymentController;
use App\Http\Middleware\ApiPartnerCheck;
use App\Http\Middleware\AppUserCheck;
////App APis Controllers Start
use App\Http\Controllers\AppV1\AuthController;
use App\Http\Controllers\AppV1\ReportsController;
use App\Http\Controllers\Users\WrongRechargeController;
use App\Http\Controllers\AppV1\ServicesController;
use App\Http\Controllers\AppV1\ParentController;
use App\Http\Controllers\AppV1\BillingController as AppBillingController;
use Illuminate\Support\Facades\Redirect;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/
Route::any('/all-upi-add-money/redirect-status', function (Request $post) {
    //return route('allUpiAddMoneyCheckStatus',$post->order_id);
    return Redirect::to(route('allUpiAddMoneyCheckStatus',$post->order_id));
})->name('ApiRedirectAllUpiGateway');

Route::any('add-money/callback-status',[addMoneyController::class,'AddMoneyCallback'])->name('AddMoneyCallback');
Route::any('all-upi-add-money/callback-status',[allUpiMoneyController::class,'AddMoneyCallback'])->name('AllUpiAddMoneyCallback');

// NETCELL-PG signs this body. It is not a browser session and must not share the add-money callbacks.
Route::post('/netcell-pg-webhook', [YoupiPaymentController::class, 'webhook'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:180,1')
    ->name('netcellPgWebhook');
Route::post('/youpi-webhook', [YoupiPaymentController::class, 'webhook'])
    ->withoutMiddleware('throttle:api')
    ->middleware('throttle:180,1')
    ->name('youpiWebhook');

Route::group(['middleware' => ApiPartnerCheck::class], function () {
    Route::get('/ApiPartner/V1/Recharge',[RechargeController::class,'rechargeCall']);
    Route::get('/ApiPartner/V1/RechargeStatus',[RechargeController::class,'getRechargeReciept']);
    Route::get('/ApiPartner/V1/RechargeComplaint',[RechargeController::class,'submitRechargeComplaint']);
    Route::get('/ApiPartner/V1/Balance',[ApiController::class,'checkBalance']);
    Route::get('/ApiPartner/V1/BillFetch',[ApiController::class,'billFetch']);
    Route::get('/ApiPartner/V1/BillPay',[ApiController::class,'billPay']);
    Route::get('/ApiPartner/V1/BillStatus',[RechargeController::class,'getRechargeReciept']);
});



Route::post('/v1/login',[AuthController::class,'LoginCheck']);
Route::post('/v1/login-otp',[AuthController::class,'checkLoginOtp']);
////Register Apis
Route::post('/v1/create-account',[AuthController::class,'sendOtpUserRegister']);
Route::post('/v1/create-account-otp',[AuthController::class,'verifyOtpUserRegister']);
///Reset Password Apis
Route::post('/v1/reset-password',[AuthController::class,'resetPassword']);
Route::post('/v1/forgot-password',[AuthController::class,'resetPassword']);
Route::post('/v1/reset-password-otp',[AuthController::class,'resetPasswordOtp']);

Route::group(['middleware' => AppUserCheck::class], function () {
    /////
    Route::post('/v1/home',[AuthController::class,'homeData']);
    Route::post('/v1/popup',[AuthController::class,'popupData']);
    // Android FCM token save aliases (app tries several paths after login)
    Route::post('/v1/save-fcm-token',[AuthController::class,'updateFcmToken']);
    Route::post('/v1/update-fcm-token',[AuthController::class,'updateFcmToken']);
    Route::post('/v1/store-fcm-token',[AuthController::class,'updateFcmToken']);
    Route::post('/v1/fcm-token',[AuthController::class,'updateFcmToken']);
    Route::post('/v1/android-token',[AuthController::class,'updateFcmToken']);
    Route::post('/v1/update-android-token',[AuthController::class,'updateFcmToken']);
    Route::post('/v1/save-token',[AuthController::class,'updateFcmToken']);
    Route::post('/v1/update-device',[AuthController::class,'updateFcmToken']);
    Route::post('/v1/device-token',[AuthController::class,'updateFcmToken']);
    Route::post('/v1/notifications',[AuthController::class,'notificationList']);
    Route::post('/v1/notifications/read',[AuthController::class,'notificationMarkRead']);
    Route::post('/v1/notifications/clear',[AuthController::class,'notificationClear']);
    Route::post('/v1/notifications/delete',[AuthController::class,'notificationDelete']);
    Route::get('/user/notification-preferences',[\App\Http\Controllers\AppV1\NotificationPreferenceController::class,'show']);
    Route::post('/user/notification-preferences',[\App\Http\Controllers\AppV1\NotificationPreferenceController::class,'update']);
    // Android app baseUrl is /api/v1/ — relative aliases keep Retrofit paths consistent
    Route::get('/v1/notification-preferences',[\App\Http\Controllers\AppV1\NotificationPreferenceController::class,'show']);
    Route::post('/v1/notification-preferences',[\App\Http\Controllers\AppV1\NotificationPreferenceController::class,'update']);
    Route::post('/v1/my-profile',[AuthController::class,'myProfile']);
    Route::post('/v1/profile',[AuthController::class,'myProfile']);
    Route::post('/v1/update-profile',[AuthController::class,'myProfile']);
    Route::post('/v1/my-commission',[AuthController::class,'myCommission']);
    Route::post('/v1/change-password',[AuthController::class,'myProfilePasswordChange']);
    Route::post('/v1/change-pin',[AuthController::class,'myProfilePinChange']);
    Route::post('/v1/generate-pin',[AuthController::class,'generatePin']);
    ///////
    Route::post('/v1/check-number',[RechargeController::class,'RechargeCheckMobile']);
    Route::post('/v1/check-roffer',[RechargeController::class,'RechargeCheckRofferFatch']);
    Route::post('/v1/check-view-plan',[RechargeController::class,'RechargeCheckPlanFatch']);
    Route::post('/v1/check-duplicate-recharge',[RechargeController::class,'checkDuplicateRecharge']);
    Route::post('/v1/run-recharge-api',[RechargeController::class,'rechargeCall']);
    Route::post('/v1/recharge-reciept',[RechargeController::class,'getRechargeReciept']);
    Route::post('/v1/dth-info',[RechargeController::class,'dthInfo']);
    Route::post('/v1/dth-plans',[RechargeController::class,'dthPlans']);
    Route::post('/v1/dth-heavy-refresh',[RechargeController::class,'dthHeavyRefresh']);
    Route::post('/v1/heavy-refresh',[RechargeController::class,'dthHeavyRefresh']);
    Route::post('/v1/dthheavyrefresh',[RechargeController::class,'dthHeavyRefresh']);
    Route::post('/v1/services-list',[ServicesController::class,'servicesList']);
    Route::post('/v1/service-providers',[ServicesController::class,'serviceProviders']);
    Route::post('/v1/bill-params',[ServicesController::class,'billParams']);
    Route::post('/v1/bill-fetch',[ServicesController::class,'billFetch']);
    Route::post('/v1/bill-pay',[ServicesController::class,'billPay']);
    Route::post('/v1/instant-add-money',[addMoneyController::class,'addMoneyRequestSubmit']);
    Route::post('/v1/instant-add-money-qr-code',[allUpiMoneyController::class,'addMoneyRequestSubmit']);
    Route::post('/v1/youpi/payments',[YoupiPaymentController::class,'createApi']);
    Route::post('/v1/youpi/payments/status',[YoupiPaymentController::class,'statusApi']);
    Route::post('/v1/netcell-pg/payments',[YoupiPaymentController::class,'createApi']);
    Route::post('/v1/netcell-pg/payments/status',[YoupiPaymentController::class,'statusApi']);
    // Manual UTR / payment request (Android Add Money → Submit Payment Request)
    Route::post('/v1/save-payment-request',[\App\Http\Controllers\AppV1\PaymentRequestController::class,'store']);
    Route::post('/v1/payment-request',[\App\Http\Controllers\AppV1\PaymentRequestController::class,'store']);
    Route::post('/v1/add-fund-request',[\App\Http\Controllers\AppV1\PaymentRequestController::class,'store']);
    Route::post('/v1/deposit-request',[\App\Http\Controllers\AppV1\PaymentRequestController::class,'store']);
    Route::post('/v1/send-complaint',[RechargeController::class,'submitRechargeComplaint']);
    Route::post('/v1/wrong-recharge',[WrongRechargeController::class,'store'])->middleware('throttle:6,1');
    ///////
    Route::post('/v1/recharge-reports',[ReportsController::class,'fetchAllRecharge']);
    Route::post('/v1/account-reports',[ReportsController::class,'fetchAllAccount']);
    Route::post('/v1/ledger-reports',[ReportsController::class,'fetchAllAccount']);
    Route::post('/v1/fund-reports',[ReportsController::class,'fetchAllFund']);
    Route::post('/v1/fund-receive-reports',[ReportsController::class,'fetchAllFund']);
    Route::post('/v1/payment-receipts',[AppBillingController::class,'receipts']);
    Route::post('/v1/payment-receipts/{id}/download',[AppBillingController::class,'receiptDownload'])->whereNumber('id');
    Route::post('/v1/gst-invoices/{id}/download',[AppBillingController::class,'invoiceDownload'])->whereNumber('id');
    Route::post('/v1/complaint-reports',[ReportsController::class,'fetchAllComplaints']);
    Route::post('/v1/complaint-thread',[\App\Http\Controllers\AppV1\ComplaintThreadController::class,'thread']);
    Route::post('/v1/complaint-reply',[\App\Http\Controllers\AppV1\ComplaintThreadController::class,'reply']);
    Route::post('/v1/complain-reports',[ReportsController::class,'fetchAllComplaints']);
    Route::post('/v1/fund-request-reports',[ReportsController::class,'fetchAllFundRequest']);
    Route::post('/v1/payment-request-reports',[ReportsController::class,'fetchAllFundRequest']);
    Route::post('/v1/bill-payment-reports',[ReportsController::class,'fetchAllBillPayment']);
    Route::post('/v1/money-transfer-reports',[ReportsController::class,'fetchAllMoneyTransfer']);
    Route::post('/v1/banking-reports',[ReportsController::class,'fetchAllBanking']);
    Route::post('/v1/daybook-reports',[ReportsController::class,'daybookReports']);
    Route::post('/v1/day-book-reports',[ReportsController::class,'daybookReports']);
    Route::post('/v1/summary-reports',[ReportsController::class,'daybookReports']);
    Route::post('/v1/profit-reports',[ReportsController::class,'daybookReports']);
    Route::post('/v1/login-history-reports',[AuthController::class,'loginHistoryReports']);
    Route::post('/v1/login-history',[AuthController::class,'loginHistoryReports']);
    Route::post('/v1/update-login-location',[AuthController::class,'updateLoginLocation']);
    Route::post('/v1/save-login-location',[AuthController::class,'updateLoginLocation']);
    Route::post('/v1/commission-slab',[AuthController::class,'myCommission']);
    Route::post('/v1/commission-slabs',[AuthController::class,'myCommission']);


    //////
    Route::post('/v1/user-list',[ParentController::class,'fetchAll']);
    Route::post('/v1/bank-list',[ParentController::class,'bankList']);
    Route::post('/v1/bank-details',[ParentController::class,'bankList']);
    Route::post('/v1/company-banks',[ParentController::class,'bankList']);
    Route::post('/v1/add-user',[ParentController::class,'userlistUpdate']);
    Route::post('/v1/fund-transfer',[ParentController::class,'fundUpdate']);
    Route::post('/v1/search-user-list',[ParentController::class,'userListSearchUser']);
    Route::post('/v1/search-user-list-name',[ParentController::class,'userListSearchUserName']);
    //////
});

// Khata is not inside the shared app group so a retailer cannot pass the
// general login check and then open another role's book. This route allows
// Master Distributor and Distributor, and answers 403 otherwise.
Route::post('/v1/khata',[ParentController::class,'khata']);
//Route::get('/ApiPartner/V1/Recharge',[RechargeController::class,'mobileIndex'])->middleware('api_partner_check');



// Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
//     return $request->user();
// });
