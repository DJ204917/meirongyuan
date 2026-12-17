<?php
declare(strict_types=1);

use app\common\service\AdminIdentity;
use app\common\library\CustomerSessions;
use think\facade\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = new think\App();
$app->initialize();
if (PHP_SAPI !== 'cli' || config('database.connections.mysql.hostname') !== '127.0.0.1'
    || !preg_match('/_(dev|test)$/', config('database.connections.mysql.database'))
    || config('customer.redis_host') !== '127.0.0.1') {
    throw new RuntimeException('此测试只能使用本机开发环境');
}

function callApi(string $path, int $expected, ?array $input = null, array $headers = [], bool $multipart = false, string $method = ''): array
{
    $request = curl_init('http://127.0.0.1:8000' . $path);
    $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 8];
    if ($method !== '') $options[CURLOPT_CUSTOMREQUEST] = $method;
    if ($input !== null) {
        $options[CURLOPT_POST] = true;
        if ($multipart) {
            $options[CURLOPT_POSTFIELDS] = $input;
        } else {
            $headers[] = 'Content-Type: application/json';
            $input['request_id'] ??= 'channels_' . bin2hex(random_bytes(12));
            $options[CURLOPT_POSTFIELDS] = json_encode($input, JSON_THROW_ON_ERROR);
        }
    }
    $options[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($request, $options);
    $raw = curl_exec($request);
    $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    $length = curl_getinfo($request, CURLINFO_HEADER_SIZE);
    $body = $raw === false ? [] : json_decode(substr($raw, $length), true);
    if ($status !== $expected || ($expected === 200 && is_array($body) && ($body['code'] ?? null) !== 0)) {
        throw new RuntimeException("$path 预期 HTTP {$expected}，实际 {$status}，业务码 " . ($body['code'] ?? '无') . ' ' . ($body['msg'] ?? ''));
    }
    return [$body['data'] ?? [], $raw === false ? '' : substr($raw, 0, $length)];
}

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$stores = array_map('intval', Db::name('sys_store')->where('status', 1)->order('id')->column('id'));
$store = $stores[0] ?? throw new RuntimeException('缺少开发环境门店');
$fixtureIds = [];
$sharedProducts = [];
$uploadedPhoto = null;
$tokens = [];
$password = bin2hex(random_bytes(16));
$staff = [];
$temporaryStore = $memberId = $accountId = $customerKey = null;
$hqHomeConfigBackup = null;
$extraMembers = [];
try {
    foreach (['boss', 'manager', 'front', 'beautician'] as $role) {
        $username = 'channels_' . bin2hex(random_bytes(8));
        $id = Db::name('sys_user')->insertGetId([
            'name' => '渠道联调测试', 'username' => $username, 'role' => $role,
            'store_id' => $store, 'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ]);
        $fixtureIds[] = $id;
        Db::name('sys_user_store')->insert(['user_id' => $id, 'store_id' => $store]);
        $staff[$role] = ['username' => $username, 'password' => $password];
    }

    callApi('/api/c/home', 200);
    [$home] = callApi('/api/c/home?s=/api/a/session', 200);
    check(isset($home['brand_name']), '查询参数不得改变应用路由');
    callApi('/api.php/c/home', 404);
    callApi('/index.php/api/c/home', 404);
    callApi('/api/console', 200);
    callApi('/admin/app.js', 200);
    callApi('/api/c/member/profile', 401);
    callApi('/api/s/session', 401);
    callApi('/api/a/session', 401);

    [, $cookieHeaders] = callApi('/api/a/login', 200, $staff['boss'] + ['web' => true]);
    check(preg_match('/Set-Cookie:\s+tk_admin=([a-f0-9]{64});[^\r\n]*path=\/api\/a\/;[^\r\n]*HttpOnly[^\r\n]*SameSite=Strict/i', $cookieHeaders, $match) === 1, '后台 Cookie 范围或属性不正确');
    $tokens[] = $match[1];
    $webHeader = ['Cookie: tk_admin=' . $match[1]];
    [$admin] = callApi('/api/a/session', 200, headers: $webHeader);
    check($admin['user']['role'] === 'boss', '后台登录角色不正确');
    foreach ($admin['api'] as $path) {
        callApi('/api/a/' . $path, 200, headers: $webHeader);
    }
    callApi('/api/a/logout', 403, [], $webHeader);

    foreach (['manager','front','beautician'] as $role) {
        [$session] = callApi('/api/s/login', 200, $staff[$role] + ['web' => true]);
        $token = $session['token'];
        $tokens[] = $token;
        $authorization = ['Authorization: Bearer ' . $token];
        [$identity] = callApi('/api/s/session', 200, headers: $authorization);
        check($identity['user']['role'] === $role, '门店登录角色不正确');
        [$workbench] = callApi('/api/s/workbench', 200, headers: $authorization);
        check((int) $workbench['store']['id'] === $store, '工作台门店范围不正确');
        callApi('/api/s/members?kw=' . rawurlencode('渠道联调测试'), 200, headers: $authorization);
        callApi('/api/s/catalog', 200, headers: $authorization);
        callApi('/api/a/session', 403, headers: $authorization);
        callApi('/api/c/member/profile', 401, headers: $authorization);
        if (isset($stores[1])) callApi('/api/s/workbench?store_id=' . $stores[1], 403, headers: $authorization);
        callApi('/api/s/config/settings', $role === 'manager' ? 200 : 403, headers: $authorization);
        callApi('/api/s/dashboard', $role === 'front' ? 403 : 200, headers: $authorization);
        callApi('/api/s/dashboard?all=1',403,headers:$authorization);
        callApi('/api/s/config/store',$role==='manager' ? 200 : 403,headers:$authorization);
        callApi('/api/s/config/staff?form=1',$role==='manager' ? 200 : 403,headers:$authorization);
        callApi('/api/s/reminders?view=pending',200,headers:$authorization);
        callApi('/api/s/logout', 200, [], $authorization);
        callApi('/api/s/session', 401, headers: $authorization);
    }
    callApi('/api/a/login', 401, $staff['front']);
    callApi('/api/s/session', 403, headers: ['Authorization: Bearer ' . $tokens[0]]);
    callApi('/api/s/session', 401, headers: $webHeader);

    $temporaryStore = Db::name('sys_store')->insertGetId([
        'name' => '渠道联调临时门店', 'store_code' => 'test_' . bin2hex(random_bytes(8)),
    ]);
    [$managerSession, $managerCookie] = callApi('/api/a/login', 200, $staff['manager'] + ['web' => true]);
    check(preg_match('/Set-Cookie:\s+tk_admin=([a-f0-9]{64})/i', $managerCookie, $match) === 1, '未获得店长后台会话');
    $tokens[] = $match[1];
    $managerHeaders = ['Cookie: tk_admin=' . $match[1], 'X-CSRF-Token: ' . $managerSession['csrf']];
    $bossHeaders = [...$webHeader, 'X-CSRF-Token: ' . $admin['csrf']];
    $staffForm = '/api/a/staff/list?form=1&store_id=' . $store;
    $staffSave = '/api/a/staff/save';
    [$bossForm] = callApi($staffForm, 200, headers: $bossHeaders);
    [$managerForm] = callApi($staffForm, 200, headers: $managerHeaders);
    check(array_keys($bossForm['fields']['role'][2]) === ['manager', 'front', 'beautician'], '老板新增员工角色错误');
    check(array_keys($managerForm['fields']['role'][2]) === ['front', 'beautician'], '店长新增员工角色错误');
    check(!isset($managerForm['fields']['store_id']) && !isset($managerForm['fields']['store_ids']), '店长不可分配门店授权');
    [$bossDetail] = callApi('/api/a/staff/list?view=staff-role&id=' . $fixtureIds[0], 200, headers: $bossHeaders);
    check(!isset($bossDetail['fields']['role']), '已有老板的角色应仅展示在账号详情');
    $newStaff = static fn (string $role): array => [
        'username' => 'channels_' . bin2hex(random_bytes(8)), 'name' => '员工权限联调', 'password' => 'Test1234', 'role' => $role,
    ];
    callApi($staffSave, 400, ['store_id' => $store, 'fields' => $newStaff('boss')], $bossHeaders);
    foreach (['boss', 'manager'] as $role) {
        callApi($staffSave, 400, ['store_id' => $store, 'fields' => $newStaff($role)], $managerHeaders);
    }
    callApi($staffSave, 403, ['store_id' => $temporaryStore, 'fields' => $newStaff('front')], $managerHeaders);
    [$newManager] = callApi($staffSave, 200, ['store_id' => $store, 'fields' => $newStaff('manager')], $bossHeaders);
    $fixtureIds[] = $newManager['id'];
    callApi($staffSave, 403, ['id' => $newManager['id'], 'fields' => ['status' => 0]], $managerHeaders);
    foreach (['front', 'beautician'] as $role) {
        [$created] = callApi($staffSave, 200, ['store_id' => $store, 'fields' => $newStaff($role)], $managerHeaders);
        $fixtureIds[] = $created['id'];
        [$detail] = callApi('/api/a/staff/list?id=' . $created['id'], 200, headers: $managerHeaders);
        check($detail['record']['role'] === $role, '员工角色保存错误');
        callApi($staffSave, 400, ['id' => $created['id'], 'fields' => ['role' => 'manager']], $managerHeaders);
        callApi($staffSave, 200, ['id' => $created['id'], 'fields' => ['status' => 0]], $managerHeaders);
    }
    [$crossStore] = callApi($staffSave, 200, [
        'store_id' => $store, 'fields' => $newStaff('front') + ['store_ids' => [$store, $temporaryStore]],
    ], $bossHeaders);
    $fixtureIds[] = $crossStore['id'];
    [$visiting] = callApi($staffSave, 200, [
        'store_id' => $temporaryStore, 'fields' => $newStaff('beautician') + ['store_ids' => [$store]],
    ], $bossHeaders);
    $fixtureIds[] = $visiting['id'];
    [$outside] = callApi($staffSave, 200, ['store_id'=>$temporaryStore,'fields'=>$newStaff('front')], $bossHeaders);
    $fixtureIds[] = $outside['id'];
    $staffList = '/api/a/staff/list?view=staff&store_id=' . $store;
    [$roster] = callApi($staffList . '&q=' . rawurlencode('员工权限联调'), 200, headers: $managerHeaders);
    $visible = array_column($roster['rows'], null, 'id');
    check(isset($visible[$crossStore['id']], $visible[$visiting['id']])
        && !isset($visible[$newManager['id']]) && !isset($visible[$outside['id']]), '店长员工列表范围不正确');
    foreach ([$crossStore, $visiting] as $employee) {
        [$readonly] = callApi($staffList . '&id=' . $employee['id'], 200, headers: $managerHeaders);
        check($readonly['fields'] === [] && $readonly['record']['read_only']
            && $readonly['record']['store_ids'] === [$store] && (int)$readonly['record']['store_id'] !== (int)$temporaryStore,
            '跨店员工应只读且隐藏外店授权');
        callApi($staffSave, 403, ['store_id'=>$store, 'id'=>$employee['id'], 'fields'=>['password'=>'Test1234']], $managerHeaders);
    }
    callApi('/api/a/staff/list?id=' . $outside['id'], 403, headers: $managerHeaders);
    callApi($staffSave, 403, ['id' => $crossStore['id'], 'fields' => ['status' => 0]], $managerHeaders);
    echo "通过：员工角色选项、允许新增及启停、越权角色和跨店账号拦截\n";

    check($admin['menu']['门店管理'] === ['store','store-staff'] && !isset($admin['pages']['store-info']), '门店信息菜单重复');
    check($admin['menu']['数据看板'] === ['report'] && $admin['pages']['report'][0] === '营业额'
        && !array_intersect(['sales','visits','new-members','card-assets'],array_keys($admin['pages'])), '数据看板应只保留一个入口');
    check($admin['menu']['产品配置'] === ['product'] && in_array('step-product', $admin['menu']['项目配置'], true), '产品配置菜单归属错误');
    check($admin['menu']['项目配置'] === ['homepage','category', 'project', 'steps', 'step-product'], '项目配置菜单错误');
    $homePath = '/api/a/project/homepage';
    $hqHomeConfigBackup = Db::name('sys_config')->where('store_id', 0)->whereLike('config_key', 'home_%')->order('id')->select()->toArray();
    [$hqHome] = callApi($homePath, 200, headers: $bossHeaders);
    check($hqHome['mode'] === 'headquarters' && (int) $hqHome['store_id'] === 0 && count($hqHome['rows']) === 3
        && array_column($hqHome['rows'], 'kind') === ['banner', 'category', 'category']
        && $hqHome['rows'][1]['top'] === 'face' && $hqHome['rows'][2]['top'] === 'body'
        && array_keys($hqHome['columns']) === ['position', 'image', 'video', 'name'], '总部首页默认配置读取错误');
    callApi($homePath, 400, headers: $managerHeaders);
    callApi($homePath . '/save', 400, ['id' => -1, 'fields' => ['product_id' => $hqHome['rows'][1]['id']]], $bossHeaders);
    $hqFaceId = (int) $hqHome['rows'][1]['id'];
    $hqBannerSubtitle = $hqHome['rows'][0]['subtitle'];
    $hqCardBefore = Db::name('sys_config')->where(['store_id' => 0, 'config_key' => 'home_card_' . $hqFaceId])->find();
    callApi($homePath . '/save', 200, ['id' => 0, 'fields' => ['subtitle' => '总部横幅副标题']], $bossHeaders);
    callApi($homePath . '/save', 200, ['id' => $hqFaceId, 'fields' => ['subtitle' => '总部入口简介']], $bossHeaders);
    [$hqEditedHome] = callApi('/api/c/home', 200);
    check($hqEditedHome['banner']['subtitle'] === '总部横幅副标题' && $hqEditedHome['categories'][0]['subtitle'] === '总部入口简介',
        '总部默认横幅与轮播屏保存未下发顾客首页');
    callApi($homePath . '/save', 200, ['id' => 0, 'fields' => ['subtitle' => $hqBannerSubtitle]], $bossHeaders);
    Db::name('sys_config')->where(['store_id' => 0, 'config_key' => 'home_card_' . $hqFaceId])->delete();
    if ($hqCardBefore) Db::name('sys_config')->insert($hqCardBefore);
    [$initialHome] = callApi($homePath . '?store_id=' . $temporaryStore, 200, headers: $bossHeaders);
    check($initialHome['mode'] === 'store' && (int) $initialHome['store_id'] === (int) $temporaryStore && count($initialHome['rows']) === 11
        && $initialHome['rows'][0]['inherited'] === true && $initialHome['rows'][1]['inherited'] === true
        && $initialHome['rows'][1]['overridden'] === ['name' => false, 'image' => false, 'subtitle' => false, 'video' => false]
        && $initialHome['rows'][2]['top'] === 'body', '门店首页配置初始状态或继承标记错误');
    $editHome = ['id'=>$initialHome['rows'][1]['id'], 'fields'=>['name'=>'本店面部护理','image'=>'/assets/photos/body.jpg','subtitle'=>'本店面部入口简介']];
    callApi($homePath . '/save',403,$editHome,$managerHeaders);
    callApi($homePath . '/save',403,$editHome+['store_id'=>$temporaryStore],$managerHeaders);
    callApi($homePath . '/save',200,$editHome+['store_id'=>$temporaryStore],$bossHeaders);
    callApi($homePath . '/save',200,['store_id'=>$temporaryStore,'id'=>0,'fields'=>['name'=>'本店横幅','image'=>'/assets/photos/face.jpg']],$bossHeaders);
    [$editedHome] = callApi('/api/c/home?store_id=' . $temporaryStore,200);
    [$headOffice] = callApi('/api/c/home',200);
    check($editedHome['categories'][0]['name']==='本店面部护理' && $editedHome['categories'][0]['cover_img']==='/assets/photos/body.jpg'
        && $editedHome['categories'][0]['subtitle']==='本店面部入口简介'
        && $editedHome['banner']['title']==='本店横幅' && $editedHome['banner']['image']==='/assets/photos/face.jpg'
        && $headOffice===$home, '首页图文、简介覆盖或跨店隔离错误');
    [$editedRows] = callApi($homePath . '?store_id=' . $temporaryStore, 200, headers: $bossHeaders);
    check($editedRows['rows'][0]['customized']===true && $editedRows['rows'][0]['inherited']===false
        && $editedRows['rows'][0]['overridden']===['name'=>true,'image'=>true,'subtitle'=>false,'video'=>false]
        && $editedRows['rows'][1]['customized']===true
        && $editedRows['rows'][1]['overridden']===['name'=>true,'image'=>true,'subtitle'=>true,'video'=>false]
        && $editedRows['rows'][2]['inherited']===true, '门店首页覆盖状态标记错误');
    [$storeHomeRows] = callApi($homePath . '?store_id=' . $temporaryStore, 200, headers: $bossHeaders);
    check(array_keys($storeHomeRows['columns']) === ['position','image','video','name']
        && $storeHomeRows['rows'][0]['video'] === '/assets/video/promo.mp4'
        && $storeHomeRows['rows'][0]['inherited'] === false, '门店首页配置列或默认视频错误');
    echo "通过  总部默认首页配置读取与保存、总部范围拒绝推荐位、门店范围与覆盖标记\n";
    echo "通过  首页卡片、横幅、简介覆盖、门店隔离与店长范围校验\n";
    [$products] = callApi('/api/a/product/list', 200, headers: $bossHeaders);
    check(array_keys($products['columns']) === ['name', 'image', 'unit_price', 'duration_min', 'skin_types', 'efficacy', 'status'], '产品列表字段错误');
    $existingPhoto = '/assets/photos/clean-gentle.jpg';
    callApi($existingPhoto, 200);
    $imageFixture = new CURLFile(dirname(__DIR__) . '/public' . $existingPhoto, 'image/jpeg');
    callApi('/api/a/product/image', 403, ['store_id' => $temporaryStore, 'image' => $imageFixture], $managerHeaders, true);
    [$uploaded] = callApi('/api/a/product/image', 200, ['image' => $imageFixture], $bossHeaders, true);
    check(preg_match('~\A/uploads/catalog/[a-f0-9]{32}\.jpg\z~', $uploaded['image']) === 1, '上传图片路径格式错误');
    $uploadedPhoto = dirname(__DIR__) . '/public' . $uploaded['image'];
    [, $imageHeaders] = callApi($uploaded['image'], 200);
    check(stripos($imageHeaders, 'Content-Type: image/jpeg') !== false && is_file($uploadedPhoto), '上传产品图片无法访问');
    callApi($homePath . '/save', 200, ['store_id'=>$temporaryStore,'id'=>0,'fields'=>['image'=>$uploaded['image']]], $bossHeaders);
    [$homePreview] = callApi($homePath . '?store_id=' . $temporaryStore, 200, headers: $bossHeaders);
    [$customerHome] = callApi('/api/c/home?store_id=' . $temporaryStore, 200);
    check($homePreview['rows'][0]['image'] === $uploaded['image'] && $customerHome['banner']['image'] === $uploaded['image']
        && $customerHome['banner']['title'] === '本店横幅', '首页上传图片未同步或覆盖标题');
    check(($homePreview['rows'][0]['video'] ?? '') === '/assets/video/promo.mp4', '横幅行应回读默认宣传视频');
    callApi($homePath . '/save', 400, ['store_id'=>$temporaryStore,'id'=>0,'fields'=>['video'=>'/assets/video/promo.jpg']], $bossHeaders);
    callApi($homePath . '/save', 200, ['store_id'=>$temporaryStore,'id'=>0,'fields'=>['video'=>'/assets/video/promo.mp4','subtitle'=>'焕新季到店礼']], $bossHeaders);
    [$videoHome] = callApi('/api/c/home?store_id=' . $temporaryStore, 200);
    check($videoHome['banner']['video'] === '/assets/video/promo.mp4' && $videoHome['banner']['subtitle'] === '焕新季到店礼'
        && $videoHome['banner']['title'] === '本店横幅', '首页视频或副标题保存错误');
    callApi('/api/a/store/settings/save', 200, ['store_id'=>$temporaryStore,'fields'=>['banner_video'=>''],
        'request_id'=>'setvid_' . bin2hex(random_bytes(12))], $bossHeaders);
    [$clearedHome] = callApi('/api/c/home?store_id=' . $temporaryStore, 200);
    check(($clearedHome['banner']['video'] ?? '') === '', '设置页清空视频应同步 home_banner');
    callApi('/api/a/store/settings/save', 200, ['store_id'=>$temporaryStore,'fields'=>['banner_video'=>'/assets/video/promo.mp4'],
        'request_id'=>'setvid_' . bin2hex(random_bytes(12))], $bossHeaders);
    [$restoredHome] = callApi('/api/c/home?store_id=' . $temporaryStore, 200);
    check($restoredHome['banner']['video'] === '/assets/video/promo.mp4', '设置页视频应同步 home_banner');
    $faceCardId = $storeHomeRows['rows'][1]['id'];
    callApi($homePath . '/save', 400, ['store_id'=>$temporaryStore,'id'=>$faceCardId,'fields'=>['video'=>'/assets/video/promo.jpg']], $bossHeaders);
    callApi($homePath . '/save', 200, ['store_id'=>$temporaryStore,'id'=>$faceCardId,'fields'=>['video'=>'/assets/video/promo.mp4']], $bossHeaders);
    [$cardHome] = callApi('/api/c/home?store_id=' . $temporaryStore, 200);
    check(($cardHome['categories'][0]['video'] ?? '') === '/assets/video/promo.mp4', '入口宣传视频应随顾客首页下发');
    [$cardRows] = callApi($homePath . '?store_id=' . $temporaryStore, 200, headers: $bossHeaders);
    check($cardRows['rows'][1]['video'] === '/assets/video/promo.mp4' && $cardRows['rows'][2]['video'] === '', '后台入口行视频回读错误');
    callApi($homePath . '/save', 200, ['store_id'=>$temporaryStore,'id'=>$faceCardId,'fields'=>['video'=>'']], $bossHeaders);
    [$cardCleared] = callApi('/api/c/home?store_id=' . $temporaryStore, 200);
    check(($cardCleared['categories'][0]['video'] ?? '') === '', '入口视频清空后应回落图片');
    echo "通过  护理入口宣传视频保存、顾客首页下发、非 mp4 拒绝与清空回落\n";
    callApi($homePath . '/save', 200, ['store_id'=>$temporaryStore,'id'=>$faceCardId,'fields'=>['subtitle'=>'']], $bossHeaders);
    [$subtitleCleared] = callApi('/api/c/home?store_id=' . $temporaryStore, 200);
    check(($subtitleCleared['categories'][0]['subtitle'] ?? '') === ''
        && $subtitleCleared['categories'][0]['description'] === '基础保养与问题肌调理', '入口简介清空后应回落分类简介');
    $homeRows = $homePath . '?store_id=' . $temporaryStore;
    callApi($homePath . '/reset', 403, ['store_id'=>$temporaryStore,'id'=>$faceCardId], $managerHeaders);
    callApi($homePath . '/reset', 400, ['store_id'=>$temporaryStore,'id'=>-1], $bossHeaders);
    callApi($homePath . '/reset', 400, ['id'=>0], $bossHeaders);
    callApi($homePath . '/reset', 403, ['store_id'=>$temporaryStore,'id'=>999999], $bossHeaders);
    callApi($homePath . '/reset', 200, ['store_id'=>$temporaryStore,'id'=>$faceCardId], $bossHeaders);
    [$resetFaceHome] = callApi('/api/c/home?store_id=' . $temporaryStore, 200);
    check($resetFaceHome['categories'][0]['name'] === '面部护理'
        && ($resetFaceHome['categories'][0]['cover_img'] ?? null) === null
        && ($resetFaceHome['categories'][0]['subtitle'] ?? '') === '', '恢复跟随总部后入口卡片应回落总部与分类默认');
    [$resetFaceRows] = callApi($homeRows, 200, headers: $bossHeaders);
    check($resetFaceRows['rows'][1]['inherited'] === true && $resetFaceRows['rows'][1]['customized'] === false
        && $resetFaceRows['rows'][1]['overridden'] === ['name'=>false,'image'=>false,'subtitle'=>false,'video'=>false],
        '恢复后入口覆盖标记应清空');
    $resetManagerCred = $newStaff('manager');
    [$resetManager] = callApi($staffSave, 200, ['store_id'=>$temporaryStore,'fields'=>$resetManagerCred], $bossHeaders);
    $fixtureIds[] = $resetManager['id'];
    [$rmSession, $rmCookie] = callApi('/api/a/login', 200, $resetManagerCred + ['web' => true]);
    check(preg_match('/Set-Cookie:\s+tk_admin=([a-f0-9]{64})/i', $rmCookie, $rmMatch) === 1, '未获得恢复测试店长会话');
    $tokens[] = $rmMatch[1];
    $resetManagerHeaders = ['Cookie: tk_admin=' . $rmMatch[1], 'X-CSRF-Token: ' . $rmSession['csrf']];
    callApi($homePath . '/reset', 200, ['store_id'=>$temporaryStore,'id'=>0], $resetManagerHeaders);
    [$resetBannerHome] = callApi('/api/c/home?store_id=' . $temporaryStore, 200);
    check($resetBannerHome['banner'] === $home['banner'], '恢复横幅跟随总部后应回落总部默认');
    [$resetBannerRows] = callApi($homeRows, 200, headers: $bossHeaders);
    check($resetBannerRows['rows'][1]['inherited'] === true
        && $resetBannerRows['rows'][0]['inherited'] === true && $resetBannerRows['rows'][0]['customized'] === false,
        '恢复横幅覆盖标记应清空');
    echo "通过  入口简介清空回落、恢复跟随总部（门店/横幅/卡片）、店长限本店与参数校验\n";
    [$slotRows] = callApi($homePath . '?store_id=' . $temporaryStore, 200, headers: $bossHeaders);
    check(count($slotRows['rows']) === 11 && $slotRows['rows'][3]['kind'] === 'feature' && $slotRows['rows'][3]['name'] === '未配置'
        && $slotRows['rows'][7]['kind'] === 'team' && $slotRows['rows'][7]['position'] === '店长', '首页配置应含 4 推荐位与 4 团队槽');
    [$onSale] = callApi('/api/a/product/list', 200, headers: $bossHeaders);
    $featureProduct = null;
    foreach ($onSale['rows'] as $row) if ((int) $row['status'] === 1) { $featureProduct = $row; break; }
    check($featureProduct !== null, '缺少上架产品供推荐位测试');
    callApi($homePath . '/save', 200, ['store_id'=>$temporaryStore,'id'=>-1,'fields'=>['product_id'=>$featureProduct['id'],'image'=>'/assets/photos/body.jpg']], $bossHeaders);
    [$slotHome] = callApi('/api/c/home?store_id=' . $temporaryStore, 200);
    check(count($slotHome['features']) === 1 && (int) $slotHome['features'][0]['product_id'] === (int) $featureProduct['id']
        && $slotHome['features'][0]['image'] === '/assets/photos/body.jpg' && isset($slotHome['features'][0]['project_id']), '推荐位保存与顾客首页下发错误');
    [$tempManager] = callApi($staffSave, 200, ['store_id'=>$temporaryStore,'fields'=>$newStaff('manager')], $bossHeaders);
    $fixtureIds[] = $tempManager['id'];
    callApi($homePath . '/save', 200, ['store_id'=>$temporaryStore,'id'=>-5,'fields'=>['user_id'=>$tempManager['id'],'intro'=>'联调店长简介']], $bossHeaders);
    callApi($homePath . '/save', 400, ['store_id'=>$temporaryStore,'id'=>-6,'fields'=>['user_id'=>$tempManager['id']]], $bossHeaders);
    callApi($homePath . '/save', 200, ['store_id'=>$temporaryStore,'id'=>-6,'fields'=>['user_id'=>$outside['id']]], $bossHeaders);
    callApi($homePath . '/save', 400, ['store_id'=>$temporaryStore,'id'=>-7,'fields'=>['user_id'=>$visiting['id'],'intro'=>str_repeat('字', 41)]], $bossHeaders);
    callApi($homePath . '/save', 403, ['store_id'=>$temporaryStore,'id'=>-1,'fields'=>['product_id'=>$featureProduct['id']]], $managerHeaders);
    [$teamHome] = callApi('/api/c/home?store_id=' . $temporaryStore, 200);
    check(count($teamHome['team']) === 2 && $teamHome['team'][0]['intro'] === '联调店长简介'
        && $teamHome['team'][1]['role'] === 'front' && $teamHome['team'][1]['intro'] === '到店接待与结算安排', '团队槽角色过滤或简介下发错误');
    callApi($homePath . '/save', 200, ['store_id'=>$temporaryStore,'id'=>-1,'fields'=>['product_id'=>'']], $bossHeaders);
    [$slotCleared] = callApi('/api/c/home?store_id=' . $temporaryStore, 200);
    check($slotCleared['features'] === [], '清空推荐位后顾客首页应隐藏');
    echo "通过  首页推荐位与门店团队：槽位保存、角色/门店过滤、简介限长与清空回落\n";
    $promoFile = dirname(__DIR__) . '/public/assets/video/promo.mp4';
    $videoFixture = new CURLFile($promoFile, 'video/mp4');
    callApi('/api/a/homepage/video', 403, ['store_id'=>$temporaryStore,'video'=>$videoFixture], $managerHeaders, true);
    [$uploadedVideo] = callApi('/api/a/homepage/video', 200, ['video'=>$videoFixture], $bossHeaders, true);
    check(preg_match('~\A/uploads/video/[a-f0-9]{32}\.mp4\z~', $uploadedVideo['video']) === 1, '上传视频路径格式错误');
    $uploadedVideoFile = dirname(__DIR__) . '/public' . $uploadedVideo['video'];
    [, $videoHeaders] = callApi($uploadedVideo['video'], 200);
    check(stripos($videoHeaders, 'Content-Type: video/mp4') !== false && is_file($uploadedVideoFile), '上传宣传视频无法访问');
    callApi('/api/a/homepage/video', 400, ['video'=>$imageFixture], $bossHeaders, true);
    $oversize = sys_get_temp_dir() . '/oversize-promo.mp4';
    $sink = fopen($oversize, 'wb');
    for ($copy = 0; $copy < 2; $copy++) {
        $source = fopen($promoFile, 'rb');
        while (!feof($source)) fwrite($sink, fread($source, 1 << 20));
        fclose($source);
    }
    fclose($sink);
    callApi('/api/a/homepage/video', 400, ['video'=>new CURLFile($oversize, 'video/mp4')], $bossHeaders, true);
    unlink($oversize);
    unlink($uploadedVideoFile);
    echo "通过  首页宣传视频保存回读、设置单源同步、mp4 上传与非 mp4/超 20MB 拒绝\n";
    $fields = ['name' => '产品配置联调', 'image' => $uploaded['image'], 'unit_price' => '12.50', 'duration_min' => 15, 'skin_types' => 'dry,mixed', 'efficacy' => 'hydration,firming', 'status' => 1];
    [$shared] = callApi('/api/a/product/save', 200, ['fields' => $fields], $bossHeaders);
    $sharedProducts[] = $shared['id'];
    $detailPath = '/api/a/product/list?id=' . $shared['id'];
    [$edited] = callApi($detailPath, 200, headers: $bossHeaders);
    check(str_starts_with($edited['record']['product_code'], 'prod-') && $edited['record']['image'] === $uploaded['image']
        && $edited['record']['efficacy'] === 'hydration,firming', '产品编码、图片或功效特性保存错误');
    $localFields = ['name' => '门店改名', 'image' => $existingPhoto, 'unit_price' => '8.20', 'duration_min' => 20, 'skin_types' => 'oily', 'status' => 0];
    callApi('/api/a/product/save', 200, ['id' => $shared['id'], 'store_id' => $store, 'fields' => $localFields], $managerHeaders);
    [$edited] = callApi($detailPath . '&store_id=' . $store, 200, headers: $managerHeaders);
    foreach ($localFields as $field => $value) {
        check((string) $edited['record'][$field] === (string) $value, '门店产品字段保存错误 ' . $field);
    }
    $delete = ['id' => $shared['id'], 'store_id' => $store, 'request_id' => 'product_' . bin2hex(random_bytes(12))];
    callApi('/api/a/product/delete', 200, $delete, $managerHeaders);
    callApi('/api/a/product/delete', 200, $delete, $managerHeaders);
    callApi($detailPath . '&store_id=' . $store, 403, headers: $managerHeaders);
    [$hidden] = callApi('/api/a/product/list?store_id=' . $store . '&q=' . rawurlencode($localFields['name']), 200, headers: $managerHeaders);
    check($hidden['rows'] === [], '已删除的门店产品仍在列表');
    callApi($detailPath . '&store_id=' . $temporaryStore, 200, headers: $bossHeaders);
    callApi('/api/a/product/save', 403, ['id' => $shared['id'], 'store_id' => $store, 'fields' => ['status' => 1]], $managerHeaders);
    callApi('/api/a/product/delete', 200, ['id' => $shared['id']], $bossHeaders);
    callApi($detailPath . '&store_id=' . $temporaryStore, 403, headers: $bossHeaders);
    [$local] = callApi('/api/a/product/save', 200, ['store_id' => $temporaryStore, 'fields' => $fields], $bossHeaders);
    callApi('/api/a/product/delete', 403, ['id' => $local['id']], $bossHeaders);
    callApi('/api/a/product/delete', 200, ['id' => $local['id'], 'store_id' => $temporaryStore], $bossHeaders);
    echo "通过：产品菜单、图片上传与访问、产品编辑、总部与门店删除范围\n";

    $memberId = Db::name('member')->insertGetId(['name' => '渠道联调会员', 'member_no' => 'test' . bin2hex(random_bytes(8))]);
    $accountId = Db::name('point_account')->insertGetId(['member_id' => $memberId, 'balance' => 1000]);
    $customerToken = bin2hex(random_bytes(32));
    $customerKey = 'c:token:' . hash('sha256', $customerToken);
    $app->make(CustomerSessions::class)->redis()->setex($customerKey, 120, (string) $memberId);
    $customerHeaders = ['Authorization: Bearer ' . $customerToken];
    callApi('/api/a/session', 401, headers: $customerHeaders);
    callApi('/api/s/session', 401, headers: $customerHeaders);

    [$login] = callApi('/api/s/login', 200, $staff['boss']);
    $tokens[] = $login['token'];
    $storeHeaders = ['Authorization: Bearer ' . $login['token']];
    $args = '?store_id=' . $temporaryStore;
    [$catalog] = callApi('/api/s/catalog' . $args, 200, headers: $storeHeaders);
    $project = $catalog['projects'][0];
    foreach (['store','category','project','steps','product','step-product','recommend','script','goods','staff','settings'] as $key) {
        [$config]=callApi('/api/s/config/'.$key.$args,200,headers:$storeHeaders);
        check((int)$config['store']['id']===(int)$temporaryStore,'配置中心门店归属错误');
        if (!in_array($key,['store','settings'],true)) {
            [$form]=callApi('/api/s/config/'.$key.$args.'&form=1',200,headers:$storeHeaders);
            check(!empty($form['fields']),'未返回新增表单 '.$key);
        }
    }
    $saveConfig=static function(string $resource,array $fields,?int $id=null) use($temporaryStore,$storeHeaders): array {
        return callApi('/api/s/config/'.$resource,200,['store_id'=>$temporaryStore,'fields'=>$fields,'id'=>$id],$storeHeaders)[0];
    };
    $saveConfig('settings',['banner_title'=>'联调门店横幅','show_duration'=>0,'card_times'=>6,'card_days'=>30,'card_project'=>$project['id']]);
    [$home]=callApi('/api/c/home'.$args,200);
    check(!$home['show_duration'] && $home['banner']['title']==='联调门店横幅','首页配置未生效');
    [$other]=callApi('/api/c/home?store_id='.$store,200);
    check(($other['banner']['title'] ?? '')!=='联调门店横幅','配置串店');
    $saveConfig('project',['name'=>'测试店专属护理'],(int)$project['id']);
    [$search]=callApi('/api/s/config/project'.$args.'&q='.rawurlencode('测试店专属护理'),200,headers:$storeHeaders);
    check(count($search['rows'])===1 && $search['rows'][0]['name']==='测试店专属护理','无法找到门店重命名的项目');
    $saveConfig('store',['business_hours'=>'10:00-19:30']);
    [$info]=callApi('/api/s/config/store'.$args,200,headers:$storeHeaders);
    check($info['record']['business_hours']==='10:00-19:30','未保存营业时间');
    $product=$saveConfig('product',['product_code'=>'test_'.bin2hex(random_bytes(6)),'name'=>'门店专属产品','unit_price'=>'7.12','status'=>1]);
    $saveConfig('product',['unit_price'=>'7.23'],(int)$product['id']);
    callApi('/api/s/config/product?store_id='.$store.'&id='.$product['id'],403,headers:$storeHeaders);
    [$details]=callApi('/api/s/catalog'.$args.'&id='.$project['id'],200,headers:$storeHeaders);
    $firstStep=$details['steps'][0]['id'];
    $link=$saveConfig('step-product',['step_id'=>$firstStep,'product_id'=>$product['id'],'sort'=>900,'is_default'=>0]);
    callApi('/api/a/product/delete',400,['id'=>$product['id'],'store_id'=>$temporaryStore],$bossHeaders);
    $saveConfig('recommend',['step_id'=>$firstStep,'product_id'=>$product['id'],'rule_type'=>1,'match_key'=>'dry','weight'=>80]);
    [$configured]=callApi('/api/c/projects/'.$project['id'].'/steps'.$args.'&step=1',200,headers:$customerHeaders);
    $prices=array_column($configured['products'],'price','id');
    check(($prices[$product['id']] ?? '')==='7.23' && !$configured['step']['show_duration'],'顾客选配未应用门店设置');
    [$globalStep]=callApi('/api/c/projects/'.$project['id'].'/steps?step=1',200,headers:$customerHeaders);
    check(!in_array($product['id'],array_column($globalStep['products'],'id')),'全局选配混入门店商品');
    $saveConfig('step-product',['status'=>0],(int)$link['id']);
    callApi('/api/a/product/delete',400,['id'=>$product['id'],'store_id'=>$temporaryStore],$bossHeaders);
    $saveConfig('settings',['show_duration'=>1]);
    $filter = $args . '&project_id=' . $project['id'];
    $webSteps = '/api/a/project/steps';
    [$stepList] = callApi($webSteps . $filter, 200, headers: $bossHeaders);
    $first = $stepList['rows'][0];
    check((int) $first['id'] === (int) $firstStep && $first['project_name'] === '测试店专属护理'
        && $first['customer_step_no'] === 1, '工序筛选、门店项目名称或顾客序号错误');
    [$options] = callApi('/api/a/product/steps' . $filter . '&q=' . rawurlencode('门店专属产品'), 200, headers: $bossHeaders);
    check(count($options['rows']) === 1 && $options['rows'][0]['step_name'] === $first['name']
        && $options['rows'][0]['product_name'] === '门店专属产品', '步骤产品应可搜索名称并显示工序名');
    [$append] = callApi($webSteps . '/save', 200, ['store_id'=>$temporaryStore,
        'fields'=>['project_id'=>$project['id'], 'name'=>'新建工序', 'status'=>0]], $bossHeaders);
    [$newStep] = callApi($webSteps . $filter . '&id=' . $append['id'], 200, headers: $bossHeaders);
    check($newStep['record']['customer_step_no'] === null && (int) $newStep['record']['sort'] > (int) $first['sort'],
        '新增下架工序不应占序号，默认排序应靠后');
    $newFirst = $stepList['rows'][1];
    callApi($webSteps . '/save', 200, ['store_id'=>$temporaryStore, 'id'=>$firstStep,
        'fields'=>['sort'=>999998, 'show_duration'=>0]], $bossHeaders);
    [$reordered] = callApi($webSteps . $filter, 200, headers: $bossHeaders);
    [$customerDetail] = callApi('/api/c/projects/' . $project['id'] . $args, 200, headers: $customerHeaders);
    check($reordered['rows'][0]['id'] === $newFirst['id'] && $customerDetail['steps'][0]['id'] === (int) $newFirst['id']
        && !$customerDetail['project']['show_duration'] && $customerDetail['steps'][0]['show_duration'],
        '后台工序顺序与顾客序号不一致，或单步隐藏错误影响其他工序');
    callApi($webSteps . '/save', 200, ['store_id'=>$temporaryStore, 'id'=>$firstStep,
        'fields'=>['sort'=>$first['sort'], 'show_duration'=>$first['show_duration']]], $bossHeaders);
    echo "通过：项目筛选与显示名、工序排序与自动编号、时长显示规则\n";
    $reminderId=Db::name('reminder')->insertGetId(['store_id'=>$temporaryStore,'member_id'=>$memberId,'ref_date'=>date('Y-m-d'),'content'=>'联调跟进']);
    [$pending]=callApi('/api/s/reminders'.$args.'&view=pending',200,headers:$storeHeaders);
    check(count($pending['rows'])===1,'跟进列表不正确');
    callApi('/api/s/reminders/'.$reminderId.'/done',200,['store_id'=>$temporaryStore,'status'=>1,'note'=>'接受预约'],$storeHeaders);
    check(Db::name('reminder')->where('id',$reminderId)->value('result_note')==='接受预约','跟进备注未保存');
    echo "通过：S10 全部配置入口、新增产品与步骤关联、价格回显、跨店隔离、跟进备注\n";

    $items = $chosen = [];
    for ($index = 1; $index <= $project['step_count']; $index++) {
        [$step] = callApi('/api/s/catalog' . $args . '&id=' . $project['id'] . '&step=' . $index . '&items=' . implode(',', $chosen),
            200, headers: $storeHeaders);
        $chosen[] = $step['products'][0]['id'];
        $items[] = ['step_id' => $step['step']['id'], 'product_id' => $step['products'][0]['id']];
    }
    $payload = ['project_id' => $project['id'], 'store_id' => $temporaryStore, 'member_id' => $memberId, 'items' => $items];
    [$quote] = callApi('/api/s/order/create', 200, $payload + ['quote_only' => true], $storeHeaders);
    [$order] = callApi('/api/s/order/create', 200, $payload + ['quote_id' => $quote['quote_id']], $storeHeaders);
    $saved = Db::name('order')->where('order_no', $order['order_no'])->find();
    check((int) $saved['source'] === 2 && (int) $saved['operator_id'] === (int) $admin['user']['id'], '门店订单来源和员工记录不匹配');
    [$parsed] = callApi('/api/s/verify/parse', 200, ['store_id' => $temporaryStore, 'code' => $order['verify_code']], $storeHeaders);
    check($parsed['matched_credential'] && count($parsed['orders']) === 1, '核销码未解析到原订单');
    $operation = ['store_id' => $temporaryStore, 'id' => $saved['id'], 'credential' => $order['verify_code']];
    callApi('/api/s/order/settle', 200, $operation, $storeHeaders);
    [$cashBoard] = callApi('/api/s/dashboard'.$args.'&range=today',200,headers:$storeHeaders);
    check((float)$cashBoard['report']['metrics']['revenue']===(float)$saved['pay_amount']
        && (int)$cashBoard['report']['metrics']['orders']===1,'登记已收现金须当日计入营业额与单数');
    callApi('/api/s/verify', 200, $operation, $storeHeaders);
    callApi('/api/s/verify', 409, $operation, $storeHeaders);
    [$week]=callApi('/api/s/reminders'.$args.'&view=pending',200,headers:$storeHeaders);
    check(!$week['rows'] && $week['week']['contacted']==1 && $week['week']['visits']==1,'本周到店人数统计有误');
    [$today]=callApi('/api/s/consumption'.$args.'&view=today',200,headers:$storeHeaders);
    check($today['total']==1,'当日核销笔数错误');
    [$dashboard]=callApi('/api/s/dashboard'.$args.'&range=today',200,headers:$storeHeaders);
    check(count($dashboard['report']['trend'])===6 && $dashboard['report']['metrics']['orders']==1
        && $dashboard['report']['metrics']['revenue']===$cashBoard['report']['metrics']['revenue'],'看板统计错误（现金单核销不得重复计入）');
    $paidAt = Db::name('order')->where('id',$saved['id'])->value('pay_at');
    Db::name('order')->where('id',$saved['id'])->update(['pay_at'=>date('Y-m-d H:i:s',strtotime('-1 day'))]);
    [$shiftBoard]=callApi('/api/s/dashboard'.$args.'&range=today',200,headers:$storeHeaders);
    [$priorBoard]=callApi('/api/s/dashboard'.$args.'&from='.date('Y-m-d',strtotime('-1 day')).'&to='.date('Y-m-d',strtotime('-1 day')),200,headers:$storeHeaders);
    check((float)$shiftBoard['report']['metrics']['revenue']===0.0 && (int)$shiftBoard['report']['metrics']['orders']===0
        && (float)$priorBoard['report']['metrics']['revenue']===(float)$saved['pay_amount'],'现金单归属日须随登记日而非核销日');
    Db::name('order')->where('id',$saved['id'])->update(['pay_at'=>$paidAt]);
    [$combined]=callApi('/api/s/dashboard'.$args.'&range=month&all=1',200,headers:$storeHeaders);
    check($combined['store']['id']===0,'老板合并看板不可用');
    [$customerOrder] = callApi('/api/c/order/' . $order['order_no'], 200, headers: $customerHeaders);
    [$consumption] = callApi('/api/c/member/consumption', 200, headers: $customerHeaders);
    check((int) $customerOrder['status'] === 2 && count($consumption['items']) === 1, '顾客端未同步门店核销结果');
    callApi('/api/c/member/cards', 200, headers: $customerHeaders);
    $scanId = Db::name('face_scan')->insertGetId(['member_id' => $memberId, 'store_id' => $temporaryStore,
        'project_id' => $project['id'], 'status' => 1, 'skin_type' => 'normal', 'image_path' => 'private/test-fixture.jpg']);
    [$detail]=callApi('/api/s/members/'.$memberId.$args,200,headers:$storeHeaders);
    check($detail['scan']['id']==$scanId && count($detail['history'])===1,'会员档案缺少面诊或流水');
    [$scans] = callApi('/api/c/member/scans', 200, headers: $customerHeaders);
    [$scan] = callApi('/api/c/member/scans/' . $scanId, 200, headers: $customerHeaders);
    check(count($scans['reports']) === 1 && !array_key_exists('image_path', $scan['report']), '顾客面诊记录不得暴露原图路径');
    callApi('/api/c/member/scans/' . $scanId, 401);
    $faceRequest = ['request_id'=>'face_' . bin2hex(random_bytes(8)),
        'project_id'=>(string)$project['id'], 'store_id'=>(string)$temporaryStore];
    callApi('/api/c/face-scans',400,$faceRequest,$customerHeaders,true);
    if (!(new \app\common\library\FaceModelClient())->configured()) {
        callApi('/api/c/face-scans',503,$faceRequest+['consent'=>'1','consent_version'=>'face-analysis-v3'],$customerHeaders,true);
        callApi('/api/c/face-scans',400,$faceRequest+['consent'=>'1','consent_version'=>'face-analysis-v2'],$customerHeaders,true);
    }
    callApi('/api/c/face-tasks/'.bin2hex(random_bytes(16)),404,headers:$customerHeaders);
    echo "通过：面诊须单独同意（旧版同意失效），未配置不上传，未找到的任务不返回报告\n";

    check(array_key_exists('water', $scans['reports'][0]) && array_key_exists('issues', $scans['reports'][0]), '面诊列表须带水分与问题项严重度');
    [$appointment] = callApi('/api/c/member/scan-appointment', 200, headers: $customerHeaders);
    check($appointment['appointment'] === null && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $appointment['suggested_date']), '无预约时须返回建议日期');
    $bookRequest = ['store_id' => (string)$temporaryStore, 'request_id' => 'appt_' . bin2hex(random_bytes(8))];
    [$booked] = callApi('/api/c/member/scan-appointment', 200, $bookRequest, $customerHeaders);
    [$bookedAgain] = callApi('/api/c/member/scan-appointment', 200, $bookRequest, $customerHeaders);
    check($booked['appointment']['id'] === $bookedAgain['appointment']['id'], '预约请求号须幂等');
    callApi('/api/c/member/scan-appointment', 409, ['store_id' => (string)$temporaryStore, 'request_id' => 'appt_' . bin2hex(random_bytes(8))], $customerHeaders);
    Db::name('scan_appointment')->where('id', $booked['appointment']['id'])->update(['due_date' => date('Y-m-d')]);
    [$due] = callApi('/api/c/member/scan-appointment', 200, headers: $customerHeaders);
    check($due['appointment']['due'] === true, '到期预约须标记 due');
    callApi('/api/c/member/scan-appointment/' . $booked['appointment']['id'], 200, null, $customerHeaders, false, 'DELETE');
    [$cancelled] = callApi('/api/c/member/scan-appointment', 200, headers: $customerHeaders);
    check($cancelled['appointment'] === null, '取消后不得残留有效预约');
    $scanId2 = Db::name('face_scan')->insertGetId(['member_id' => $memberId, 'store_id' => $temporaryStore,
        'project_id' => $project['id'], 'status' => 1, 'skin_type' => 'dry', 'metrics_json' => '{"water_pct":42,"collagen_level":3,"texture_level":2}',
        'issue_json' => '[{"key":"pore","name":"毛孔","confidence":0.71}]']);
    [$withSeverity] = callApi('/api/c/member/scans/' . $scanId2, 200, headers: $customerHeaders);
    check($withSeverity['report']['issues'][0]['severity'] === '重度' && $withSeverity['report']['metrics']['water_pct'] === 42, '严重度须按 0.2/0.4/0.7 阈值换算');
    Db::name('face_scan')->where('id', $scanId2)->update(['issue_json' => '[{"key":"redness","name":"红血丝","confidence":0.15}]']);
    [$withMinor] = callApi('/api/c/member/scans/' . $scanId2, 200, headers: $customerHeaders);
    check($withMinor['report']['issues'][0]['severity'] === '轻微', '置信度低于 0.2 须换算为轻微');
    callApi('/api/c/member/scans/' . $scanId2, 200, null, $customerHeaders, false, 'DELETE');
    callApi('/api/c/member/scans/' . $scanId2, 404, headers: $customerHeaders);
    echo "通过：预约幂等/单条有效/到期标记/取消，报告删除与严重度换算\n";

    $storeFields = ['store_id' => $temporaryStore, 'fields' => ['point_mall_enabled' => 1]];
    callApi('/api/a/store/settings/save', 200, $storeFields, [...$webHeader, 'X-CSRF-Token: ' . $admin['csrf']]);
    $discountInput = array_diff_key($payload, ['member_id' => true]) + ['use_points' => 100];
    $balanceBefore = (int) Db::name('point_account')->where('id', $accountId)->value('balance');
    [$discountQuote] = callApi('/api/c/order/quote', 200, $discountInput, $customerHeaders);
    check($discountQuote['discount'] === '1.00'
        && (int) Db::name('point_account')->where('id', $accountId)->value('balance') === $balanceBefore, '试算不得扣积分');
    [$discountOrder] = callApi('/api/c/order', 200, $discountInput + ['quote_id' => $discountQuote['quote_id'], 'pay_type' => 4], $customerHeaders);
    $discountId = Db::name('order')->where('order_no', $discountOrder['order_no'])->value('id');
    check((int) Db::name('point_account')->where('id', $accountId)->value('balance') === $balanceBefore - 100, '下单抵扣积分不正确');
    $discountOperation = ['id' => $discountId, 'store_id' => $temporaryStore];
    callApi('/api/s/order/settle', 200, $discountOperation, $storeHeaders);
    callApi('/api/a/order/refund', 200, $discountOperation + ['note' => '本地测试', 'cash_returned' => true],
        [...$webHeader, 'X-CSRF-Token: ' . $admin['csrf']]);
    check((int) Db::name('point_account')->where('id', $accountId)->value('balance') === $balanceBefore, '现金退款应恢复原抵扣积分');
    $cashRefundMessage = (int) Db::name('member_message')->where(['member_id' => $memberId, 'type' => 'refund'])->order('id desc')->value('id');
    check($cashRefundMessage > 0, '现金退款也应写顾客退款结果消息');
    callApi('/api/c/messages/' . $cashRefundMessage . '/read', 200, [], $customerHeaders);

    $cardId = Db::name('member_card')->insertGetId(['member_id' => $memberId, 'card_no' => 'TK' . bin2hex(random_bytes(8)),
        'card_type' => 2, 'project_id' => $project['id'], 'total_times' => 1, 'remain_times' => 1]);
    $cardInput = array_diff_key($payload, ['member_id' => true]);
    [$cardQuote] = callApi('/api/c/order/quote', 200, $cardInput, $customerHeaders);
    check(count($cardQuote['usable_cards']) === 1, '试算应返回可用次卡');
    [$cardOrder] = callApi('/api/c/order', 200, $cardInput + ['quote_id' => $cardQuote['quote_id'], 'pay_type' => 2], $customerHeaders);
    check((int) Db::name('member_card')->where('id', $cardId)->value('remain_times') === 1, '下单不得提前扣次');
    $cardOrderId = Db::name('order')->where('order_no', $cardOrder['order_no'])->value('id');
    $cardOperation = ['id' => $cardOrderId, 'store_id' => $temporaryStore, 'card_id' => $cardId, 'credential' => $cardOrder['verify_code']];
    [$memberParsed]=callApi('/api/s/verify/parse',200,['store_id'=>$temporaryStore,'member_id'=>$memberId],$storeHeaders);
    check(count($memberParsed['orders'])===1,'会员档案进入核销没有匹配到待服务订单');
    [$cardParsed] = callApi('/api/s/verify/parse', 200, ['store_id' => $temporaryStore, 'code' => $cardOrder['verify_code']], $storeHeaders);
    check(count($cardParsed['orders'][0]['cards']) === 1, '门店解析应返回适用会员次卡');
    callApi('/api/s/verify', 200, $cardOperation, $storeHeaders);
    callApi('/api/s/verify', 409, $cardOperation, $storeHeaders);
    check((int) Db::name('member_card')->where('id', $cardId)->value('remain_times') === 0
        && Db::name('card_log')->where('card_id', $cardId)->count() === 1, '核销必须只扣一次');

    if (config('payment.simulation_enabled')) {
        $reportPath = '/api/a/report/summary';
        $todayParams = 'from=' . date('Y-m-d') . '&to=' . date('Y-m-d');
        $singleReport = $reportPath . $args . '&' . $todayParams;
        $recharge = ['amount'=>'1.00','store_id'=>$temporaryStore,'request_id'=>'wallet_' . bin2hex(random_bytes(8))];
        [$wallet] = callApi('/api/c/member/recharge',200,$recharge,$customerHeaders);
        [$retry] = callApi('/api/c/member/recharge',200,$recharge,$customerHeaders);
        $walletId = $wallet['card_id'];
        $walletRow = Db::name('member_card')->where('id',$walletId)->find();
        check($wallet === $retry && $wallet['simulated'] && $wallet['balance']==='1.00'
            && !$walletRow['store_scope'] && !$walletRow['expire_at'], '首次充值及幂等开卡失败');
        $assist = ['id'=>$memberId,'amount'=>'1.00','store_id'=>$temporaryStore,'card_id'=>$walletId];
        callApi('/api/s/members/'.$memberId.'/recharge',200,$assist,$storeHeaders);
        callApi('/api/a/member/recharge',200,$assist,$bossHeaders);
        callApi('/api/a/member/recharge',403,$assist,$managerHeaders);
        Db::name('member_card')->where('id',$walletId)->update(['gift_balance'=>'0.25']);

        [$baseline] = callApi($singleReport,200,headers:$bossHeaders);
        $pointBalance = (int)Db::name('point_account')->where('id',$accountId)->value('balance');
        [$mixedQuote] = callApi('/api/c/order/quote',200,$discountInput,$customerHeaders);
        [$mixed] = callApi('/api/c/order',200,$discountInput
            + ['quote_id'=>$mixedQuote['quote_id'],'pay_type'=>5,'card_id'=>$walletId],$customerHeaders);
        $mixedPath = '/api/c/order/'.$mixed['order_no'];
        $mixedId = Db::name('order')->where('order_no',$mixed['order_no'])->value('id');
        check($mixed['card_amount']==='3.25' && (float)$mixed['wechat_amount']>0
            && Db::name('member_card')->where('id',$walletId)->value('balance')==='3.00'
            && (int)Db::name('point_account')->where('id',$accountId)->value('balance')===$pointBalance, '待付款时只能预留资产');
        [$mixedPaid] = callApi($mixedPath.'/pay',200,['confirm_simulation'=>true],$customerHeaders);
        [$receipt] = callApi($mixedPath,200,headers:$customerHeaders);
        check($mixedPaid['simulated'] && $mixedPaid['pay_params']===null && $receipt['status']===1 && $receipt['credential']
            && Db::name('member_card')->where('id',$walletId)->value('balance')==='0.00'
            && Db::name('member_card')->where('id',$walletId)->value('gift_balance')==='0.00'
            && (int)Db::name('point_account')->where('id',$accountId)->value('balance')===$pointBalance-100, '模拟混合支付须发凭证并扣除原资产');
        [$paidReport] = callApi($singleReport,200,headers:$bossHeaders);
        check(round((float)$paidReport['report']['turnover']['paid_amount']-(float)$baseline['report']['turnover']['paid_amount'],2)===(float)$mixed['pay_amount']
            && $paidReport['report']['metrics']['revenue']===$baseline['report']['metrics']['revenue'], '付款后须立即计入成交额，核销营业额暂不变');
        callApi('/api/a/order/refund',200,['id'=>$mixedId,'store_id'=>$temporaryStore,'note'=>'模拟原路退款联调'],$bossHeaders);
        [$refundedReport] = callApi($singleReport,200,headers:$bossHeaders);
        check($refundedReport['report']['turnover']===$baseline['report']['turnover']
            && Db::name('member_card')->where('id',$walletId)->value('balance')==='3.00'
            && Db::name('member_card')->where('id',$walletId)->value('gift_balance')==='0.25'
            && (int)Db::name('point_account')->where('id',$accountId)->value('balance')===$pointBalance, '退款须恢复卡和积分并剔除成交额');
        $mixedRefundMessage=(int)Db::name('member_message')->where(['member_id'=>$memberId,'type'=>'refund'])->order('id desc')->value('id');
        check($mixedRefundMessage>0,'员工退款也应写顾客退款结果消息');
        callApi('/api/c/messages/'.$mixedRefundMessage.'/read',200,[],$customerHeaders);

        [$pureQuote] = callApi('/api/c/order/quote',200,$cardInput,$customerHeaders);
        [$pure] = callApi('/api/c/order',200,$cardInput + ['quote_id'=>$pureQuote['quote_id'],'pay_type'=>1],$customerHeaders);
        callApi('/api/c/order/'.$pure['order_no'].'/pay',200,['confirm_simulation'=>true],$customerHeaders);
        $pureId = Db::name('order')->where('order_no',$pure['order_no'])->value('id');
        callApi('/api/s/verify',200,['id'=>$pureId,'store_id'=>$temporaryStore],$storeHeaders);
        [$doneReport] = callApi($singleReport,200,headers:$bossHeaders);
        [$allReport] = callApi($reportPath.'?'.$todayParams,200,headers:$bossHeaders);
        $byStore = array_column($allReport['report']['storeSummary'],null,'store_id');
        check((float)$doneReport['report']['metrics']['simulated_revenue']===(float)$pure['pay_amount']
            && $byStore[$temporaryStore]['revenue']===$doneReport['report']['metrics']['revenue']
            && round(array_sum(array_column($byStore,'revenue')),2)===(float)$allReport['report']['metrics']['revenue']
            && round(array_sum(array_column($byStore,'paid_amount')),2)===(float)$allReport['report']['turnover']['paid_amount'],
            '核销后模拟金额应进入单门店与全门店统计');
        [$daily] = callApi('/api/a/order/daily'.$args.'&'.$todayParams,200,headers:$bossHeaders);
        check(!array_intersect([1,5],array_map('intval',array_column($daily['report']['data'],'pay_type'))), '模拟微信款不得进入实际日结');
        [$selfQuote] = callApi('/api/c/order/quote',200,$cardInput,$customerHeaders);
        [$self] = callApi('/api/c/order',200,$cardInput + ['quote_id'=>$selfQuote['quote_id'],'pay_type'=>1],$customerHeaders);
        $selfPath = '/api/c/order/'.$self['order_no'];
        $selfId = (int)Db::name('order')->where('order_no',$self['order_no'])->value('id');
        callApi($selfPath.'/pay',200,['confirm_simulation'=>true],$customerHeaders);
        [$selfReceipt] = callApi($selfPath,200,headers:$customerHeaders);
        check($selfReceipt['can_refund']===true,'已支付未核销的线上单应开放自助退款');
        [$selfRefund] = callApi($selfPath.'/refund',200,['reason'=>'计划有变'],$customerHeaders);
        check($selfRefund['status']===5,'顾客自助退款应原路成功');
        check(Db::name('pay_log')->where(['order_id'=>$selfId,'action_type'=>2])->value('reason')==='计划有变','退款原因未落支付流水');
        $refundMessageId=(int)Db::name('member_message')->where(['member_id'=>$memberId,'type'=>'refund'])->order('id desc')->value('id');
        check($refundMessageId>0,'退款结果应写顾客应用内消息');
        callApi($selfPath.'/refund',409,['reason'=>'计划有变'],$customerHeaders);
        callApi('/api/c/order/'.$pure['order_no'].'/refund',409,['reason'=>'计划有变'],$customerHeaders);
        [$selfAfter] = callApi($selfPath,200,headers:$customerHeaders);
        check($selfAfter['status']===5 && $selfAfter['can_refund']===false && $selfAfter['credential']===null,'退款后应清除凭证且不可再退');
        callApi('/api/c/messages/'.$refundMessageId.'/read',200,[],$customerHeaders);

        [$qKeys] = callApi('/api/c/order/quote', 200, $cardInput, $customerHeaders);
        check(array_key_exists('usable_coupons', $qKeys) && array_key_exists('points_retained', $qKeys), '试算应返回可用券列表与保留零头积分');
        callApi('/api/c/order/quote', 409, $cardInput + ['use_points' => 50], $customerHeaders);
        $tempCoupon = Db::name('member_coupon')->insertGetId(['member_id' => $memberId, 'coupon_type' => 'birthday',
            'coupon_year' => (int) date('Y'), 'amount' => '300.00', 'status' => 1,
            'expire_at' => date('Y-m-d H:i:s', strtotime('+30 days')), 'request_id' => 'cpn_' . bin2hex(random_bytes(8))]);
        callApi('/api/c/order/quote', 409, $cardInput + ['coupon_id' => (int) $tempCoupon, 'use_points' => 100], $customerHeaders);
        [$couponQuote] = callApi('/api/c/order/quote', 200, $cardInput + ['coupon_id' => (int) $tempCoupon], $customerHeaders);
        check($couponQuote['coupon_deduct'] === number_format(min(300, (float) $couponQuote['total']), 2, '.', '')
            && $couponQuote['pay_amount'] === '0.00', '券抵扣应按面额与应付取小');
        Db::name('member_coupon')->where('id', $tempCoupon)->delete();

        $cardTotal = static fn (): float => round((float) Db::name('member_card')->where('id', $walletId)->value('balance')
            + (float) Db::name('member_card')->where('id', $walletId)->value('gift_balance'), 2);
        callApi('/api/c/order', 409, $cardInput + ['quote_id' => $qKeys['quote_id'], 'pay_type' => 3, 'pay_now' => true, 'card_id' => $walletId], $customerHeaders);
        $topUp = number_format(min(5000, ceil((float) $qKeys['total']) + 10), 2, '.', '');
        callApi('/api/c/member/recharge', 200, ['amount' => $topUp, 'store_id' => $temporaryStore, 'card_id' => $walletId,
            'request_id' => 'wallet_' . bin2hex(random_bytes(8))], $customerHeaders);
        $funded = $cardTotal();
        [$nowQuote] = callApi('/api/c/order/quote', 200, $cardInput, $customerHeaders);
        [$payNow] = callApi('/api/c/order', 200, $cardInput + ['quote_id' => $nowQuote['quote_id'], 'pay_type' => 3, 'pay_now' => true, 'card_id' => $walletId], $customerHeaders);
        $payNowId = (int) Db::name('order')->where('order_no', $payNow['order_no'])->value('id');
        $payNowRow = Db::name('order')->where('id', $payNowId)->find();
        $paidNow = (float) $payNow['pay_amount'];
        check((int) $payNowRow['status'] === 1 && (int) $payNowRow['pay_type'] === 3 && $payNowRow['pay_at'] !== null
            && $cardTotal() === round($funded - $paidNow, 2)
            && Db::name('pay_log')->where(['order_id' => $payNowId, 'pay_type' => 3, 'status' => 1])->value('merchant_trade_no') === 'OFF-' . $payNow['order_no'],
            '线上储值卡应下单即扣款并落支付流水');
        [$nowReceipt] = callApi('/api/c/order/' . $payNow['order_no'], 200, headers: $customerHeaders);
        check($nowReceipt['can_refund'] === true, '线上储值卡已付未核销应可自助退款');
        [$nowRefund] = callApi('/api/c/order/' . $payNow['order_no'] . '/refund', 200, ['reason' => '储值卡退款联调'], $customerHeaders);
        check($nowRefund['status'] === 5 && $cardTotal() === $funded, '线上储值卡退款应回补卡余额');
        $nowRefundMessage = (int) Db::name('member_message')->where(['member_id' => $memberId, 'type' => 'refund'])->order('id desc')->value('id');
        callApi('/api/c/messages/' . $nowRefundMessage . '/read', 200, [], $customerHeaders);
        [$verifyQuote] = callApi('/api/c/order/quote', 200, $cardInput, $customerHeaders);
        [$payNowVerify] = callApi('/api/c/order', 200, $cardInput + ['quote_id' => $verifyQuote['quote_id'], 'pay_type' => 3, 'pay_now' => true, 'card_id' => $walletId], $customerHeaders);
        $payNowVerifyId = (int) Db::name('order')->where('order_no', $payNowVerify['order_no'])->value('id');
        $afterCreate = $cardTotal();
        callApi('/api/s/verify', 200, ['id' => $payNowVerifyId, 'store_id' => $temporaryStore], $storeHeaders);
        check($cardTotal() === $afterCreate && (int) Db::name('order')->where('id', $payNowVerifyId)->value('status') === 2,
            '线上储值卡核销不得重复扣款');
        echo "通过：整元积分拒绝、券积分互斥与抵扣封顶、线上储值卡即扣/退款回补/核销不重复\n";
        echo "通过：三端模拟充值、组合支付预留及扣款、原路退款、纯微信核销和全门店营收\n";
        echo "通过：顾客自助退款资格、原因落流水、结果消息与重复/已核销拒绝\n";
    }

    [$opened]=callApi('/api/a/card/open',200,['id'=>$memberId,'store_id'=>$temporaryStore,'card_type'=>2,'times'=>0,'note'=>'次卡默认配置联调'],
        [...$webHeader,'X-CSRF-Token: '.$admin['csrf']]);
    $card=Db::name('member_card')->where('id',$opened['id'])->find();
    check($card['total_times']==6 && $card['project_id']==$project['id'] && $card['expire_at']===date('Y-m-d',strtotime('+29 days')),'开卡默认值未生效');
    [$matches]=callApi('/api/s/members'.$args.'&kw='.$card['card_no'],200,headers:$storeHeaders);
    check(count($matches['rows'])===1 && $matches['rows'][0]['id']==$memberId,'卡号搜索失败');
    $future=new DateTimeImmutable('+1 day');
    Db::name('member')->where('id',$memberId)->update(['birthday'=>'1990-'.$future->modify('+3 days')->format('m-d')]);
    $saveConfig('project',['cycle_days'=>3],(int)$project['id']);
    $saveConfig('settings',['cycle_lead_days'=>2,'low_card_threshold'=>2]);
    $generator=$app->make(\app\common\service\StoreReminders::class);
    $generator->generate((int)$temporaryStore,$future);
    $generator->generate((int)$temporaryStore,$future);
    $generated=Db::name('reminder')->where(['store_id'=>$temporaryStore,'member_id'=>$memberId,'ref_date'=>$future->format('Y-m-d')])->order('type')->column('type');
    check(array_map('intval',$generated)===[1,3],'护理与次卡提醒生成或去重不正确');
    $birthdayRef=$future->modify('+3 days')->format('Y-m-d');
    $birthdayId=(int)Db::name('reminder')->where(['store_id'=>$temporaryStore,'member_id'=>$memberId,'type'=>2,'ref_date'=>$birthdayRef])->value('id');
    check($birthdayId>0,'生日 30 天窗口提醒未按生日 occurrence 日期生成');
    $autoRow=Db::name('member_coupon')->where(['member_id'=>$memberId,'coupon_type'=>'birthday'])->find();
    check($autoRow && $autoRow['amount']==='80.00' && (int)$autoRow['status']===1 && $autoRow['expire_at']===$birthdayRef.' 23:59:59','窗口内生成跟进应自动发券且有效期至生日当天 24 点');
    check((int)Db::name('member_message')->where(['member_id'=>$memberId,'title'=>'生日优惠券已发放'])->count()===1,'自动发放应写应用内消息');
    Db::name('member')->where('id',$memberId)->update(['birthday'=>'1990-'.$future->modify('+40 days')->format('m-d')]);
    $generator->generate((int)$temporaryStore,$future);
    check((int)Db::name('reminder')->where(['store_id'=>$temporaryStore,'member_id'=>$memberId,'type'=>2])->count()===1,'30 天窗口外生日不应生成提醒');
    Db::name('member')->where('id',$memberId)->update(['birthday'=>'1990-'.$future->modify('+3 days')->format('m-d')]);
    $homeStore=(int)Db::name('member')->where('id',$memberId)->value('store_id');
    $firstActive=(int)Db::name('sys_store')->where('status',1)->order('sort,id')->value('id');
    Db::name('member')->where('id',$memberId)->update(['store_id'=>0]);
    $beforeIds=Db::name('reminder')->where('store_id',$firstActive)->column('id');
    $generator->generate($firstActive,$future);
    check((int)Db::name('reminder')->where(['store_id'=>$firstActive,'member_id'=>$memberId,'type'=>2,'ref_date'=>$birthdayRef])->count()===1,'无归属会员生日跟进应落第一家营业门店');
    Db::name('reminder')->where('store_id',$firstActive)->whereNotIn('id',$beforeIds ?: [0])->delete();
    Db::name('member')->where('id',$memberId)->update(['store_id'=>$homeStore]);
    [$notified]=callApi('/api/s/reminders/'.$birthdayId.'/notify',200,['store_id'=>$temporaryStore],$storeHeaders);
    check(!empty($notified['notified_at']),'提醒发送未返回时间');
    $messageId=(int)Db::name('member_message')->where(['member_id'=>$memberId,'reminder_id'=>$birthdayId])->value('id');
    check($messageId>0,'员工提醒未写入顾客应用内消息');
    callApi('/api/s/reminders/'.$birthdayId.'/notify',409,['store_id'=>$temporaryStore],$storeHeaders);
    check((int)Db::name('member_message')->where(['member_id'=>$memberId,'reminder_id'=>$birthdayId])->count()===1,'同待跟进同日限发一次未生效');
    [$inbox]=callApi('/api/c/messages',200,headers:$customerHeaders);
    check($inbox['unread']===2 && (int)$inbox['latest']['id']===$messageId && $inbox['latest']['title']==='生日祝福','发放与提醒两条消息未读不正确');
    callApi('/api/c/messages/'.$messageId.'/read',200,[],$customerHeaders);
    [$inbox2]=callApi('/api/c/messages',200,headers:$customerHeaders);
    check($inbox2['unread']===1 && $inbox2['latest']['title']==='生日优惠券已发放','读提醒后应剩发放消息未读');
    callApi('/api/c/messages/'.$inbox2['latest']['id'].'/read',200,[],$customerHeaders);
    [$inbox3]=callApi('/api/c/messages',200,headers:$customerHeaders);
    check($inbox3['unread']===0 && $inbox3['latest']===null,'消息已读后未读应清零');
    check(!array_key_exists('coupon_granted',$notified),'提醒不再发券不应返回发券标记');
    $body=(string)Db::name('member_message')->where('id',$messageId)->value('body');
    check(str_contains($body,'80元生日券已在卡包') && str_contains($body,$birthdayRef.' 24:00（生日当天结束）') && str_contains($body,'无门槛抵减订单应付金额') && str_contains($body,'我的-卡包-优惠券'),'提醒消息应含面额、核算过期日与使用规则');
    $ownerId=Db::name('reminder')->where('id',$birthdayId)->value('owner_id');
    $heldId=(int)Db::name('reminder')->insertGetId(['store_id'=>$temporaryStore,'member_id'=>$memberId,'type'=>2,
        'ref_date'=>$future->modify('+5 days')->format('Y-m-d'),'content'=>'联调持券分支','owner_id'=>$ownerId]);
    [$heldNotify]=callApi('/api/s/reminders/'.$heldId.'/notify',200,['store_id'=>$temporaryStore],$storeHeaders);
    check(!array_key_exists('coupon_granted',$heldNotify),'已持券提醒只发消息不发券');
    $heldBody=(string)Db::name('member_message')->where(['member_id'=>$memberId,'reminder_id'=>$heldId])->value('body');
    check(str_contains($heldBody,'已在卡包') && str_contains($heldBody,'80元生日券'),'已持券消息应改引导文案');
    check((int)Db::name('member_coupon')->where(['member_id'=>$memberId,'coupon_type'=>'birthday'])->count()===1,'生日券年度配额应仅一张');
    $dueId=(int)Db::name('reminder')->where(['store_id'=>$temporaryStore,'member_id'=>$memberId,'type'=>1,'status'=>0])->value('id');
    [$dueNotify]=callApi('/api/s/reminders/'.$dueId.'/notify',200,['store_id'=>$temporaryStore],$storeHeaders);
    check(!array_key_exists('coupon_granted',$dueNotify),'非生日提醒不应发券');
    [$myCoupons]=callApi('/api/c/member/coupons',200,headers:$customerHeaders);
    check($myCoupons['coupons'][0]['amount']==='80.00' && $myCoupons['coupons'][0]['status']===1,'顾客卡包应见自动发放券');
    callApi('/api/a/store/settings/save',403,['store_id'=>0,'fields'=>['birthday_coupon_amount'=>100]],$managerHeaders);
    callApi('/api/a/store/settings/save',200,['store_id'=>0,'fields'=>['birthday_coupon_amount'=>100]],$bossHeaders);
    check((int)json_decode((string)Db::name('sys_config')->where(['store_id'=>0,'config_key'=>'birthday_coupon_amount'])->value('config_value'),true)===100,'总管理员应可保存生日券面额');
    check(Db::name('member_coupon')->where(['member_id'=>$memberId,'coupon_type'=>'birthday'])->value('amount')==='80.00','改面额不追溯已发券');
    Db::name('member_coupon')->where(['member_id'=>$memberId,'coupon_type'=>'birthday'])->delete();
    [$regranted]=callApi('/api/c/member/coupons',200,headers:$customerHeaders);
    check($regranted['coupons'][0]['amount']==='100.00','新发放应按最新全局面额');
    callApi('/api/a/store/settings/save',200,['store_id'=>0,'fields'=>['birthday_coupon_amount'=>80]],$bossHeaders);
    Db::name('member_coupon')->where(['member_id'=>$memberId,'coupon_type'=>'birthday'])->update(['expire_at'=>date('Y-m-d H:i:s',time()-60)]);
    [$expiredList]=callApi('/api/c/member/coupons',200,headers:$customerHeaders);
    check($expiredList['coupons'][0]['status']===3 && (int)Db::name('member_message')->where(['member_id'=>$memberId,'title'=>'生日优惠券已过期'])->count()===1,'懒过期应翻状态并补写过期消息');
    $generator->generate((int)$temporaryStore,new DateTimeImmutable($birthdayRef.' +1 day'));
    $closed=Db::name('reminder')->where('id',$birthdayId)->find();
    check((int)$closed['status']===2 && $closed['result_note']==='生日窗口结束','生日窗口结束应自动关闭跟进');
    echo "通过：生日窗口自动发放、生日当天24点过期消息、提醒含过期日、同日限发、面额boss设置与窗口结束自动关闭\n";
    $visitDate = $future->modify('+2 days')->format('Y-m-d');
    $visitInput = ['store_id' => $temporaryStore, 'visit_date' => $visitDate, 'time_slot' => 2, 'note' => '渠道联调',
        'request_id' => 'channels_visit_' . bin2hex(random_bytes(12))];
    [$visit] = callApi('/api/c/member/visit-appointment', 200, $visitInput, $customerHeaders);
    check($visit['appointment']['slot_name'] === '下午 12:00-18:00' && $visit['appointment']['store_id'] === (int)$temporaryStore, '到店预约提交回显不正确');
    [$visitReplay] = callApi('/api/c/member/visit-appointment', 200, $visitInput, $customerHeaders);
    check($visitReplay === $visit, '到店预约请求幂等不正确');
    callApi('/api/c/member/visit-appointment', 409, ['store_id' => $temporaryStore, 'visit_date' => $future->modify('+4 days')->format('Y-m-d'), 'time_slot' => 1], $customerHeaders);
    $visitReminder = Db::name('reminder')->where(['store_id' => $temporaryStore, 'member_id' => $memberId, 'type' => 4, 'ref_date' => $visitDate])->find();
    check($visitReminder && (int)$visitReminder['status'] === 0 && str_contains($visitReminder['content'], '渠道联调'), '预约成功应即落待跟进');
    [$pendingRows] = callApi('/api/s/reminders' . $args . '&view=pending', 200, headers: $storeHeaders);
    check(in_array(4, array_map('intval', array_column($pendingRows['rows'], 'type')), true), '待跟进列表应含到店预约');
    callApi('/api/s/reminders/' . $visitReminder['id'] . '/notify', 200, ['store_id' => $temporaryStore], $storeHeaders);
    $visitMessage = Db::name('member_message')->where(['member_id' => $memberId, 'reminder_id' => $visitReminder['id']])->find();
    check($visitMessage && $visitMessage['type'] === 'visit' && str_contains($visitMessage['body'], '下午 12:00-18:00') && str_contains($visitMessage['body'], '请按时到店'), '到店预约提醒消息口径不正确');
    callApi('/api/s/reminders/' . $visitReminder['id'] . '/notify', 409, ['store_id' => $temporaryStore], $storeHeaders);
    callApi('/api/c/member/visit-appointment/' . $visit['appointment']['id'], 200, null, $customerHeaders, false, 'DELETE');
    check((int)Db::name('reminder')->where(['id' => $visitReminder['id'], 'status' => 2, 'result_note' => '顾客取消预约'])->count() === 1, '取消预约应关闭跟进');
    callApi('/api/c/member/visit-appointment', 200, ['store_id' => $temporaryStore, 'visit_date' => $visitDate, 'time_slot' => 3], $customerHeaders);
    check((int)Db::name('reminder')->where(['store_id' => $temporaryStore, 'member_id' => $memberId, 'type' => 4, 'ref_date' => $visitDate, 'status' => 0])->count() === 1, '取消后重约同日期应复活跟进');
    $generator->generate((int)$temporaryStore, new DateTimeImmutable($visitDate . ' +1 day'));
    check((int)Db::name('reminder')->where(['member_id' => $memberId, 'type' => 4, 'ref_date' => $visitDate, 'status' => 2, 'result_note' => '预约日已过'])->count() === 1
        && (int)Db::name('visit_appointment')->where(['member_id' => $memberId, 'status' => 3])->count() === 1, '预约日过后应自动关闭跟进并完结预约');
    $workspace = $app->make(\app\admin\AdminWorkspace::class);
    $cfgBefore = $workspace->settings(0);
    callApi('/api/a/store/settings/save', 200, ['store_id' => 0, 'fields' => ['card_price_face_5' => 1200, 'member_benefit_text' => '联调权益正文：次卡按次核销。']], $bossHeaders);
    [$benefit] = callApi('/api/c/member/benefit' . $args, 200, headers: $customerHeaders);
    check($benefit['benefit_text'] === '联调权益正文：次卡按次核销。' && count($benefit['offers']) === 4, '权益页正文与四档套餐不正确');
    check(array_values(array_filter($benefit['offers'], fn($o) => $o['top'] === 1 && $o['times'] === 5))[0]['price'] === '1200.00', '套餐价格应读全局设置');
    callApi('/api/s/config/settings', 200, ['fields' => ['card_price_face_5' => 990]], $storeHeaders);
    [$benefitStore] = callApi('/api/c/member/benefit' . $args, 200, headers: $customerHeaders);
    check(array_values(array_filter($benefitStore['offers'], fn($o) => $o['top'] === 1 && $o['times'] === 5))[0]['price'] === '990.00', '门店覆盖价应优先');
    Db::name('reminder')->where('id', $dueId)->update(['status' => 1, 'done_at' => date('Y-m-d H:i:s'), 'result_note' => '联调已联系']);
    [$weekBefore] = callApi('/api/s/reminders' . $args . '&view=pending', 200, headers: $storeHeaders);
    // 员工代开的同类别有效卡同样拦截自助购买；用完后方可续购（业务规则 §33 第 1 条）。
    callApi('/api/c/member/card-purchase', 409, ['store_id' => $temporaryStore, 'top' => 1, 'times' => 5, 'request_id' => 'channels_staffheld_' . bin2hex(random_bytes(8))], $customerHeaders);
    Db::name('member_card')->where('id', $card['id'])->update(['remain_times' => 0]);
    $purchaseReq = 'channels_' . bin2hex(random_bytes(12));
    [$purchase] = callApi('/api/c/member/card-purchase', 200, ['store_id' => $temporaryStore, 'top' => 1, 'times' => 5, 'request_id' => $purchaseReq], $customerHeaders);
    check($purchase['remain_times'] === 5 && $purchase['amount'] === '990.00' && $purchase['top_name'] === '面部护理', '次卡购买落卡与金额不正确');
    [$purchaseReplay] = callApi('/api/c/member/card-purchase', 200, ['store_id' => $temporaryStore, 'top' => 1, 'times' => 5, 'request_id' => $purchaseReq], $customerHeaders);
    check($purchaseReplay === $purchase, '购买请求幂等不正确');
    callApi('/api/c/member/card-purchase', 409, ['store_id' => $temporaryStore, 'top' => 1, 'times' => 5, 'request_id' => 'channels_dup_' . bin2hex(random_bytes(8))], $customerHeaders);
    check((int)Db::name('card_log')->where(['card_id' => $purchase['card_id'], 'change_type' => 7, 'ref_type' => 'purchase'])->count() === 1, '购买台账应为次卡购买');
    [$weekRows] = callApi('/api/s/reminders' . $args . '&view=pending', 200, headers: $storeHeaders);
    check((int)$weekRows['week']['cards'] === (int)$weekBefore['week']['cards'] + 1, '周报次卡转化应计入自助购买');
    [$cardsAfter] = callApi('/api/c/member/cards', 200, headers: $customerHeaders);
    $boughtRow = array_values(array_filter($cardsAfter['cards'], fn($c) => (string) $c['id'] === $purchase['card_id']))[0];
    check($boughtRow['top_name'] === '面部护理' && $boughtRow['low'] === false, '卡包应回类别且余量充足不标不足');
    $bodyProject = (int)Db::name('project')->where('project_code', 'body-basic')->value('id');
    $template = Db::name('order')->where('store_id', $temporaryStore)->order('id desc')->find();
    $fixtureOrder = (int)Db::name('order')->insertGetId(array_replace($template, [
        'id' => null, 'order_no' => 'CH' . strtoupper(bin2hex(random_bytes(8))), 'project_id' => $bodyProject,
        'request_id' => 'channels_body_' . bin2hex(random_bytes(12)),
        'project_name' => '身体基础护理', 'status' => 0, 'pay_type' => 0, 'requested_pay_type' => 2,
        'pay_amount' => '104.00', 'total_amount' => '104.00', 'points_used' => 0, 'coupon_id' => null, 'card_id' => null,
        'verify_code' => null, 'verify_expires_at' => null, 'pay_at' => null, 'settle_at' => null,
    ]));
    [$parsed] = callApi('/api/s/verify/parse', 200, ['member_id' => $memberId, 'store_id' => $temporaryStore], $storeHeaders);
    $parsedOrder = array_values(array_filter($parsed['orders'], fn($o) => (int)$o['id'] === $fixtureOrder))[0];
    check(!in_array($purchase['card_id'], array_column($parsedOrder['cards'], 'id')), '面部次卡不应进身体项目核销候选');
    callApi('/api/s/verify', 409, ['id' => $fixtureOrder, 'card_id' => $purchase['card_id'], 'store_id' => $temporaryStore], $storeHeaders);
    // V 轮：次卡购买可选储值卡支付，权益页回传会员可用储值卡余额（业务规则 §34）。
    $storedForCard = (int) Db::name('member_card')->where(['member_id' => $memberId, 'card_type' => 1, 'status' => 1])
        ->where(function ($q) { $q->whereNull('expire_at')->whereOr('expire_at', '>=', date('Y-m-d')); })
        ->where(function ($q) { $q->whereNull('store_scope')->whereOr('store_scope', ''); })->order('id')->value('id');
    if (!$storedForCard) {
        $storedForCard = (int) Db::name('member_card')->insertGetId([
            'member_id' => $memberId, 'card_no' => bin2hex(random_bytes(10)), 'card_type' => 1,
            'balance' => '0.00', 'gift_balance' => '0.00', 'remain_times' => 0, 'total_times' => 0, 'status' => 1,
        ]);
    }
    Db::name('member_card')->where('id', $storedForCard)->update(['balance' => '0.00', 'gift_balance' => '0.00']);
    callApi('/api/c/member/card-purchase', 409, ['store_id' => $temporaryStore, 'top' => 2, 'times' => 5, 'pay_type' => 3, 'request_id' => 'channels_nocard_' . bin2hex(random_bytes(8))], $customerHeaders);
    Db::name('member_card')->where('id', $storedForCard)->update(['balance' => '500.00', 'gift_balance' => '0.00']);
    [$benefitWallet] = callApi('/api/c/member/benefit' . $args, 200, headers: $customerHeaders);
    check($benefitWallet['stored_card'] === ['id' => (string) $storedForCard, 'balance' => '500.00', 'gift_balance' => '0.00'], '权益页应回传会员可用储值卡余额');
    callApi('/api/c/member/card-purchase', 400, ['store_id' => $temporaryStore, 'top' => 2, 'times' => 5, 'pay_type' => 2, 'request_id' => 'channels_badpay_' . bin2hex(random_bytes(8))], $customerHeaders);
    [$bodyPurchase] = callApi('/api/c/member/card-purchase', 200, ['store_id' => $temporaryStore, 'top' => 2, 'times' => 5, 'pay_type' => 3, 'request_id' => 'channels_bodypay_' . bin2hex(random_bytes(8))], $customerHeaders);
    check($bodyPurchase['pay_type'] === 3 && $bodyPurchase['simulated'] === false
        && (string) Db::name('member_card')->where('id', $storedForCard)->value('balance') === number_format(500 - (float)$bodyPurchase['amount'], 2, '.', ''),
        '储值卡支付次卡应扣卡余额并标记非模拟');
    [$parsed2] = callApi('/api/s/verify/parse', 200, ['member_id' => $memberId, 'store_id' => $temporaryStore], $storeHeaders);
    $parsedOrder2 = array_values(array_filter($parsed2['orders'], fn($o) => (int)$o['id'] === $fixtureOrder))[0];
    check(in_array($bodyPurchase['card_id'], array_column($parsedOrder2['cards'], 'id')) && !in_array($purchase['card_id'], array_column($parsedOrder2['cards'], 'id')), '身体次卡应进候选且面部卡仍隔离');
    [$verified] = callApi('/api/s/verify', 200, ['id' => $fixtureOrder, 'card_id' => $bodyPurchase['card_id'], 'store_id' => $temporaryStore], $storeHeaders);
    check((int)$verified['status'] === 2 && (int)Db::name('member_card')->where('id', $bodyPurchase['card_id'])->value('remain_times') === 4, '身体次卡核销应扣 1 次');
    // 余量拨至阈值以验证不足标（与 customer.php 同口径）。
    Db::name('member_card')->where('id', $bodyPurchase['card_id'])->update(['remain_times' => 2]);
    [$cardsLow] = callApi('/api/c/member/cards', 200, headers: $customerHeaders);
    check(array_values(array_filter($cardsLow['cards'], fn($c) => (string) $c['id'] === $bodyPurchase['card_id']))[0]['low'] === true, '余量≤阈值卡包应标不足');
    // U 轮：类别级限购、卡包「去使用」扣次凭证与消耗记录同源（业务规则 §33）。
    callApi('/api/c/member/card-purchase', 409, ['store_id' => $temporaryStore, 'top' => 2, 'times' => 10, 'request_id' => 'channels_dup10_' . bin2hex(random_bytes(8))], $customerHeaders);
    [$useCredential] = callApi('/api/c/member/card-use', 200, ['card_id' => $bodyPurchase['card_id']], $customerHeaders);
    check(str_starts_with($useCredential['code'], 'KU-') && $useCredential['expires_in'] === 300 && $useCredential['remain_times'] === 2, '顾客生成扣次凭证应回 KU- 码与 5 分钟有效期');
    [$useRefresh] = callApi('/api/c/member/card-use', 200, ['card_id' => $bodyPurchase['card_id']], $customerHeaders);
    check($useRefresh['code'] !== $useCredential['code'], '刷新凭证应替换旧码');
    callApi('/api/s/verify/parse', 404, ['code' => $useCredential['code'], 'store_id' => $temporaryStore], $storeHeaders);
    [$useParsed] = callApi('/api/s/verify/parse', 200, ['code' => $useRefresh['code'], 'store_id' => $temporaryStore], $storeHeaders);
    check($useParsed['orders'] === [] && $useParsed['card_use']['times'] === 1 && $useParsed['card_use']['remain_times'] === 2
        && $useParsed['card_use']['top_name'] === '身体护理'
        && $useParsed['card_use']['display_id'] === Db::name('member')->where('id', $memberId)->value('member_no'), '扫扣次码应回扣次预览与顾客 ID 而非订单候选');
    $useReq = 'channels_use_' . bin2hex(random_bytes(12));
    [$useDone] = callApi('/api/s/verify/card-use', 200, ['code' => $useRefresh['code'], 'store_id' => $temporaryStore, 'request_id' => $useReq], $storeHeaders);
    check($useDone['times'] === 1 && $useDone['remain_times'] === 1, '门店确认扣次应扣 1 次');
    [$useReplay] = callApi('/api/s/verify/card-use', 200, ['code' => $useRefresh['code'], 'store_id' => $temporaryStore, 'request_id' => $useReq], $storeHeaders);
    check($useReplay === $useDone && (int)Db::name('member_card')->where('id', $bodyPurchase['card_id'])->value('remain_times') === 1, '同请求编号重放不得二次扣次');
    callApi('/api/s/verify/card-use', 404, ['code' => $useRefresh['code'], 'store_id' => $temporaryStore], $storeHeaders);
    [$useConsume] = callApi('/api/c/member/consumption', 200, headers: $customerHeaders);
    check($useConsume['items'][0]['project_name'] === '身体护理' && (int)$useConsume['items'][0]['times'] === 1
        && $useConsume['items'][0]['amount'] === '0.00', '顾客消耗记录应立即出现扣次 1 行且不计金额');
    [$useToday] = callApi('/api/s/consumption' . $args . '&view=today', 200, headers: $storeHeaders);
    check(array_values(array_filter($useToday['rows'], fn($r) => $r['order_id'] === null && (int)$r['times'] === 1))[0]['project_name'] === '身体护理', '门店当日核销列表应含扣次行');
    [$useStale] = callApi('/api/c/member/card-use', 200, ['card_id' => $bodyPurchase['card_id']], $customerHeaders);
    Db::name('member_card')->where('id', $bodyPurchase['card_id'])->update(['use_expires_at' => date('Y-m-d H:i:s', time() - 60)]);
    callApi('/api/s/verify/parse', 409, ['code' => $useStale['code'], 'store_id' => $temporaryStore], $storeHeaders);
    callApi('/api/a/store/settings/save', 200, ['store_id' => 0, 'fields' => ['card_price_face_5' => $cfgBefore['card_price_face_5'], 'member_benefit_text' => $cfgBefore['member_benefit_text']]], $bossHeaders);
    // X 轮：后台订单查询与门店端统一显示顾客 ID（业务规则 §36）。
    $memberPhone = $app->make(\app\common\library\MemberPhone::class);
    $memberNo = (string) Db::name('member')->where('id', $memberId)->value('member_no');
    $plainPhone = '138' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    while (Db::name('member')->where('phone_hash', hex2bin($memberPhone->digest('phone-lookup', $plainPhone)))->find()) {
        $plainPhone = '138' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    }
    $maskedPhone = substr($plainPhone, 0, 3) . '****' . substr($plainPhone, -4);
    $phoneMember = (int) Db::name('member')->insertGetId([
        'name' => '渠道联调手机会员', 'member_no' => 'testphone' . bin2hex(random_bytes(4)),
        'source' => 2, 'phone' => $memberPhone->encrypt($plainPhone),
        'phone_hash' => hex2bin($memberPhone->digest('phone-lookup', $plainPhone)),
    ]);
    $extraMembers[] = $phoneMember;
    $phoneMemberNo = (string) Db::name('member')->where('id', $phoneMember)->value('member_no');
    $customText = '联调ID' . substr(bin2hex(random_bytes(3)), 0, 6);
    $customMember = (int) Db::name('member')->insertGetId([
        'name' => '渠道联调自定义会员', 'member_no' => 'testcust' . bin2hex(random_bytes(4)),
    ]);
    $extraMembers[] = $customMember;
    Db::name('member_profile')->insert(['member_id' => $customMember, 'display_id' => $customText]);
    $newOrder = static function ($member) use ($template, $temporaryStore): int {
        return (int) Db::name('order')->insertGetId(array_replace($template, [
            'id' => null, 'order_no' => 'CH' . strtoupper(bin2hex(random_bytes(8))), 'store_id' => $temporaryStore,
            'member_id' => (int) $member, 'request_id' => 'channels_x_' . bin2hex(random_bytes(12)),
            'status' => 1, 'pay_type' => 1, 'points_used' => 0, 'coupon_id' => null, 'card_id' => null,
            'verify_code' => null, 'verify_expires_at' => null, 'settle_at' => null,
            'created_at' => date('Y-m-d H:i:s'), 'pay_at' => date('Y-m-d H:i:s'),
        ]));
    };
    $phoneOrder = $newOrder($phoneMember);
    $customOrder = $newOrder($customMember);
    $memberOrder = $newOrder($memberId);
    $phoneOrderNo = (string) Db::name('order')->where('id', $phoneOrder)->value('order_no');
    $customOrderNo = (string) Db::name('order')->where('id', $customOrder)->value('order_no');
    $memberOrderNo = (string) Db::name('order')->where('id', $memberOrder)->value('order_no');
    $xReminder = (int) Db::name('reminder')->insertGetId(['store_id' => $temporaryStore, 'member_id' => $phoneMember,
        'type' => 1, 'ref_date' => date('Y-m-d'), 'content' => '顾客ID联调提醒', 'status' => 0]);
    $orderQuery = '/api/a/order/list?store_id=' . $temporaryStore . '&view=order';
    [$orderColumns] = callApi($orderQuery, 200, headers: $bossHeaders);
    check(array_key_exists('display_id', $orderColumns['columns']) && !array_key_exists('member_name', $orderColumns['columns'])
        && $orderColumns['columns']['display_id'] === '顾客 ID', '后台订单查询列应为顾客 ID');
    [$maskedSearch] = callApi($orderQuery . '&q=' . rawurlencode($maskedPhone), 200, headers: $bossHeaders);
    $maskedRow = array_values(array_filter($maskedSearch['rows'], fn($r) => (int) $r['id'] === $phoneOrder))[0] ?? null;
    check($maskedRow && $maskedRow['display_id'] === $maskedPhone && !isset($maskedRow['phone']), '后台订单查询应按脱敏手机号顾客 ID 搜索并显示脱敏值');
    [$customSearch] = callApi($orderQuery . '&q=' . rawurlencode($customText), 200, headers: $bossHeaders);
    $customRow = array_values(array_filter($customSearch['rows'], fn($r) => (int) $r['id'] === $customOrder))[0] ?? null;
    check($customRow && $customRow['display_id'] === $customText, '后台订单查询应按自定义顾客 ID 搜索并优先显示');
    [$memberNoSearch] = callApi($orderQuery . '&q=' . rawurlencode($phoneMemberNo), 200, headers: $bossHeaders);
    check(in_array($phoneOrder, array_map('intval', array_column($memberNoSearch['rows'], 'id')), true), '后台订单查询应按会员号搜索');
    [$nameSearch] = callApi($orderQuery . '&q=' . rawurlencode('渠道联调手机会员'), 200, headers: $bossHeaders);
    $nameRow = array_values(array_filter($nameSearch['rows'], fn($r) => (int) $r['id'] === $phoneOrder))[0] ?? null;
    check($nameRow && $nameRow['display_id'] === $maskedPhone, '后台订单查询应保留会员姓名搜索并显示顾客 ID');
    [$memberNoRuleSearch] = callApi($orderQuery . '&q=' . rawurlencode($memberOrderNo), 200, headers: $bossHeaders);
    $memberNoRow = array_values(array_filter($memberNoRuleSearch['rows'], fn($r) => (int) $r['id'] === $memberOrder))[0] ?? null;
    check($memberNoRow && $memberNoRow['display_id'] === $memberNo, '微信或未绑手机顾客应显示会员号');
    [$orderDetail] = callApi($orderQuery . '&id=' . $phoneOrder, 200, headers: $bossHeaders);
    check(($orderDetail['record']['display_id'] ?? '') === $maskedPhone && $orderDetail['record']['member_name'] === '渠道联调手机会员'
        && (int) $orderDetail['record']['member_id'] === $phoneMember, '订单详情应同时显示顾客 ID、会员姓名与内部会员编号');
    $renamedId = '改名ID' . substr(bin2hex(random_bytes(3)), 0, 6);
    Db::name('member_profile')->where('member_id', $customMember)->update(['display_id' => $renamedId]);
    [$renamedDetail] = callApi($orderQuery . '&id=' . $customOrder, 200, headers: $bossHeaders);
    check(($renamedDetail['record']['display_id'] ?? '') === $renamedId, '修改自定义顾客 ID 后历史订单应动态显示最新值');
    [$refundList] = callApi('/api/a/order/list?store_id=' . $temporaryStore . '&view=refund', 200, headers: $bossHeaders);
    check(array_key_exists('member_name', $refundList['columns']) && !array_key_exists('display_id', $refundList['columns']), '退款页列应保持会员不变');
    [$settlementList] = callApi('/api/a/order/list?store_id=' . $temporaryStore . '&view=settlement', 200, headers: $bossHeaders);
    check(array_key_exists('member_name', $settlementList['columns']) && !array_key_exists('display_id', $settlementList['columns']), '到店结算页列应保持会员不变');
    [$workbenchX] = callApi('/api/s/workbench?store_id=' . $temporaryStore, 200, headers: $storeHeaders);
    $boardOrder = array_values(array_filter($workbenchX['orders'], fn($r) => (int) $r['id'] === $phoneOrder))[0] ?? null;
    check($boardOrder && $boardOrder['display_id'] === $maskedPhone, '门店工作台今日订单应显示顾客 ID');
    [$storeOrders] = callApi('/api/s/orders?store_id=' . $temporaryStore . '&view=pending-visit', 200, headers: $storeHeaders);
    $visitRow = array_values(array_filter($storeOrders['rows'], fn($r) => (int) $r['id'] === $phoneOrder))[0] ?? null;
    check($visitRow && $visitRow['display_id'] === $maskedPhone, '门店预约安排订单应显示顾客 ID');
    [$todayOrders] = callApi('/api/s/orders?store_id=' . $temporaryStore . '&view=today', 200, headers: $storeHeaders);
    $todayRow = array_values(array_filter($todayOrders['rows'], fn($r) => (int) $r['id'] === $memberOrder))[0] ?? null;
    check($todayRow && $todayRow['display_id'] === $memberNo, '门店今日订单应显示会员号口径顾客 ID');
    [$storeRemindersX] = callApi('/api/s/reminders?store_id=' . $temporaryStore . '&view=pending', 200, headers: $storeHeaders);
    $reminderRow = array_values(array_filter($storeRemindersX['rows'], fn($r) => (int) $r['id'] === $xReminder))[0] ?? null;
    check($reminderRow && $reminderRow['display_id'] === $maskedPhone, '门店待跟进列表应显示顾客 ID');
    [$parseMemberX] = callApi('/api/s/verify/parse', 200, ['store_id' => $temporaryStore, 'member_id' => $phoneMember], $storeHeaders);
    $parseOrder = array_values(array_filter($parseMemberX['orders'], fn($r) => (int) $r['id'] === $phoneOrder))[0] ?? null;
    check($parseOrder && $parseOrder['display_id'] === $maskedPhone, '门店核销解析预览应返回顾客 ID');
    [$consumeX] = callApi('/api/s/consumption?store_id=' . $temporaryStore . '&view=today', 200, headers: $storeHeaders);
    check($consumeX['rows'] && $consumeX['rows'][0]['display_id'] === $memberNo, '门店当日核销记录应显示顾客 ID');
    echo "通过：后台订单查询顾客 ID 列/搜索/详情动态显示、退款与结算列不变、门店工作台/预约/待跟进/核销与扣次预览显示同一顾客 ID\n";
    echo "通过：到店预约即落跟进/取消关闭/重约复活/过期自动关闭、权益正文与四档价配置、次卡购买幂等/同类拦截/台账周报与类别核销隔离\n";
    [$bench]=callApi('/api/s/workbench'.$args,200,headers:$storeHeaders);
    [$board]=callApi('/api/s/dashboard'.$args.'&range=today',200,headers:$storeHeaders);
    check($bench['metrics']['revenue']===$board['report']['metrics']['revenue'],'工作台营业额应与看板今日营业额同数');
    echo "通过：次卡开卡默认值、会员档案、今日核销、周到店统计、合并看板、生日窗口/归属/限发与工作台到店确认口径\n";
    $goodsInput = ['store_id'=>$temporaryStore, 'fields'=>['name'=>'联调兑换商品','image'=>$uploaded['image'],'points_need'=>100,'stock'=>1]];
    callApi('/api/a/point/goods/save', 403, $goodsInput, $managerHeaders);
    [$createdGoods] = callApi('/api/a/point/goods/save', 200, $goodsInput, $bossHeaders);
    $goods = $createdGoods['id'];
    [$goodsList] = callApi('/api/a/point/goods?store_id=' . $temporaryStore, 200, headers: $bossHeaders);
    check(isset($goodsList['columns']['image']) && $goodsList['rows'][0]['image'] === $uploaded['image'], '积分商品图片未在后台列表回显');
    [$mall] = callApi('/api/c/points/goods' . $args, 200, headers: $customerHeaders);
    check($mall['enabled'] && count($mall['goods']) === 1 && $mall['goods'][0]['image'] === $uploaded['image'], '办理店商城开关、图片或商品范围不正确');
    $redeemInput = ['goods_id' => $goods, 'store_id' => $temporaryStore, 'request_id' => 'channels_' . bin2hex(random_bytes(12))];
    [$exchange] = callApi('/api/c/points/exchange', 200, $redeemInput, $customerHeaders);
    [$retry] = callApi('/api/c/points/exchange', 200, $redeemInput, $customerHeaders);
    check($retry === $exchange && !empty($exchange['redeem_code']), '积分兑换重试没有复用原凭证');
    callApi('/api/c/points/exchange', 409, ['goods_id' => $goods, 'store_id' => $temporaryStore], $customerHeaders);
    check((int) Db::name('point_goods')->where('id', $goods)->value('stock') === 0
        && Db::name('point_log')->where(['account_id' => $accountId, 'change_type' => 3])->count() === 1, '积分兑换必须只扣减一次');
    callApi('/api/a/logout', 200, [], [...$webHeader, 'X-CSRF-Token: ' . $admin['csrf']]);
    callApi('/api/a/session', 401, headers: $webHeader);
    echo "通过：三端同源路由、后台各数据入口、隔离会话、角色与门店范围、退出失效\n";
    echo "通过：代客选配、到店现金收款、重复核销拒绝、顾客消耗记录、积分兑换和库存扣减\n";
    echo "通过：积分试算与现金退款恢复、次卡下单及核销时单次扣减\n";
} finally {
    if ($hqHomeConfigBackup !== null) {
        Db::name('sys_config')->where('store_id', 0)->whereLike('config_key', 'home_%')->delete();
        if ($hqHomeConfigBackup) Db::name('sys_config')->insertAll($hqHomeConfigBackup);
    }
    foreach ($tokens as $token) $app->make(AdminIdentity::class)->logout($token);
    if ($customerKey) $app->make(CustomerSessions::class)->redis()->del($customerKey);
    if ($sharedProducts) {
        Db::name('store_catalog_override')->where('resource', 'product')->whereIn('record_id', $sharedProducts)->delete();
        Db::name('product')->whereIn('id', $sharedProducts)->delete();
    }
    if ($uploadedPhoto && is_file($uploadedPhoto)) unlink($uploadedPhoto);
    if ($temporaryStore) {
        $orderIds = Db::name('order')->where('store_id', $temporaryStore)->column('id');
        if ($orderIds) {
            foreach (['order_asset_hold', 'consume_log', 'verify_log', 'pay_log', 'order_item'] as $table) {
                Db::name($table)->whereIn('order_id', $orderIds)->delete();
            }
            Db::name('order')->whereIn('id', $orderIds)->delete();
        }
        Db::name('point_log')->where('store_id', $temporaryStore)->delete();
        Db::name('card_log')->where('store_id', $temporaryStore)->delete();
        Db::name('consume_log')->where('store_id', $temporaryStore)->whereNull('order_id')->delete();
        Db::name('card_recharge')->where('store_id', $temporaryStore)->delete();
        Db::name('point_exchange')->where('store_id', $temporaryStore)->delete();
        Db::name('point_goods')->where('store_id', $temporaryStore)->delete();
        Db::name('scan_appointment')->where('store_id', $temporaryStore)->delete();
        Db::name('face_scan')->where('store_id', $temporaryStore)->delete();
        Db::name('sys_operation_log')->where('store_id', $temporaryStore)->delete();
        Db::name('sys_config')->where('store_id', $temporaryStore)->delete();
        foreach (['reminder','store_catalog_override','recommend_rule','step_product','project_step','product'] as $table) {
            Db::name($table)->where('store_id',$temporaryStore)->delete();
        }
    }
    if ($accountId) Db::name('point_account')->where('id', $accountId)->delete();
    if ($memberId) {
        Db::name('member_message')->where('member_id', $memberId)->delete();
        Db::name('member_coupon')->where('member_id', $memberId)->delete();
        Db::name('card_purchase')->where('member_id', $memberId)->delete();
        Db::name('visit_appointment')->where('member_id', $memberId)->delete();
        Db::name('member_card')->where('member_id', $memberId)->delete();
        Db::name('member')->where('id', $memberId)->delete();
    }
    foreach ($extraMembers as $extraMemberId) {
        Db::name('member_profile')->where('member_id', $extraMemberId)->delete();
        Db::name('member')->where('id', $extraMemberId)->delete();
    }
    if ($fixtureIds) {
        Db::name('sys_operation_log')->whereIn('user_id', $fixtureIds)->delete();
        Db::name('sys_user_store')->whereIn('user_id', $fixtureIds)->delete();
        Db::name('sys_user')->whereIn('id', $fixtureIds)->delete();
    }
    if ($temporaryStore) Db::name('sys_store')->where('id', $temporaryStore)->delete();
}
