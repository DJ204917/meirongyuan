<?php
declare(strict_types=1);

use app\api\controller\Health;
use app\api\controller\PaymentNotify;
use app\admin\AdminCatalog;
use app\admin\AdminController;
use app\common\middleware\AdminAuth;
use app\common\middleware\CustomerAuth;
use app\customer\controller\Catalog;
use app\customer\controller\Home;
use app\customer\controller\Login;
use app\customer\controller\Member;
use app\customer\controller\Order;
use app\customer\controller\FaceScan;
use app\store\StoreController;
use think\facade\Route;

// 多应用插件先解析 /api，余下路径在这里显式分发给业务模块。
Route::get('health$', [Health::class, 'index']);
Route::get('ready$', [Health::class, 'ready']);
Route::get('c/home$', [Home::class, 'index']);
Route::post('c/login$', [Login::class, 'wechat']);
Route::post('c/login/sms$', [Login::class, 'sendCode']);
Route::post('c/login/phone$', [Login::class, 'phone']);
Route::get('c/member/profile$', [Member::class, 'profile'])->middleware(CustomerAuth::class);
Route::post('c/member/profile$', [Member::class, 'saveProfile'])->middleware(CustomerAuth::class);
Route::get('c/member/cards$', [Member::class, 'cards'])->middleware(CustomerAuth::class);
Route::get('c/member/coupons$', [Member::class, 'coupons'])->middleware(CustomerAuth::class);
Route::post('c/member/phone$', [Member::class, 'bindPhone'])->middleware(CustomerAuth::class);
Route::post('c/member/recharge$', [Member::class, 'recharge'])->middleware(CustomerAuth::class);
Route::post('c/face-scans$', [FaceScan::class, 'submit'])->middleware(CustomerAuth::class);
Route::get('c/face-tasks/:id$', [FaceScan::class, 'task'])->middleware(CustomerAuth::class);
Route::get('c/member/consumption$', [Member::class, 'consumption'])->middleware(CustomerAuth::class);
Route::get('c/member/scans$', [Member::class, 'scans'])->middleware(CustomerAuth::class);
Route::get('c/member/scans/:id$', [Member::class, 'scans'])->middleware(CustomerAuth::class);
Route::delete('c/member/scans/:id$', [Member::class, 'deleteScan'])->middleware(CustomerAuth::class);
Route::get('c/member/scan-appointment$', [Member::class, 'scanAppointment'])->middleware(CustomerAuth::class);
Route::get('c/member/benefit$', [Member::class, 'benefit'])->middleware(CustomerAuth::class);
Route::post('c/member/card-purchase$', [Member::class, 'purchaseCard'])->middleware(CustomerAuth::class);
Route::post('c/member/card-use$', [Member::class, 'cardUse'])->middleware(CustomerAuth::class);
Route::get('c/member/visit-appointment$', [Member::class, 'visitAppointment'])->middleware(CustomerAuth::class);
Route::post('c/member/visit-appointment$', [Member::class, 'bookVisitAppointment'])->middleware(CustomerAuth::class);
Route::delete('c/member/visit-appointment/:id$', [Member::class, 'cancelVisitAppointment'])->middleware(CustomerAuth::class);
Route::get('c/messages$', [Member::class, 'messages'])->middleware(CustomerAuth::class);
Route::post('c/messages/:id/read$', [Member::class, 'readMessage'])->middleware(CustomerAuth::class);
Route::post('c/member/scan-appointment$', [Member::class, 'bookScanAppointment'])->middleware(CustomerAuth::class);
Route::delete('c/member/scan-appointment/:id$', [Member::class, 'cancelScanAppointment'])->middleware(CustomerAuth::class);
Route::get('c/points/goods$', [Member::class, 'mall'])->middleware(CustomerAuth::class);
Route::post('c/points/exchange$', [Member::class, 'exchange'])->middleware(CustomerAuth::class);
Route::get('c/categories$', [Catalog::class, 'categories'])->middleware(CustomerAuth::class);
Route::get('c/projects/:id/steps$', [Catalog::class, 'steps'])->middleware(CustomerAuth::class);
Route::get('c/projects/:id$', [Catalog::class, 'detail'])->middleware(CustomerAuth::class);
Route::post('pay/wechat/notify$', [PaymentNotify::class, 'wechat']);
Route::get('c/stores$', [Order::class, 'stores'])->middleware(CustomerAuth::class);
Route::post('c/order/quote$', [Order::class, 'quote'])->middleware(CustomerAuth::class);
Route::post('c/order$', [Order::class, 'create'])->middleware(CustomerAuth::class);
Route::get('c/orders$', [Order::class, 'list'])->middleware(CustomerAuth::class);
Route::get('c/order/:no$', [Order::class, 'detail'])->middleware(CustomerAuth::class);
Route::post('c/order/:no/pay$', [Order::class, 'pay'])->middleware(CustomerAuth::class);
Route::post('c/order/:no/payment-status$', [Order::class, 'sync'])->middleware(CustomerAuth::class);
Route::post('c/order/:no/credential$', [Order::class, 'credential'])->middleware(CustomerAuth::class);
Route::post('c/order/:no/refund$', [Order::class, 'refund'])->middleware(CustomerAuth::class);

Route::get('console$', [AdminController::class, 'page']);
Route::post('a/login$', [AdminController::class, 'login']);
Route::get('a/session$', [AdminController::class, 'session'])->middleware(AdminAuth::class);
Route::post('a/logout$', [AdminController::class, 'logout'])->middleware(AdminAuth::class);
foreach (AdminCatalog::API as $resource => $path) {
    Route::get("a/$path" . '$', [AdminController::class,'listing'])->append(['resource'=>$resource])->middleware(AdminAuth::class);
}
foreach (['homepage'=>'project/homepage','store'=>'store','staff'=>'staff','category'=>'category','project'=>'project','steps'=>'project/steps',
    'product'=>'product','step-product'=>'product/steps','recommend'=>'recommend','script'=>'script',
    'member'=>'member','goods'=>'point/goods','settings'=>'store/settings'] as $resource=>$path) {
    Route::post("a/$path/save" . '$',[AdminController::class,'save'])->append(['resource'=>$resource])->middleware(AdminAuth::class);
}
Route::post('a/product/delete$', [AdminController::class, 'deleteProduct'])->middleware(AdminAuth::class);
Route::post('a/product/image$', [AdminController::class, 'uploadProductImage'])->middleware(AdminAuth::class);
Route::post('a/homepage/video$', [AdminController::class, 'uploadHomepageVideo'])->middleware(AdminAuth::class);
Route::post('a/project/homepage/reset$', [AdminController::class, 'resetHomepage'])->middleware(AdminAuth::class);
foreach (['settle'=>'order/settle','verify'=>'order/verify','refund'=>'order/refund','card'=>'card/open','recharge'=>'card/recharge','member-recharge'=>'member/recharge',
    'adjust'=>'card/adjust','points'=>'point/adjust','done'=>'remind/done','notify'=>'remind/notify','redeem'=>'point/redeem'] as $operation=>$path) {
    Route::post("a/$path" . '$',[AdminController::class,'action'])->append(['operation'=>$operation])->middleware(AdminAuth::class);
}
Route::get('a/member/export$', [AdminController::class,'exportMembers'])->middleware(AdminAuth::class);
Route::post('a/member/import$', [AdminController::class,'importMembers'])->middleware(AdminAuth::class);

Route::post('s/login$', [AdminController::class,'login'])->append(['audience'=>'s']);
Route::get('s/session$', [AdminController::class,'session'])->append(['audience'=>'s'])->middleware(AdminAuth::class);
Route::post('s/logout$', [AdminController::class,'logout'])->append(['audience'=>'s'])->middleware(AdminAuth::class);
Route::get('s/workbench$', [StoreController::class,'workbench'])->append(['audience'=>'s'])->middleware(AdminAuth::class);
Route::post('s/members/:id/recharge$', [StoreController::class,'memberRecharge'])->append(['audience'=>'s'])->middleware(AdminAuth::class);
Route::post('s/verify/parse$', [StoreController::class,'parse'])->append(['audience'=>'s'])->middleware(AdminAuth::class);
Route::post('s/verify/card-use$', [StoreController::class,'cardUse'])->append(['audience'=>'s'])->middleware(AdminAuth::class);
Route::post('s/order/create$', [StoreController::class,'createOrder'])->append(['audience'=>'s'])->middleware(AdminAuth::class);
Route::get('s/catalog$', [StoreController::class,'catalog'])->append(['audience'=>'s'])->middleware(AdminAuth::class);
foreach (['members'=>'member','members/:id'=>'member','reminders'=>'reminder','orders'=>'order','dashboard'=>'report',
    'consumption'=>'consume','cards'=>'cards','scans'=>'scan','config/category'=>'category','config/store'=>'store','config/staff'=>'staff','config/goods'=>'goods','config/settings'=>'settings','config/project'=>'project',
    'config/product'=>'product','config/steps'=>'steps','config/step-product'=>'step-product',
    'config/recommend'=>'recommend','config/script'=>'script'] as $path=>$resource) {
    Route::get("s/$path" . '$',[StoreController::class,'listing'])->append(['resource'=>$resource,'audience'=>'s'])->middleware(AdminAuth::class);
}
foreach (['verify'=>'verify','order/settle'=>'settle','reminders/:id/done'=>'done','reminders/:id/notify'=>'notify'] as $path=>$operation) {
    Route::post("s/$path" . '$',[StoreController::class,'action'])->append(['operation'=>$operation,'audience'=>'s'])->middleware(AdminAuth::class);
}
foreach (['category','store','staff','goods','settings','project','product','steps','step-product','recommend','script'] as $resource) {
    Route::post("s/config/$resource" . '$',[StoreController::class,'configSave'])->append(['resource'=>$resource,'audience'=>'s'])->middleware(AdminAuth::class);
}
