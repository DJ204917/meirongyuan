<?php
declare(strict_types=1);

namespace app\common\middleware;

use app\common\service\AdminIdentity;
use Closure;
use think\Request;
use think\Response;

final class AdminAuth
{
    public function __construct(private AdminIdentity $identity) {}

    public function handle(Request $request, Closure $next): Response
    {
        $request->withMiddleware(['admin' => $this->identity->identify($request)]);
        return $next($request);
    }
}

