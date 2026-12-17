<?php
declare(strict_types=1);

namespace app\admin;

use app\common\http\ApiResponse;
use app\common\service\AdminIdentity;
use think\file\UploadedFile;
use think\facade\Db;
use think\Request;
use think\Response;

final class AdminController
{
    public function __construct(private AdminIdentity $identity,private AdminWorkspace $workspace,
        private AdminWrites $writes,private AdminOperations $operations,private \app\common\service\StoreReminders $reminders) {}

    public function page(): Response
    {
        return response(file_get_contents(root_path('public').'admin'.DIRECTORY_SEPARATOR.'index.html'))
            ->header(['Content-Type'=>'text/html; charset=utf-8','Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff',
                'Content-Security-Policy'=>"default-src 'self'; img-src 'self' https:; style-src 'self'; script-src 'self'; frame-ancestors 'none'; form-action 'none'; base-uri 'none'"]);
    }

    public function login(Request $request): Response
    {
        $input=AdminInput::body($request);
        $username=AdminInput::text($input['username'] ?? '',64,'账号',true);
        if (!is_string($input['password'] ?? null)) AdminScope::invalid('请输入密码');
        $audience=(string)$request->route('audience','a');
        $result=$this->identity->login($username,$input['password'],(string)$request->server('REMOTE_ADDR',''),$audience);
        if ($audience==='a' && ($input['web'] ?? false)===true) {
            $this->cookie($request,$result['token']);
            unset($result['token']);
        }
        return $this->json($request,$result);
    }

    public function logout(Request $request): Response
    {
        AdminInput::body($request);
        $this->identity->logout($request->middleware('admin')['token']);
        if ($request->route('audience','a')==='a') $this->cookie($request,'');
        return $this->json($request,[]);
    }

    public function session(Request $request): Response
    {
        return $this->json($request,$this->workspace->session($this->scope($request)));
    }

    public function listing(Request $request): Response
    {
        $scope=$this->scope($request);
        $resource=$this->resource($request);
        $params=$request->get();
        if ($resource==='reminder' && (int)($params['store_id'] ?? 0)) {
            $this->reminders->generate((int)$params['store_id'],new \DateTimeImmutable('today'));
        }
        $result=($params['form'] ?? '')==='1' ? $this->workspace->form($scope,$resource,$params)
            : $this->workspace->listing($scope,$resource,$params, web: true);
        return $this->json($request,$result);
    }

    public function save(Request $request): Response
    {
        return $this->json($request,$this->writes->save($this->scope($request),$this->resource($request),AdminInput::body($request)));
    }

    public function deleteProduct(Request $request): Response
    {
        return $this->json($request, $this->writes->deleteProduct($this->scope($request), AdminInput::body($request)));
    }

    public function uploadProductImage(Request $request): Response
    {
        $scope = $this->scope($request);
        $scope->require('product');
        $store = AdminInput::id($request->post('store_id'), true);
        if ($store) $scope->store($store);
        elseif (!$scope->boss()) AdminScope::denied();

        $image = $request->file('image');
        if (!$image instanceof UploadedFile || !$image->isValid() || $image->getSize() > 2 * 1024 * 1024) {
            AdminScope::invalid('请选择不超过 2 MB 的图片');
        }
        $info = @getimagesize($image->getPathname());
        $extension = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            default => AdminScope::invalid('图片格式须为 JPG、PNG 或 WebP'),
        };
        $filename = bin2hex(random_bytes(16)) . '.' . $extension;
        $image->move(root_path('public') . 'uploads/catalog', $filename);
        return $this->json($request, ['image' => '/uploads/catalog/' . $filename]);
    }

    public function uploadHomepageVideo(Request $request): Response
    {
        $scope = $this->scope($request);
        $scope->require('homepage');
        $store = AdminInput::id($request->post('store_id'), true);
        if ($store) $scope->store($store);
        elseif (!$scope->boss()) AdminScope::denied();

        $video = $request->file('video');
        if (!$video instanceof UploadedFile || !$video->isValid() || $video->getSize() > 20 * 1024 * 1024) {
            AdminScope::invalid('请选择不超过 20 MB 的 mp4 视频');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($video->getPathname());
        if ($mime !== 'video/mp4') AdminScope::invalid('视频格式须为 mp4');
        $filename = bin2hex(random_bytes(16)) . '.mp4';
        $video->move(root_path('public') . 'uploads/video', $filename);
        return $this->json($request, ['video' => '/uploads/video/' . $filename]);
    }

    public function resetHomepage(Request $request): Response
    {
        return $this->json($request, $this->writes->resetHomepage($this->scope($request), AdminInput::body($request)));
    }

    public function action(Request $request): Response
    {
        $action=(string)$request->route('operation');
        return $this->json($request,$this->operations->run($this->scope($request),$action,AdminInput::body($request)));
    }

    public function exportMembers(Request $request): Response
    {
        $scope=$this->scope($request);
        if (!$scope->boss() && !$scope->manager()) AdminScope::denied();
        $query=$this->workspace->query($scope,'member')->removeOption('field')->field('m.member_no,m.name,m.gender,m.birthday,m.visit_count,m.total_amount')
            ->order('m.id')->limit(5000);
        $stream=fopen('php://temp','w+b');
        fwrite($stream,"\xEF\xBB\xBF");
        fputcsv($stream,['会员号','姓名','性别','生日','到店次数','累计消费'],',','"','');
        foreach ($query->cursor() as $row) {
            fputcsv($stream,array_map(static function($value) {
                $text=(string)$value;
                return preg_match('/\A[\s]*[=+\-@]/u',$text) ? "'" . $text : $text;
            },array_values($row)),',','"','');
        }
        rewind($stream);
        $csv=stream_get_contents($stream);
        fclose($stream);
        return response($csv)->header(['Content-Type'=>'text/csv; charset=utf-8','Content-Disposition'=>'attachment; filename="members.csv"','Cache-Control'=>'no-store']);
    }

    public function importMembers(Request $request): Response
    {
        $input=AdminInput::body($request);
        $scope=$this->scope($request);
        if (!$scope->boss() && !$scope->manager()) AdminScope::denied();
        $rows=$input['rows'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows)<1 || count($rows)>100) AdminScope::invalid('每次可导入 1 至 100 行');
        $store=AdminInput::id($input['store_id'] ?? null);
        $scope->store($store);
        // 整批共享事务。任一行无效时回滚档案与操作日志。
        $count=Db::transaction(function() use($scope,$rows,$input,$store){
            foreach ($rows as $i=>$row) {
                if (!is_array($row)) AdminScope::invalid('导入行格式不正确');
                $this->writes->importMember($scope,$store,array_intersect_key($row,array_flip(['name','phone','gender','birthday','remark'])),
                    substr($input['request_id'],0,56).'-'.$i);
            }
            return count($rows);
        });
        return $this->json($request,['count'=>$count]);
    }

    private function resource(Request $request): string
    {
        $resource=(string)$request->route('resource');
        if (!isset(AdminCatalog::API[$resource])) AdminScope::denied();
        return $resource;
    }

    private function scope(Request $request): AdminScope { return new AdminScope($request->middleware('admin')); }

    private function json(Request $request,array $result): Response
    {
        return ApiResponse::json($result,requestId:$request->middleware('validated_request_id'))->header(['Cache-Control'=>'no-store']);
    }

    private function cookie(Request $request,string $value): void
    {
        setcookie(AdminIdentity::COOKIE,$value,['expires'=>$value==='' ? time()-3600 : 0,'path'=>'/api/a/',
            'httponly'=>true,'samesite'=>'Strict','secure'=>$request->isSsl()]);
    }
}

