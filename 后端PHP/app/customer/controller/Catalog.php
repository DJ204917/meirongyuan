<?php
declare(strict_types=1);

namespace app\customer\controller;

use app\common\http\ApiError;
use app\common\http\ApiResponse;
use app\common\service\CatalogService;
use think\Request;
use think\Response;

final class Catalog
{
    use StoreSelection;

    public function categories(Request $request, CatalogService $catalog): Response
    {
        $top = $request->get('top');
        if (!in_array($top, ['face', 'body'], true)) {
            throw new ApiError(400, 1001, '请选择面部或身体护理分类');
        }
        return $this->reply($catalog->categories($top,$this->selectedStore($request)));
    }

    public function detail(Request $request, CatalogService $catalog): Response
    {
        return $this->reply($catalog->detail($this->id($request->route('id'), '项目编号'),$this->selectedStore($request)));
    }

    public function steps(Request $request, CatalogService $catalog): Response
    {
        $step = $this->id($request->get('step', '1'), '工序序号');
        $items = $request->get('items', '');
        if (!is_string($items) || strlen($items) > 4096) {
            throw new ApiError(400, 1001, '已选产品格式不正确');
        }
        $productIds = $items === '' ? [] : array_map(fn ($id) => $this->id($id, '已选产品编号'), explode(',', $items));
        $candidate = $request->get('product_id', '');
        $scan = $request->get('scan_id', '');
        if ($scan !== '' && (!is_string($scan) || !preg_match('/\A[1-9][0-9]{0,19}\z/', $scan)
            || (strlen($scan) === 20 && strcmp($scan, '18446744073709551615') > 0))) {
            throw new ApiError(400, 1001, '面诊记录编号格式不正确');
        }
        return $this->reply($catalog->step(
            $this->id($request->route('id'), '项目编号'), $step, $productIds,
            $candidate === '' ? null : $this->id($candidate, '本步产品编号'),
            $scan, $request->middleware('member_id'),$this->selectedStore($request)
        ));
    }

    private function id(mixed $value, string $label): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $value)
            || (int) $value > 4294967295) {
            throw new ApiError(400, 1001, $label . '格式不正确');
        }
        return (int) $value;
    }

    private function reply(array $data): Response
    {
        return ApiResponse::json($data)->header(['Cache-Control' => 'no-store']);
    }
}
