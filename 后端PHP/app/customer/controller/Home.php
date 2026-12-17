<?php
declare(strict_types=1);

namespace app\customer\controller;

use app\common\http\ApiResponse;
use app\common\service\HomeService;
use think\Response;

final class Home
{
    use StoreSelection;

    /** P01 首页接口，返回公开配置及上架的一级分类。 */
    public function index(\think\Request $request): Response
    {
        return ApiResponse::json((new HomeService())->getHome($this->selectedStore($request)));
    }
}
