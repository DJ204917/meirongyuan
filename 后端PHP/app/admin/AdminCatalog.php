<?php
declare(strict_types=1);

namespace app\admin;

use app\common\service\AdminIdentity;

/** 声明后台菜单、字段白名单与表单类型。权限在 AdminWorkspace 中执行。 */
final class AdminCatalog
{
    public const MENUS = [
        '门店管理' => ['store', 'store-staff'],
        '员工与权限' => ['staff', 'staff-role', 'staff-grants'],
        '项目配置' => ['homepage', 'category', 'project', 'steps', 'step-product'],
        '产品配置' => ['product'],
        '推荐与话术' => ['recommend', 'script', 'advice'],
        '会员管理' => ['member', 'cards', 'consume', 'point-ledger', 'scan'],
        '订单管理' => ['order', 'refund', 'settlement', 'daily'],
        '营销工具' => ['birthday', 'visit', 'low-card'],
        '积分商城' => ['goods', 'stock', 'exchange'],
        '数据看板' => ['report'],
        '系统设置' => ['settings', 'log'],
    ];

    public const PAGES = [
        'homepage' => ['首页配置','homepage'],
        'store' => ['门店列表','store'], 'store-staff' => ['门店账号','staff'],
        'staff' => ['员工列表','staff'], 'staff-role' => ['角色分配','staff'], 'staff-grants' => ['门店授权','staff'],
        'category' => ['分类','category'], 'project' => ['护理项目','project'], 'steps' => ['工序步骤','steps'],
        'product' => ['产品列表','product'], 'step-product' => ['步骤产品','step-product'],
        'recommend' => ['推荐规则','recommend'], 'script' => ['话术库','script'], 'advice' => ['护理建议','script'],
        'member' => ['档案','member'], 'cards' => ['会员卡','cards'], 'consume' => ['消耗流水','consume'],
        'point-ledger' => ['积分流水','point-ledger'], 'scan' => ['面诊记录','scan'],
        'order' => ['订单查询','order'], 'refund' => ['退款','order'], 'settlement' => ['到店结算','order'], 'daily' => ['日结','daily'],
        'birthday' => ['生日提醒','reminder'], 'visit' => ['到期未到店','reminder'], 'low-card' => ['次卡余额预警','reminder'],
        'goods' => ['商品','goods'], 'stock' => ['库存','goods'], 'exchange' => ['兑换记录','exchange'],
        'report' => ['营业额','report'],
        'settings' => ['运营设置','settings'], 'log' => ['操作日志','log'],
    ];

    public const API = [
        'homepage'=>'project/homepage',
        'store'=>'store/list','staff'=>'staff/list','category'=>'category/list','project'=>'project/list','steps'=>'project/steps',
        'product'=>'product/list','step-product'=>'product/steps','recommend'=>'recommend/list','script'=>'script/list',
        'member'=>'member/list','cards'=>'card/list','consume'=>'member/consume','point-ledger'=>'member/points','scan'=>'member/scans',
        'order'=>'order/list','daily'=>'order/daily','reminder'=>'remind/list','goods'=>'point/goods','exchange'=>'point/exchanges',
        'report'=>'report/summary','settings'=>'store/settings','log'=>'log/list',
    ];

    public const PAY = [0=>'待支付',1=>'微信',2=>'次数卡',3=>'储值卡',4=>'到店现金'];
    public const ORDER = [0=>'待支付',1=>'已支付',2=>'已完成',3=>'已取消',4=>'退款中',5=>'已退款'];
    public const PRODUCT_DELETED = 2;

    public static function fields(): array
    {
        $status = ['状态','enum',[1=>'启用',0=>'停用']];
        $listing = ['状态','enum',[1=>'上架',0=>'下架']];
        $yesNo = [0=>'否',1=>'是'];
        $image = ['图片地址','image',255];
        $sort = ['排序','int',999999];
        return [
            'homepage' => ['name'=>['首页名称','required',100], 'image'=>$image,
                'video'=>['宣传视频（mp4，不超过 20 MB）','video',255], 'subtitle'=>['副标题','text',180],
                'product_id'=>['推荐产品','ref','product'], 'user_id'=>['员工账号','ref','staff'], 'intro'=>['一句话简介','text',40]],
            'store' => ['store_code'=>['门店编码','code',24], 'name'=>['门店名称','required',64], 'address'=>['地址','text',255],
                'phone'=>['联系电话','text',32], 'business_hours'=>['营业时间','text',128], 'sort'=>$sort,'status'=>$status],
            'staff' => ['username'=>['登录账号','code',64], 'name'=>['员工姓名','required',32], 'role'=>['角色','enum',AdminIdentity::ROLES],
                'store_id'=>['归属门店','ref','store'], 'store_ids'=>['授权门店','stores'], 'status'=>$status,'password'=>['密码（6–12个字符）','password']],
            'category' => ['category_code'=>['分类编码','code',32], 'name'=>['分类名称','required',64],
                'parent_id'=>['上级分类','ref','root-category'], 'top'=>['护理板块','enum',[1=>'面部',2=>'身体']],
                'cover_img'=>$image, 'description'=>['简介','text',255], 'sort'=>['分类展示排序（小值优先）','int',999999],'status'=>$listing],
            'project' => ['project_code'=>['项目编码','code',32], 'name'=>['项目名称','required',64], 'category_id'=>['二级分类','ref','sub-category'],
                'cover_img'=>$image,'intro'=>['项目简介','long',6000],'duration_total'=>['参考时长（分钟）','int',9999],
                'cycle_days'=>['推荐周期（天）','int',3650],'need_scan'=>['可选面诊','enum',$yesNo],
                'sort'=>['项目展示排序（小值优先）','int',999999],'status'=>$listing],
            'steps' => ['project_id'=>['所属项目','ref','project'],'step_no'=>['工序序号','int',100],
                'name'=>['工序名称','required',64],'description'=>['工序说明','long',6000],
                'show_duration'=>['向顾客显示时长','enum',[1=>'显示',0=>'隐藏']],
                'sort'=>['工序排序（小值优先）','int',999999],'status'=>$listing],
            'product' => ['product_code'=>['产品编码','code',40],'name'=>['产品名称','required',64],
                'image'=>$image,'unit_price'=>['单价（元）','money'],'duration_min'=>['时长（分钟）','int',9999],
                'skin_types'=>['适用肤质','skins'],'efficacy'=>['功效特性','efficacy'],'point_exchange'=>['可积分兑换','enum',$yesNo],
                'points_need'=>['所需积分','int',100000000],'status'=>$listing],
            'step-product' => ['step_id'=>['工序','ref','steps'],'product_id'=>['产品','ref','product'],
                'price_override'=>['步骤价（空则用产品价）','optional-money'],'duration_override'=>['步骤时长（空则用产品时长）','optional-int',9999],
                'is_default'=>['默认选中','enum',$yesNo],'sort'=>['同工序产品排序（小值优先）','int',999999],'status'=>$listing],
            'recommend' => ['step_id'=>['工序','ref','steps'],'product_id'=>['推荐产品','ref','product'],
                'rule_type'=>['规则类型','enum',[1=>'肤质',2=>'问题项']], 'match_key'=>['匹配键','code',32],'weight'=>['优先级','int',99999],'status'=>$status],
            'script' => ['tpl_type'=>['类型','enum',[1=>'肤质',2=>'问题项',3=>'护理建议',4=>'饮食作息']],
                'match_key'=>['匹配键','code',32],'title'=>['标题','text',64],'content'=>['内容','long',10000],'images'=>$image,
                'priority'=>['优先级','int',99999],'status'=>$status],
            'member' => ['name'=>['姓名','required',32],'phone'=>['手机号（留空保留已有号码）','phone'],'gender'=>['性别','enum',[0=>'未知',1=>'女',2=>'男']],
                'birthday'=>['生日','date'],'beautician_id'=>['服务美容师','ref','beautician'],'source'=>['来源','enum',[1=>'到店',2=>'线上',3=>'转介绍']],
                'remark'=>['备注','text',255],'status'=>$status],
            'goods' => ['name'=>['商品名称','required',64],'image'=>$image,'points_need'=>['兑换积分','int',100000000],
                'stock'=>['库存','int',100000000],'sort'=>$sort,'status'=>$listing],
            'settings' => ['brand_name'=>['品牌名称','required',64],'banner_title'=>['首页标题','text',100],
                'banner_subtitle'=>['首页副标题','text',180],'banner_image'=>['首页横幅图片地址','image',255],
                'banner_video'=>['首页宣传视频地址','video',255],
                'show_duration'=>['时长总开关','enum',[1=>'显示',0=>'隐藏']],
                'point_mall_enabled'=>['积分商城与抵扣','enum',$yesNo],'gift_first'=>['优先扣赠送余额','enum',$yesNo],
                'card_times'=>['次卡默认总次数（0 为手填）','int',100000],
                'card_days'=>['次卡有效天数（0 为不限）','int',36500],
                'card_project'=>['次卡绑定项目','ref','project'],
                'cycle_days'=>['默认护理周期（天）','int',3650],
                'points_earn_rate'=>['每元赠分','int',1000],'points_per_yuan'=>['抵 1 元所需积分','int',100000],
                'points_discount_pct'=>['积分抵扣上限（%）','int',50],
                'cycle_lead_days'=>['护理周期提前提醒（天）','int',60],
                'low_card_threshold'=>['次卡余次提醒阈值','int',100],
                'ai_month_limit'=>['面诊月度额度','int',1000000],'ai_daily_limit'=>['单会员每日面诊次数','int',100],
                'ai_daily_cache'=>['同日检测缓存','enum',$yesNo],
                'birthday_coupon_amount'=>['生日优惠券面额（元）','int',500],
                'card_price_face_5'=>['面部次卡 5 次价格（元）','int',20000],
                'card_price_face_10'=>['面部次卡 10 次价格（元）','int',20000],
                'card_price_body_5'=>['身体次卡 5 次价格（元）','int',20000],
                'card_price_body_10'=>['身体次卡 10 次价格（元）','int',20000],
                'member_benefit_text'=>['会员权益正文','long',10000]],
        ];
    }
}

