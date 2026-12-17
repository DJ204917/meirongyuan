<?php
declare(strict_types=1);

namespace app\customer\controller;

use app\common\http\ApiError;
use think\facade\Db;
use think\Request;

trait StoreSelection
{
    private function selectedStore(Request $request): int
    {
        $value=$request->get('store_id');
        if ($value===null || $value==='0') return 0;
        if (!is_string($value) || !preg_match('/\A[1-9]\d{0,9}\z/',$value)
            || !Db::name('sys_store')->where(['id'=>$value,'status'=>1])->count()) {
            throw new ApiError(400,1001,'请选择营业中的门店');
        }
        return (int)$value;
    }
}
