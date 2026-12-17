'use strict';
const $ = id => document.getElementById(id);
const roles = {boss:'老板',manager:'店长',front:'前台',beautician:'美容师'};
const skinNames = {dry:'干性',oily:'油性',normal:'中性',mixed:'混合性'};
const efficacyNames = {hydration:'补水保湿',firming:'紧致修护',acne:'控油祛痘',pore:'毛孔护理',spot:'淡斑提亮',redness:'舒缓褪红',cleanse:'深层清洁',brighten:'提亮肤色'};
const productFields = ['name','image','unit_price','duration_min','skin_types','efficacy','status','point_exchange','points_need'];
const projectPages = new Set(['category','project','steps','step-product']);
const pay = ['待支付','微信','次卡','储值卡','到店现金','储值卡 + 微信'];
const orderStates = ['待支付','已支付','已完成','已取消','退款中','已退款'];
const savePaths = {store:'store',staff:'staff',category:'category',project:'project',steps:'project/steps',product:'product',
  'step-product':'product/steps',recommend:'recommend',script:'script',member:'member',goods:'point/goods',settings:'store/settings'};
const actions = {
  settle:['登记已收现金','order/settle',[]],verify:['确认核销','order/verify',[['card_id','会员卡编号（已付款请留空）','number'],['beautician_id','服务美容师编号','number']]],
  refund:['退款 / 刷新结果','order/refund',[['note','退款原因','required'],['cash_returned','已向顾客退回现金','check']]],
  card:['开卡','card/open',[['card_type','卡类型','select',{1:'储值卡',2:'次数卡'}],['amount','本金（元）','text'],['gift','赠送（元）','text'],
    ['times','次数','number'],['project_id','限用项目编号（可空）','number'],['expire_at','有效期','date'],['note','开卡备注','required']]],
  recharge:['充值','card/recharge',[['amount','本金（元）','text'],['gift','赠送（元）','text'],['note','充值备注','required']]],
  'member-recharge':['储值卡充值','member/recharge',[['amount','充值金额（元）','required'],['card_id','储值卡编号（仅多张卡时填写）','number'],['note','充值备注','required']]],
  adjust:['调整卡项','card/adjust',[['amount','本金变动','text'],['gift','赠送变动','text'],['times','次数变动','number'],['note','调整原因','required']]],
  points:['调整积分','point/adjust',[['delta','积分变动','required'],['note','调整原因','required']]],
  done:['处理提醒','remind/done',[['status','处理结果','select',{1:'已联系',2:'已忽略'}]]],
  redeem:['确认领取','point/redeem',[['code','领取码','required']]],
};
const labels={id:'编号',store_id:'门店',member_id:'会员编号',display_id:'顾客 ID',created_at:'创建时间',updated_at:'更新时间',role:'角色',phone_masked:'手机号',
  status:'状态',last_login_at:'上次登录',project_id:'项目编号',card_no:'卡号',store_scope:'适用门店',member_name:'会员',duration_min:'时长',
  before_json:'变更前',after_json:'变更后',script_snapshot:'面诊报告',issue_json:'问题项',metrics_json:'指标',statusText:'状态',
  step_no:'工序序号',step_name:'工序',product_name:'产品',amount:'金额',total_amount:'合计',discount_amount:'优惠',pay_amount:'应付',
  pay_type:'支付方式',payment_simulated:'模拟支付',requested_pay_type:'下单选择',revenue:'营业额（含模拟）',
  non_simulated_revenue:'实收及储值扣款',simulated_revenue:'模拟微信金额',store_name:'门店',orders:'完成单数',visits:'到店人次',new_members:'新增会员',
  card_balance:'储值余额',card_times:'次卡余次',exchange_no:'兑换号',redeemed_at:'领取时间',points_used:'使用积分',source:'来源',
  note:'备注',reference:'关联单据'};
const headline={report:'营业额按到店确认日统计（扫码核销或登记已收现金当日计入），成交额按付款日另列。两项均包含本地模拟支付，模拟微信金额单列。',daily:'按实际收退款日期对账',
  homepage:'首页配置按总部默认与门店维护。老板可在顶部数据范围选择「总部 / 全部门店」维护总部默认横幅与轮播入口，选择具体门店可覆盖各模块/轮播屏或恢复跟随总部；推荐项目与门店团队按门店维护。',
  category:'管理面部、身体护理及下属分类。展示排序数值越小，同层分类越靠前。',
  project:'护理项目是一套可选购的服务。展示排序只影响同分类内项目卡片的先后。',
  steps:'工序排序数值越小越靠前。上架工序按顾客实际顺序自动编号。新增工序可在配齐产品后上架。',
  'step-product':'为工序配置可选产品、默认项和专用价格。步骤价和时长留空时沿用产品资料。',
  settings:'配置作用于当前数据范围'};
const durationHint = '时长开关只控制顾客端显示。门店时长总开关关闭时，各步时长均隐藏。任一上架工序隐藏时长时，项目详情也隐藏参考总时长。';
const state={session:null, page:'', store:'', project:'', q:'', index:1, generation:0, dates:{}, columns:{}};

function element(tag,text,classes) {
  const item=document.createElement(tag);
  if(text!==undefined && text!==null) item.textContent=text;
  if(classes) item.className=classes;
  return item;
}
function button(text,action,classes) {
  const item=element('button',text,classes);
  item.type='button';
  item.addEventListener('click',action);
  return item;
}
function idempotencyKey() {
  return Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('');
}
async function api(path,body) {
  const options={cache:'no-store',headers:{'Accept':'application/json'}};
  if(body){
    options.method='POST';
    if(state.session) options.headers['X-CSRF-Token']=state.session.csrf;
    if(body instanceof FormData) options.body=body;
    else {
      options.headers['Content-Type']='application/json';
      options.body=JSON.stringify({...body,request_id:body.request_id||idempotencyKey()});
    }
  }
  const response=await fetch('/api/a/'+path,options);
  const data=await response.json();
  if(data.code!==0){
    if(response.status===401 && state.session) showLogin();
    throw Error(data.msg||'请求失败，请重试');
  }
  return data.data;
}
function query(params={}) {
  return new URLSearchParams({...params,store_id:state.store,view:state.page}).toString();
}
function message(text,error=false) {
  $('notice').hidden=!text;
  $('notice').className=error?'error':'';
  $('notice').textContent=text;
}
function showLogin() {
  state.session=null;
  $('workspace').hidden=true;
  $('login').hidden=false;
  if($('dialog').open) $('dialog').close();
}
function selectPage(key,project='') {
  if(!state.session.pages[key] || !Object.values(state.session.menu).flat().includes(key)) return;
  state.page=key;state.project=String(project);state.q='';state.index=1;state.dates={};
  history.replaceState(null,'','#'+key);
  renderNavigation();
  load();
}
function renderNavigation() {
  const nav=$('navigation');
  const before=new Set([...nav.querySelectorAll('details[open] summary')].map(x=>x.textContent));
  nav.replaceChildren();
  function pageLink(key,title) {
    const link=element('a',title);
    link.href='#'+key;
    if(key===state.page) link.setAttribute('aria-current','page');
    link.addEventListener('click',event=>{event.preventDefault();selectPage(key)});
    return link;
  }
  for(const [name,keys] of Object.entries(state.session.menu)){
    if(keys.length===1 && keys[0]==='report'){
      nav.append(pageLink('report',name));
      continue;
    }
    const group=element('details');
    group.open=keys.includes(state.page)||before.has(name);
    group.append(element('summary',name));
    for(const key of keys) group.append(pageLink(key,state.session.pages[key][0]));
    nav.append(group);
  }
}
async function start() {
  const session=await api('session');
  state.session=session;
  const selector=$('store');
  selector.replaceChildren(new Option(session.user.role==='boss'?'总部 / 全部门店':'全部授权门店',''));
  session.stores.filter(store=>Number(store.status)===1).forEach(store=>selector.add(new Option(store.name,store.id)));
  state.store=session.user.role==='boss'?'':String(session.stores.find(x=>Number(x.status)===1)?.id||'');
  selector.value=state.store;
  $('user').textContent=session.user.name+' · '+roles[session.user.role];
  $('login').hidden=true;$('workspace').hidden=false;
  const pages=Object.values(session.menu).flat();
  let initial=decodeURIComponent(location.hash.slice(1));
  if(initial==='store-info') initial='store';
  if(['sales','visits','new-members','card-assets'].includes(initial)) initial='report';
  if(['product-image','product-price','product-duration','product-skin'].includes(initial)) initial='product';
  if(initial==='sort'||initial==='duration') initial='steps';
  const target=pages.includes(initial)?initial:pages.includes('report')?'report':pages[0];
  if(target) selectPage(target);else message('当前账号暂无可用业务菜单',true);
}
function display(key,value,resource) {
  if(resource==='staff' && key==='store_ids') return value.map(id=>display('store_id',id,resource)).join('、')||'—';
  if(resource==='goods' && key==='points_need') return Number(value).toLocaleString('zh-CN');
  if(key==='customer_step_no') return value==null?'—':'第 '+value+' 步';
  if(key==='price_override'||key==='duration_override'){
    if(value==null||value==='') return key==='price_override'?'沿用产品价':'沿用产品时长';
  }
  if(value===null||value===undefined||value==='') return '—';
  if(key==='store_id') return state.session.stores.find(s=>String(s.id)===String(value))?.name||String(value);
  if(key==='role') return roles[value]||value;
  if(key==='skin_types') return String(value).split(',').map(skin=>skinNames[skin]||skin).join('、');
  if(key==='efficacy') return String(value).split(',').filter(Boolean).map(key=>efficacyNames[key]||key).join('、')||'—';
  if(key==='pay_type'||key==='requested_pay_type') return pay[value]||value;
  if(key==='payment_simulated') return Number(value) ? '模拟 · 未收款' : '—';
  if(key==='action_type') return Number(value)===1?'收款':'退款';
  if(key==='card_type') return Number(value)===1?'储值卡':'次数卡';
  if(key==='status'){
    if(resource==='order') return orderStates[value]||value;
    if(resource==='product' || resource==='goods' || projectPages.has(resource)) return Number(value)===1?'上架':'下架';
    if(resource==='exchange') return ['待领取','已领取','已取消'][value]||value;
    if(resource==='reminder') return ['待处理','已联系','已忽略'][value]||value;
    if(resource==='scan') return Number(value)===1?'成功':'失败';
    return ['停用','启用','已用完'][value]||value;
  }
  if(key==='top') return Number(value)===1?'面部':'身体';
  if(key==='show_duration') return Number(value)?'显示':'隐藏';
  if(key==='is_default') return Number(value)?'是':'否';
  if(typeof value==='object') return JSON.stringify(value);
  return String(value);
}
function table(columns,rows,resource,onOpen) {
  if(!rows.length) return element('div','当前范围暂无记录','empty');
  const wrapper=element('div',null,'table-scroll');const table=element('table');
  if(resource==='homepage'||resource==='goods') table.className=resource+'-table';
  const thead=element('thead');const titles=element('tr');
  Object.values(columns).forEach(x=>titles.append(element('th',x)));
  if(onOpen) titles.append(element('th','操作'));
  thead.append(titles);table.append(thead);
  const body=element('tbody');
  for(const row of rows){
    const tr=element('tr');
    for(const key of Object.keys(columns)){
      const cell=element('td');
      if(key==='image' && ['product','homepage','goods'].includes(resource)) cell.append(productImage(row.image,row.name));
      else if(key==='video' && resource==='homepage'){
        if(row.video){
          const preview=element('video',null,'row-video');
          preview.src=row.video;
          preview.muted=true;
          preview.controls=true;
          preview.preload='metadata';
          cell.append(preview);
        } else cell.append(document.createTextNode('—'));
      }
      else {
        const value=display(key,row[key],resource);
        cell.append(key==='status'?element('span',value,'tag'):document.createTextNode(value));
        cell.title=value;
      }
      tr.append(cell);
    }
    if(onOpen){
      const cell=element('td');
      cell.append(button('查看',()=>onOpen(row)));
      if(resource==='staff' && row.read_only) cell.append(' ',element('span','只读','tag'));
      if(resource==='project') cell.append(' ',button('配置工序',()=>selectPage('steps',row.id)));
      tr.append(cell);
    }
    body.append(tr);
  }
  table.append(body);wrapper.append(table);return wrapper;
}
function searchBar(resource,projects) {
  const form=element('form',null,'toolbar');
  const search=element('input');search.type='search';search.placeholder=resource==='member'?'顾客 ID / 姓名 / 会员号 / 手机号':(resource==='order'&&state.page==='order'?'订单号 / 顾客 ID / 会员号 / 姓名':'搜索当前列表');search.value=state.q;search.maxLength=80;
  const submit=element('button','查询');submit.type='submit';
  if(projects){
    const filter=element('select');
    filter.setAttribute('aria-label','按护理项目筛选');
    filter.add(new Option('全部护理项目',''));
    for(const project of projects) filter.add(new Option(project.name,project.id));
    filter.value=state.project;
    filter.addEventListener('change',()=>{state.project=filter.value;state.q=search.value.trim();state.index=1;load()});
    form.append(filter);
  }
  form.append(search,submit);
  form.addEventListener('submit',event=>{event.preventDefault();state.q=search.value;state.index=1;load();});
  if(resource==='member'&&['boss','manager'].includes(state.session.user.role)){
    const link=element('a','导出 CSV','link-button');link.href='/api/a/member/export';form.append(link,button('导入会员',importMembers));
  }
  return form;
}
async function load(keepMessage=false) {
  if(!state.session||!state.page) return;
  const version=++state.generation;
  const [title,resource]=state.session.pages[state.page];
  $('create').textContent=resource==='product'?'新增产品':projectPages.has(resource)?'新增'+title:'新增';
  const path=state.session.api[resource];
  $('title').textContent=title;
  const group=Object.entries(state.session.menu).find(([,keys])=>keys.includes(state.page));
  $('breadcrumb').textContent=(group?.[0]||'后台')+' / '+title;
  $('subtitle').textContent=headline[state.page]||'';
  $('view').replaceChildren(element('div','正在读取业务数据…','panel empty'));
  $('create').hidden=true;
  if(!keepMessage) message('');
  if(resource==='homepage'&&!state.store&&state.session.user.role!=='boss'){
    const panel=element('section',null,'panel empty store-pick');
    panel.append(element('h2','请选择门店'),
      element('p','首页配置按门店维护：请在顶部「数据范围」选择门店后查看与修改该店的横幅视频、轮播入口、推荐位产品与门店团队。'));
    const actions=element('div',null,'store-pick-actions');
    state.session.stores.filter(store=>Number(store.status)===1).forEach(store=>{
      actions.append(button(store.name,()=>{state.store=String(store.id);$('store').value=state.store;state.project='';state.index=1;load();},'primary'));
    });
    panel.append(actions);
    $('view').replaceChildren(panel);
    return;
  }
  try{
    const data=await api(path+'?'+query({q:state.q,page:state.index,project_id:state.project,...state.dates}));
    if(version!==state.generation||!state.session)return;
    if(resource==='homepage'){
      $('view').replaceChildren(homepageView(data,state.store));
      return;
    }
    if(resource==='settings') return settings(data);
    if(data.report) return report(data.report,resource);
    state.columns=data.columns;
    const panel=element('section',null,'panel');
    panel.append(searchBar(resource,data.projects),table(data.columns,data.rows,resource,row=>openRecord(resource,path,row.id)));
    if(resource==='steps') {
      const guide=element('details',null,'catalog-guide');
      guide.append(element('summary','时长开关说明'),element('p',durationHint));
      panel.append(guide);
    }
    const pager=element('div',null,'pager');
    const prev=button('上一页',()=>{state.index--;load()});prev.disabled=data.page<=1;
    const next=button('下一页',()=>{state.index++;load()});next.disabled=!data.has_more;
    pager.append(prev,element('span','第 '+data.page+' 页'),next);panel.append(pager);
    $('view').replaceChildren(panel);
    const primary=['store','staff','category','project','steps','product','step-product','recommend','script','member','goods'].includes(state.page);
    $('create').hidden=!data.can_create||!primary;
    $('create').onclick=()=>openRecord(resource,path);
  }catch(e){
    if(version===state.generation){const empty=element('div',null,'panel empty');empty.append(element('p',e.message),button('重试',()=>load()));$('view').replaceChildren(empty);}
  }
}
async function allStoreRows(path,store) {
  const rows=[];
  for(let page=1;;page++){
    const data=await api(path+'?store_id='+encodeURIComponent(store)+'&page='+page);
    rows.push(...data.rows);
    if(!data.has_more) return rows;
  }
}
async function editHomepage(row,store) {
  const scope=store?state.session.stores.find(s=>String(s.id)===String(store))?.name:'总部默认';
  let fields;let options=null;
  if(row.kind==='feature'){
    const rows=await allStoreRows('product/list',store);
    options={product_id:rows.filter(r=>Number(r.status)===1).map(r=>({id:r.id,name:r.name+'　¥'+r.unit_price}))};
    fields={product_id:['推荐产品（限产品列表上架产品，留空清空槽位）','ref','product'],
      image:['覆盖图片（留空用产品原图）','image',255]};
  }else if(row.kind==='team'){
    const role=['manager','front','beautician','beautician'][-row.id-5];
    const roleName={manager:'店长',front:'前台',beautician:'美容师'}[role];
    const rows=await allStoreRows('staff/list',store);
    options={user_id:rows.filter(r=>r.role===role&&Number(r.status)===1).map(r=>({id:r.id,name:r.name}))};
    fields={user_id:['员工账号（限本店在职'+roleName+'，留空清空槽位）','ref','staff'],
      intro:['一句话简介（40 字内，留空用角色模板）','text',40],
      image:['覆盖形象照（留空用角色默认）','image',255]};
  }else{
    const banner=row.kind==='banner';
    fields={name:[banner?'横幅标题':'入口名称','required',100],
      subtitle:[banner?'副标题':'副标题 / 简介（留空沿用分类简介）','text',180],
      image:['图片地址（也可粘贴 HTTPS 链接）','image',255],
      video:['宣传视频（mp4，不超过 20 MB，留空回落图片）','video',255]};
  }
  const form=dataForm(fields,row,options,async(values,request_id)=>{
    const changed=Object.fromEntries(Object.entries(values).filter(([key,value])=>String(value).trim()!==String(row[key]??'')));
    if(!Object.keys(changed).length){$('dialog').close();return;}
    await api('project/homepage/save',{id:row.id,store_id:store,fields:changed,request_id});
    $('dialog').close();message('首页配置已保存');load(true);
  },'保存',{imageStore:store,largePreview:true,imageName:row.position});
  if(row.kind==='feature'){
    const select=form.elements.product_id;
    select.required=false;
    select.options[0].text='请选择或留空';
  }
  dialog(scope+' · '+row.position,form);
}
async function resetHomepage(row,store,label) {
  const scope=store?state.session.stores.find(item=>String(item.id)===String(store))?.name:'当前门店';
  if(!window.confirm(`确定将 ${scope} 的「${label}」恢复为跟随总部默认吗？本店对该位置的覆盖设置将被清除。`)) return;
  try{
    await api('project/homepage/reset',{store_id:store,id:row.id});
    message('已恢复跟随总部');load(true);
  }catch(e){message(e.message,true)}
}
const homepageOverrideLabels={name:'名称',image:'图片',subtitle:'副标题/简介',video:'视频'};
function homepageOverrideText(row) {
  return Object.keys(row.overridden||{}).filter(key=>row.overridden[key]).map(key=>homepageOverrideLabels[key]||key).join('、');
}
function homepageStatus(row,headquarters) {
  const label=headquarters?'总部默认':(row.customized?'门店自定义':'沿用总部');
  const tone=headquarters?'default':(row.customized?'custom':'inherit');
  return element('span',label,'homepage-status '+tone);
}
function homepageModule(title,hint,body) {
  const module=element('section',null,'homepage-module');
  const head=element('div',null,'homepage-module-head');
  head.append(element('h2',title),element('p',hint||''));
  const content=element('div',null,'homepage-module-body');
  if(Array.isArray(body)) body.forEach(node=>node&&content.append(node));
  else if(body) content.append(body);
  module.append(head,content);
  return module;
}
function homepageRowActions(row,store,headquarters,label) {
  const actions=element('div',null,'homepage-actions');
  actions.append(button('编辑',()=>editHomepage(row,store),'primary'));
  if(!headquarters&&row.customized) actions.append(button('恢复跟随总部',()=>resetHomepage(row,store,label)));
  return actions;
}
function homepageBannerRow(row,store,headquarters) {
  const container=element('div',null,'homepage-banner');
  const media=element('div',null,'homepage-banner-media');
  media.append(productImage(row.image,row.name));
  if(row.video){
    const video=element('div',null,'homepage-banner-video');
    video.append(promoVideoPreview(row.video));
    media.append(video);
  }
  const info=element('div',null,'homepage-banner-info');
  const titleLine=element('div',null,'homepage-row-title');
  titleLine.append(element('strong',row.name||'未设置标题'),homepageStatus(row,headquarters));
  info.append(titleLine,
    element('p',row.subtitle||'未设置副标题','homepage-row-summary'),
    element('p',row.video?'宣传视频：'+row.video:'未配置宣传视频，按图片展示','homepage-meta'));
  if(!headquarters&&row.customized) info.append(element('p','已覆盖：'+homepageOverrideText(row),'homepage-meta'));
  container.append(media,info,homepageRowActions(row,store,headquarters,'顶部横幅'));
  return container;
}
function homepageCarouselBody(slides,store,headquarters) {
  const workbench=element('div',null,'carousel-workbench');
  const preview=element('div',null,'carousel-preview');
  const tabs=element('div',null,'carousel-tabs');
  const stage=element('div',null,'carousel-stage');
  const list=element('div',null,'homepage-list');
  let active=slides[0].top;
  function renderStage() {
    const row=slides.find(item=>item.top===active)||slides[0];
    const card=element('div',null,'carousel-card');
    const media=element('div',null,'carousel-card-media');
    media.append(productImage(row.image,row.name));
    if(row.video) media.append(element('span','视频','carousel-video-badge'));
    const copy=element('div',null,'carousel-card-copy');
    const titleRow=element('div',null,'carousel-card-title');
    titleRow.append(element('strong',row.name));
    const arrow=element('span',null,'carousel-card-arrow');
    arrow.setAttribute('aria-hidden','true');
    titleRow.append(arrow);
    copy.append(titleRow,element('p',row.subtitle||row.description||'未设置简介','carousel-card-desc'));
    card.append(media,copy);
    const nodes=[card];
    if(slides.length>1){
      const dots=element('div',null,'carousel-dots-preview');
      slides.forEach(item=>dots.append(element('span',null,'carousel-dot'+(item.top===active?' active':''))));
      nodes.push(dots);
    }else nodes.push(element('p','当前仅 1 屏，不自动轮播且不显示指示点','homepage-meta'));
    stage.replaceChildren(...nodes);
  }
  function select(top) {
    active=top;
    [...tabs.children].forEach(tab=>tab.classList.toggle('active',tab.dataset.top===top));
    renderStage();
  }
  slides.forEach(row=>{
    const tab=button(row.top==='face'?'面部护理':'身体护理',()=>select(row.top),'carousel-tab');
    tab.dataset.top=row.top;
    tab.classList.toggle('active',row.top===active);
    tabs.append(tab);
    const slide=element('div',null,'homepage-slide');
    const info=element('div',null,'homepage-slide-info');
    const titleLine=element('div',null,'homepage-row-title');
    titleLine.append(element('strong',row.position),homepageStatus(row,headquarters));
    info.append(titleLine,
      element('p',row.name+' · '+(row.subtitle||row.description||'未设置简介'),'homepage-row-summary'));
    if(!headquarters&&row.customized) info.append(element('p','已覆盖：'+homepageOverrideText(row),'homepage-meta'));
    slide.append(info,homepageRowActions(row,store,headquarters,row.position));
    list.append(slide);
  });
  renderStage();
  preview.append(tabs,stage);
  workbench.append(preview,list);
  return workbench;
}
function homepageSlotGrid(rows,store) {
  const grid=element('div',null,'slot-grid');
  rows.forEach(row=>{
    const card=element('div',null,'slot-card');
    const media=element('div',null,'slot-card-media');
    media.append(productImage(row.image,row.name));
    const body=element('div',null,'slot-card-body');
    body.append(element('strong',row.position),element('p',row.name||'未配置','homepage-row-summary'));
    if(row.intro) body.append(element('p',row.intro,'homepage-meta'));
    card.append(media,body,homepageRowActions(row,store,false,row.position));
    grid.append(card);
  });
  return grid;
}
function homepageView(data,store) {
  const headquarters=data.mode==='headquarters';
  const rows=data.rows||[];
  const banner=rows.find(row=>row.kind==='banner');
  const slides=rows.filter(row=>row.kind==='category');
  const features=rows.filter(row=>row.kind==='feature');
  const team=rows.filter(row=>row.kind==='team');
  const storeName=state.session.stores.find(item=>String(item.id)===String(store))?.name||'当前门店';
  const wrap=element('div',null,'homepage-config');
  const scope=element('section',null,'homepage-scope');
  scope.append(element('h2',headquarters?'当前范围：总部默认':'当前范围：'+storeName),
    element('p',headquarters
      ?'总部默认供全部门店沿用，可维护顶部横幅与首页轮播入口（面部护理 / 身体护理）。在顶部「数据范围」选择具体门店后，可为该店覆盖或恢复跟随总部；推荐项目与门店团队按门店单独维护。'
      :'顶部横幅与轮播入口未自定义的字段沿用总部默认；本店可覆盖并随时「恢复跟随总部」。推荐项目与门店团队按本店维护。'));
  wrap.append(scope);
  if(banner) wrap.append(homepageModule('顶部横幅','顾客端首页顶部展示的品牌横幅，可配置图片与 mp4 宣传视频；未配置视频或播放失败时回落图片。',homepageBannerRow(banner,store,headquarters)));
  if(slides.length) wrap.append(homepageModule('首页轮播入口','面部护理与身体护理两屏合并为一张卡片：每 3 秒自动切换，支持左右滑动；点击当前屏进入对应分类页。名称仅影响首页卡片，分类页标题仍取分类管理。',homepageCarouselBody(slides,store,headquarters)));
  if(headquarters){
    wrap.append(homepageModule('推荐项目与门店团队','推荐项目与门店团队按门店单独维护。请在顶部「数据范围」选择具体门店后配置。',element('p','总部默认不包含推荐项目与门店团队。','homepage-meta')));
  }else{
    if(features.length) wrap.append(homepageModule('推荐项目','首页推荐位展示上架产品；选择门店后在对应槽位配置产品与覆盖图。',homepageSlotGrid(features,store)));
    if(team.length) wrap.append(homepageModule('门店团队','首页展示门店在职成员的形象照与简介；留空时使用角色默认形象与模板简介。',homepageSlotGrid(team,store)));
  }
  return wrap;
}
function dialog(title,content) {
  $('dialog-title').textContent=title;$('dialog-content').replaceChildren(content);
  if(!$('dialog').open) $('dialog').showModal();
}
function productImage(value,name) {
  const placeholder=element('span','暂无图片','image-placeholder');
  const source=String(value||'').trim();
  if(!/^(?:https:\/\/[^/\s]+\/\S+|\/(?:assets\/photos\/[a-z0-9_-]+|uploads\/catalog\/[a-f0-9]{32})\.(?:jpg|png|webp))$/i.test(source)) return placeholder;
  const image=element('img');
  image.alt=name||'图片预览';
  const show=button('',()=>showProductImage(source,name),'image-thumb');
  show.setAttribute('aria-label','放大查看'+(name||'')+'图片');
  show.append(image);
  image.addEventListener('error',()=>show.replaceWith(placeholder),{once:true});
  image.src=source;
  return show;
}
function showProductImage(source,name) {
  const preview=element('dialog',null,'image-dialog');
  const title=name||'产品图';
  preview.setAttribute('aria-label',title);
  const header=element('div',null,'dialog-title');
  header.append(element('h2',title),button('关闭',()=>preview.close(),'quiet'));
  const image=element('img',null,'image-full');
  image.alt=title;
  image.src=source;
  preview.append(header,image);
  preview.addEventListener('close',()=>preview.remove(),{once:true});
  document.body.append(preview);
  preview.showModal();
}
function productImageUpload(address,name,store,run) {
  const pickup=address.form.elements.pickup_store;
  const container=element('div',null,'product-image-tools wide');
  const preview=element('div');
  const render=()=>preview.replaceChildren(productImage(address.value,name.value));
  const label=element('label','从电脑选择图片');
  const file=element('input');
  file.type='file';
  file.accept='image/jpeg,image/png,image/webp';
  const hint=element('span','支持 JPG、PNG、WebP，最大 2 MB');
  hint.setAttribute('role','status');
  label.append(file,hint);
  container.append(preview,label);
  address.placeholder='粘贴 HTTPS 图片地址';
  address.addEventListener('change',()=>{hint.textContent='支持 JPG、PNG、WebP，最大 2 MB';render()});
  file.addEventListener('change',async()=>{
    const selected=file.files[0];
    if(!selected)return;
    await run(async()=>{
      hint.textContent='支持 JPG、PNG、WebP，最大 2 MB';
      if(selected.size>2*1024*1024)throw Error('图片不能超过 2 MB');
      if(pickup && !pickup.value && state.session.user.role!=='boss'){
        pickup.focus();
        throw Error('请先选择领取门店');
      }
      const data=new FormData();
      data.set('image',selected);
      data.set('store_id',pickup?.value||store);
      file.disabled=true;
      address.readOnly=true;
      hint.textContent='正在上传…';
      try{
        const uploaded=await api('product/image',data);
        address.value=uploaded.image;
        render();
        hint.textContent='已上传，点击「保存」后生效';
      }catch(e){
        hint.textContent='上传失败，请重新选择图片';
        throw e;
      }finally{file.disabled=false;address.readOnly=false}
    });
    file.value='';
  });
  render();
  return container;
}
function promoVideoPreview(value) {
  const source=String(value||'').trim();
  if(!/^(?:https:\/\/[^/\s]+\/\S+\.mp4|\/(?:assets|uploads)\/video\/[A-Za-z0-9_.-]+\.mp4)$/i.test(source)) return element('span','暂无宣传视频','image-placeholder');
  const video=element('video',null,'preview-video');
  video.src=source;
  video.muted=true;
  video.controls=true;
  video.preload='metadata';
  video.playsInline=true;
  return video;
}
function promoVideoUpload(address,store,run) {
  const container=element('div',null,'product-image-tools wide');
  const preview=element('div');
  const render=()=>preview.replaceChildren(promoVideoPreview(address.value));
  const label=element('label','从电脑选择视频');
  const file=element('input');
  file.type='file';
  file.accept='video/mp4';
  const hint=element('span','支持 mp4，最大 20 MB；留空则横幅回落图片、入口屏回落封面');
  hint.setAttribute('role','status');
  label.append(file,hint);
  container.append(preview,label);
  address.placeholder='粘贴 HTTPS 或本地 mp4 地址，留空回落图片/封面';
  address.addEventListener('change',()=>{hint.textContent='支持 mp4，最大 20 MB；留空则横幅回落图片、入口屏回落封面';render()});
  file.addEventListener('change',async()=>{
    const selected=file.files[0];
    if(!selected)return;
    await run(async()=>{
      hint.textContent='支持 mp4，最大 20 MB；留空则横幅回落图片、入口屏回落封面';
      if(selected.size>20*1024*1024)throw Error('视频不能超过 20 MB');
      const data=new FormData();
      data.set('video',selected);
      data.set('store_id',store);
      file.disabled=true;
      address.readOnly=true;
      hint.textContent='正在上传…';
      try{
        const uploaded=await api('homepage/video',data);
        address.value=uploaded.video;
        render();
        hint.textContent='已上传，点击「保存」后生效';
      }catch(e){
        hint.textContent='上传失败，请重新选择视频';
        throw e;
      }finally{file.disabled=false;address.readOnly=false}
    });
    file.value='';
  });
  render();
  return container;
}
function formControl(key,definition,value,options=[]){
  const [label,type,arg]=definition;
  const node=element('label',label);
  let input;
  if(type==='enum'||type==='select'||type==='ref'||type==='stores'||type==='skins'||type==='efficacy'){
    input=element('select');
    input.multiple=type==='stores'||type==='skins'||type==='efficacy';
    if(type==='ref') input.add(new Option('请选择或留空',''));
    if(type==='enum'&&key==='role'){
      const placeholder=new Option('请选择角色','');
      placeholder.disabled=true;
      input.add(placeholder);
    }
    const entries=type==='ref'||type==='stores'?options.map(x=>[x.id,x.name]):
      Object.entries(type==='skins'?skinNames:type==='efficacy'?efficacyNames:arg);
    for(const [id,name] of entries) input.add(new Option(name,id));
    if(input.multiple){const selected=Array.isArray(value)?value:String(value||'').split(',');[...input.options].forEach(o=>o.selected=selected.map(String).includes(o.value));}
    else if(value!==undefined&&value!==null) input.value=String(Number.isNaN(value)?'':typeof value==='boolean'?Number(value):value);
    else if(type==='enum' && key==='role') input.value='';
    else if(type==='enum' && key==='status') input.value='1';
    if(type==='ref') input.value=value?String(value):'';
  }else{
    input=element(type==='long'?'textarea':'input');
    if(type==='long'){node.className='wide';input.rows=4;}
    else input.type=type==='check'?'checkbox':type==='password'?'password':type==='date'?'date':type==='int'||type==='optional-int'||type==='number'?'number':'text';
    if(input.type==='number' && arg) input.max=arg;
    if(input.type==='password') input.autocomplete='new-password';
    if(input.type==='password'&&key==='password'){input.minLength=6;input.maxLength=12;input.title='密码长度为 6–12 个字符';}
    else if(typeof arg==='number'&&input.type==='text') input.maxLength=arg;
    if(type!=='check') input.value=value??(type==='int'||type==='money'?'0':'');
  }
  input.name=key;
  input.required=type==='required'||type==='code'||(type==='enum'&&key==='role');
  if(definition[3]==='readonly'){
    input.disabled=true;input.title='仅总管理员可修改';
    node.append(element('small','仅总管理员可修改'));
  }
  node.append(input);
  if(type==='image' && typeof value==='string' && /^https:\/\//.test(value)){
    const img=element('img',null,'preview-image');img.src=value;img.alt='当前图片';node.append(img);
  }
  return node;
}
function dataForm(fields,record,options,onSave,text,{add,remove,imageStore,appendStep=false,largePreview=false,imageName=''}={}) {
  const form=element('form');const grid=element('div',null,'fields');
  for(const [key,definition] of Object.entries(fields)) grid.append(formControl(key,definition,record?.[key],options?.[key]));
  const error=element('p',null,'error');error.hidden=true;
  const row=element('div',null,'form-actions');const save=element('button',text||'保存','primary');save.type='submit';
  const requestId=idempotencyKey();
  const removeButton=remove?button('删除',()=>run(remove),'danger'):null;
  const addButton=add?button('新增',add):null;
  if(addButton)row.append(addButton);
  if(removeButton)row.append(removeButton);
  row.append(save);form.append(grid,error,row);
  const buttons=[save,removeButton,addButton].filter(Boolean);
  async function run(action) {
    if(save.disabled)return;
    buttons.forEach(item=>item.disabled=true);
    error.hidden=true;
    try{await action()}catch(e){error.textContent=e.message;error.hidden=false}
    finally{buttons.forEach(item=>item.disabled=false)}
  }
  const imageKey=fields.image?'image':fields.banner_image?'banner_image':null;
  if(imageStore!==undefined && imageKey){
    const address=form.elements[imageKey];
    const preview=form.querySelector('.preview-image');
    if(preview)preview.remove();
    const label=address.closest('label');
    label.classList.add('wide');
    const uploader=productImageUpload(address,form.elements.name||{value:imageName||'首页横幅'},imageStore,run);
    if(largePreview){
      form.classList.add('image-form');
      if(!fields.pickup_store && form.elements.name) form.elements.name.closest('label').classList.add('wide');
      label.before(uploader);
    }else label.after(uploader);
  }
  const videoKey=fields.video?'video':fields.banner_video?'banner_video':null;
  if(imageStore!==undefined && videoKey){
    const address=form.elements[videoKey];
    const label=address.closest('label');
    label.classList.add('wide');
    label.after(promoVideoUpload(address,imageStore,run));
  }
  if(appendStep && fields.sort) {
    form.elements.sort.value='';
    form.elements.sort.placeholder='留空排在当前项目末尾';
  }
  for(const [key,ref] of [['project_id','project'],['step_id','steps'],['product_id','product'],['pickup_store','store']]){
    if(fields[key]?.[1]!=='ref'||fields[key][2]!==ref) continue;
    const select=form.elements[key];
    select.required=true;
    select.options[0].text='请选择';
  }
  form.addEventListener('submit',async(event)=>{
    event.preventDefault();
    const payload={};
    for(const [key,[,type]] of Object.entries(fields)){
      const input=form.elements[key];
      let value=input.multiple?[...input.selectedOptions].map(o=>o.value):input.value;
      if(type==='skins'||type==='efficacy') value=value.join(',');
      if(type==='check') value=input.checked;
      if((type==='number'||type==='text')&&value===''&&['amount','gift','times'].includes(key)) value='0';
      if(appendStep&&key==='sort'&&value==='') continue;
      payload[key]=value;
    }
    await run(()=>onSave(payload,requestId));
  });
  return form;
}
function detail(record,resource) {
  const list=element('dl',null,'record');
  for(const [key,value] of Object.entries(record)){
    if(['actions','items','read_only'].includes(key)||value===null||value==='')continue;
    let text=labels[key]||state.columns[key]||key.replaceAll('_',' ');
    if(resource==='order'&&key==='member_name') text='会员姓名';
    if(resource==='order'&&key==='member_id') text='内部会员编号';
    const info=element('div'),valueNode=element('dd');
    if(key==='image' && resource==='goods') valueNode.append(productImage(value,record.name));
    else valueNode.textContent=display(key,value,resource);
    info.append(element('dt',key==='store_ids'?'授权门店':text),valueNode);list.append(info);
  }
  const section=element('section');section.append(list);
  if(record.items?.length) section.append(table({step_no:'顺序',step_name:'工序',product_name:'产品',amount:'金额'},record.items,'',null));
  return section;
}
async function openRecord(resource,path,id) {
  const product=resource==='product';
  const goods=resource==='goods' && state.page==='goods';
  const editableCatalog=product||goods||projectPages.has(resource);
  const entity=({product:'产品',goods:'积分商品',category:'分类',project:'护理项目',steps:'工序','step-product':'步骤产品'})[resource];
  const title=editableCatalog?(id?'编辑':'新增')+entity:(id?'记录详情':'新增'+$('title').textContent);
  const store=state.store;
  const project=state.project;
  dialog(title,element('p','正在加载…'));
  try{
    const data=await api(path+'?'+query(id?{id}:{form:1}));
    const record=data.record||{};
    const definitions=data.fields||{};
    let fields=product?Object.fromEntries(productFields.filter(key=>key in definitions).map(key=>[key,definitions[key]])):definitions;
    const formActions=product?{imageStore:store}:{appendStep:resource==='steps'&&!id};
    const goodsStore=goods ? String(record.store_id||store) : '';
    if(goods){
      formActions.imageStore=goodsStore;
      formActions.largePreview=true;
      fields.image=['图片地址（也可粘贴 HTTPS 链接）','image',255];
      if(!id && !goodsStore){
        fields={pickup_store:['领取门店','ref','store'],...fields};
        data.options={...data.options,pickup_store:state.session.stores.filter(s=>Number(s.status)===1)};
      }
    }
    if(resource==='steps'){
      delete fields.step_no;
      if(id) delete fields.project_id;
      else {
        record.status=0;
        if(project) record.project_id=project;
      }
    }
    if(resource==='step-product'){
      if(id){delete fields.step_id;delete fields.product_id;}
      else if(project && data.options.step_id) data.options.step_id=data.options.step_id.filter(step=>String(step.project_id)===project);
    }
    if(product && id){
      formActions.add=()=>openRecord(resource,path);
      const deletionRequest=idempotencyKey();
      formActions.remove=async()=>{
        const range=store?state.session.stores.find(item=>String(item.id)===store)?.name:'总部 / 全部门店';
        if(!window.confirm('确定从「'+range+'」删除「'+record.name+'」？'))return;
        await api('product/delete',{id,store_id:store,request_id:deletionRequest});
        $('dialog').close();message('产品已删除');state.index=1;load(true);
      };
    }
    const form=Object.keys(fields).length?dataForm(fields,record,data.options,async(values,request_id)=>{
      const targetStore=goods ? goodsStore||values.pickup_store : store;
      if(goods) delete values.pickup_store;
      await api(savePaths[resource]+'/save',{id:id||null,store_id:targetStore,fields:values,request_id});
      $('dialog').close();message('已保存');load(true);
    },undefined,formActions):null;
    const content=element('div');
    if(goods && goodsStore) content.append(element('p','领取门店　'+display('store_id',goodsStore,resource),'catalog-context'));
    if(resource==='staff' && record.read_only) content.append(element('p','此账号在当前范围内只读，请联系老板或有管理权限的归属店店长修改。','catalog-context'));
    if(id && (!editableCatalog || !form)) content.append(detail(record,resource));
    if(id && form && (resource==='steps'||resource==='step-product')){
      const context=[record.project_name,display('customer_step_no',record.customer_step_no,resource)];
      if(resource==='step-product') context.push(record.step_name,record.product_name);
      content.append(element('p',context.filter(Boolean).join(' · '),'catalog-context'));
    }
    if(form) content.append(form);
    const buttons=element('div',null,'form-actions');
    for(const key of Object.keys(data.actions||{})) buttons.append(button(actions[key][0],()=>runAction(key,record)));
    if(buttons.childElementCount) content.append(buttons);
    dialog(title,content);
  }catch(e){dialog('无法打开记录',element('p',e.message,'error'))}
}
function runAction(key,record) {
  const [title,path,definitions]=actions[key];
  const list=[...definitions];
  if(key==='verify' && Number(record.status)===0) list[0]=['card_id','用于结算的会员卡编号','required'];
  if(['card','points','adjust','recharge','member-recharge'].includes(key)&&!state.store){
    const choices=Object.fromEntries(state.session.stores.filter(s=>Number(s.status)===1).map(s=>[s.id,s.name]));
    list.unshift(['store_id','办理门店','select',choices]);
  }
  const fields=Object.fromEntries(list.map(([k,...definition])=>[k,definition]));
  const block=element('div');block.append(element('p',record.order_no||record.card_no||record.member_no||record.exchange_no||''));
  block.append(dataForm(fields,{},null,async(values,request_id)=>{
    const result=await api(path,{id:record.id,store_id:state.store,...values,request_id});
    $('dialog').close();message(key==='refund'&&result.status===4?'退款已提交，处理结果待确认':'操作已处理');load(true);
  },title));
  dialog(title,block);
}
function settings(data) {
  const panel=element('section',null,'panel');
  panel.append(dataForm(data.fields,data.record,data.options,async(fields,request_id)=>{
    await api('store/settings/save',{fields,store_id:state.store,request_id});message('设置已保存');load(true);
  },'保存',{imageStore:state.store}));
  $('view').replaceChildren(panel);
}
function report(data,resource) {
  const panel=element('section',null,'panel');const form=element('form',null,'toolbar');
  const from=element('input');from.type='date';from.value=data.from;from.required=true;from.ariaLabel='起始日期';
  const to=element('input');to.type='date';to.value=data.to;to.required=true;to.ariaLabel='结束日期';
  const submit=element('button','查询');form.append(from,element('span','至'),to,submit);
  form.addEventListener('submit',e=>{e.preventDefault();state.dates={from:from.value,to:to.value};load()});panel.append(form);
  if(data.columns)panel.append(table(data.columns,data.data,resource,null));
  if(data.metrics){
    const metrics=element('div',null,'metrics');
    for(const [key,value] of Object.entries(data.metrics)){
      if(key==='non_simulated_revenue'||key==='simulated_revenue') continue;
      const card=element('article',null,'metric');
      const prefix=['revenue','card_balance'].includes(key)?'¥':'';
      card.append(element('small',labels[key]||key),element('strong',prefix+value));
      if(key==='revenue') card.append(element('small',`实收及储值扣款 ¥${data.metrics.non_simulated_revenue||'0.00'} · 模拟微信 ¥${data.metrics.simulated_revenue||'0.00'}`));
      metrics.append(card);
    }
    panel.append(metrics);
    panel.append(element('p',data.turnover?'营业额按到店确认日统计：扫码核销或登记已收现金当日计入；已付成交额按付款日另列。':'个人业绩按核销日归属统计。'));
    if(data.turnover) panel.append(element('p',`已付成交额（含模拟） ¥${data.turnover.paid_amount} · 其中模拟微信 ¥${data.turnover.paid_simulated_amount} · ${data.turnover.paid_orders} 笔`));
    if(data.storeSummary?.length){
      panel.append(element('h2','各门店营业额'),table({store_name:'门店',paid_amount:'已付成交额（含模拟）',
        paid_simulated_amount:'成交额中模拟微信',revenue:'营业额（含模拟）',
        non_simulated_revenue:'实收及储值扣款',simulated_revenue:'模拟微信金额',orders:'完成单数',visits:'到店人次'},data.storeSummary,resource,null));
    }
    panel.append(element('h2','项目销量'),table({project_name:'项目',count:'完成单数'},data.sales,resource,null));
  }
  $('view').replaceChildren(panel);
}
function importMembers(){
  const intro=element('p','每行填写「姓名，手机号」两列，使用英文逗号。每次最多 100 行。');
  const block=element('div');block.append(intro);
  const stores=Object.fromEntries(state.session.stores.filter(s=>Number(s.status)===1).map(s=>[s.id,s.name]));
  const fields={store_id:['办理门店','select',stores],rows:['会员名单','long']};
  block.append(dataForm(fields,{store_id:state.store},null,async(values,request_id)=>{
    const rows=values.rows.split(/\r?\n/).filter(x=>x.trim()).map(line=>{
      const cols=line.split(',');
      if(cols.length!==2)throw Error('每行需要姓名和手机号两列');
      const [name,phone]=cols.map(x=>x.trim());return {name,phone};
    });
    const result=await api('member/import',{store_id:values.store_id,rows,request_id});
    $('dialog').close();message('已导入 '+result.count+' 位会员');load(true);
  },'导入'));
  dialog('导入会员',block);
}

$('login-form').addEventListener('submit',async(event)=>{
  event.preventDefault();const form=event.currentTarget;const submit=form.querySelector('button');submit.disabled=true;
  $('login-error').hidden=true;
  try{await api('login',{username:form.elements.username.value,password:form.elements.password.value,web:true});form.reset();await start();}
  catch(e){$('login-error').textContent=e.message;$('login-error').hidden=false;}
  finally{submit.disabled=false;}
});
$('store').addEventListener('change',event=>{state.store=event.target.value;state.project='';state.index=1;load()});
$('logout').addEventListener('click',async()=>{try{await api('logout',{});showLogin()}catch(e){message(e.message,true)}});
$('close-dialog').addEventListener('click',()=>$('dialog').close());
start().catch(()=>showLogin());

