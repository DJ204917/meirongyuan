# 糖块美学后端

本地工程依据《美业门店数字化成交系统开发实施说明书 V1.0》第 3、6、7 章，使用 ThinkPHP 8.1 多应用、ThinkORM 和 MySQL 5.7。

- `app/api` 统一注册 HTTP 路由。`app/customer`、`app/store` 和 `app/admin` 分别提供顾客端、门店端和总部后台接口。
- `app/common` 放查询、业务服务、响应与异常处理、鉴权中间件、参数校验器、微信登录和 Redis 会话客户端。
- `app/command` 提供数据库迁移命令，`public` 是 Web 根目录。

## 三端共用一个 HTTPS 域名

| 使用端 | 同一域名下的接口 | 会话 |
| --- | --- | --- |
| 顾客小程序 | `/api/c/*` | 微信或手机验证码登录，使用顾客 Bearer Token |
| 门店小程序 | `/api/s/*` | 员工账号密码登录，使用门店 Bearer Token，服务端校验门店授权 |
| 总部 Web 后台 | `/api/a/*` | 从 `/api/console` 打开后台，浏览器同源访问，使用后台会话和角色权限 |

1. 将生产域名解析到部署服务器，配置该域名的 TLS 证书。Web 根目录指向 `后端PHP/public`。`/admin/app.js` 和 `/admin/style.css` 由 Web 服务器提供，`/api/` 请求保留完整路径交给 `public/index.php`。让 PHP 获知可信的 HTTPS 连接状态，使后台登录 Cookie 带 `Secure` 属性。
2. 在微信公众平台登记该域名为 request 合法域名。`小程序前端/services/api.js` 的 `HTTPS_BASE` 只填 `https://你的正式域名`。小程序自动追加业务端对应的接口前缀。Web 后台读取访问它的同一站点。
3. `WXPAY_NOTIFY_URL` 使用同一 HTTPS 域名下的 `/api/pay/wechat/notify`。生产网关可将 `/api/ready` 限于内部探针访问。
4. 首次建后台账号，在后端目录运行 `php think admin:create <账号>` 并按提示输入密码。登录后台后可从「员工与权限」建立员工并分配门店。本机后台入口为 `http://127.0.0.1:8000/api/console`。

使用 Nginx 和 PHP-FPM 时，可按以下结构配置同一个站点。将示例域名、证书文件、项目根目录与 PHP-FPM 地址换成服务器实际值。

```nginx
server {
    listen 80;
    server_name beauty.example.com;
    return 308 https://beauty.example.com$request_uri;
}

server {
    listen 443 ssl;
    server_name beauty.example.com;
    root /srv/beauty/backend/public;

    ssl_certificate     /etc/ssl/beauty/fullchain.pem;
    ssl_certificate_key /etc/ssl/beauty/privkey.pem;

    location = / {
        return 302 /api/console;
    }
    location = /admin/app.js { try_files $uri =404; }
    location = /admin/style.css { try_files $uri =404; }
    location ~ ^/(assets/photos/[a-z0-9_-]+|uploads/catalog/[a-f0-9]{32})\.(jpg|png|webp)$ {
        add_header X-Content-Type-Options nosniff;
        try_files $uri =404;
    }

    location /api/ {
        client_max_body_size 3m;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }

    location / { return 404; }
}
```

确认服务器的 `fastcgi_params` 将原始 `REQUEST_URI` 和 HTTPS 状态传给 PHP，再用 `nginx -t` 检查站点配置。用正式域名分别请求 `/api/c/home`、`/api/s/session`、`/api/a/session` 和 `/api/console`，未登录的两个会话接口应返回 401。

产品图支持 JPG、PNG、WebP，单张最多 2 MB。部署时给 PHP 进程配置 `public/uploads/catalog` 的写入权限，并随业务数据备份该目录。

## 这台 Windows 电脑上的日常启动

双击本目录的「启动后端.cmd」，看到三个检查通过后即可关闭窗口。重复运行会检查已启动的服务。启动时会同时以隐藏进程启动并守护面诊队列 `face:worker`，重复运行可自动恢复；双击「停止后端.cmd」会关闭本项目的 PHP、面诊队列、MySQL 和 Redis，保留 MySQL 业务数据。开发用 Redis 不持久化，服务停止后需要重新登录。重启电脑后需再次启动。

- 环境目录为 `%LOCALAPPDATA%\TangkuaiDev`，包含 PHP 8.6.0、Composer 2.11.4、MySQL 5.7.44 和 Redis 8.12.2（社区 Windows MSYS2 版本）。
- PHP 监听 `0.0.0.0:8000`（本机与同一局域网真机调试均可访问，MySQL 和 Redis 仍只监听 `127.0.0.1`）。在本机浏览器打开 `http://127.0.0.1:8000/api/c/home` 可查看首页数据。
- 本机开发库为 `tangkuai_beauty_dev`。项目 `.env` 和环境目录下的 `private` 含本机连接信息或数据库文件，不要提交或随项目打包发送。PHP 日志在环境目录的 `logs`，MySQL 日志在 `private\mysql-error.log`。

## 用微信开发者工具联调

1. 确认后端 `.env` 的 `WX_APPID` 与项目 `project.config.json` 中的 AppID 相同。把该小程序的 AppSecret 填入 `WX_SECRET` 后保存。此密钥只由 PHP 使用，勿放进小程序、日志或接口测试文件。
2. 导入 `meirong`，小程序根目录为 `小程序前端/`。本地开发者工具使用 `http://127.0.0.1:8000`，项目本地配置已放开调试域名校验。开发版真机调试（同一 Wi-Fi 下）使用 `api.js` 中的 `LAN_BASE`（当前为 `http://192.168.1.24:8000`，电脑换网络后改为本机局域网 IP），首次需在 Windows 防火墙放行 TCP 8000 并保持开发者工具勾选「不校验合法域名」；本地验证码写入 `后端PHP/runtime/sms-preview.txt`。预览版（体验/正式）需将服务部署到可访问的 HTTPS 域名，在微信公众平台登记 request 合法域名，再设置 `小程序前端/services/api.js` 的 `HTTPS_BASE`。部署时 Web 根目录指向 `后端PHP/public`。
3. 编译后选择「顾客端」，可用手机号和验证码注册或登录，也可选择「微信登录」。首次注册创建会员及零余额积分账户，再次登录复用原档案。「我的」从数据库读取本人资料，下拉可以刷新。切换角色清除本地令牌。线下会员档案按已确认的业务规则由门店核实后关联。
4. 微信登录后可从首页进入护理分类、项目详情和逐步选配。在确认订单页选择服务门店，试算后可提交到店结算单。真实订单和凭证可在「我的订单」查看。配置微信支付后，确认订单页会开放线上付款。登录页不提供预览入口，顾客端和门店端登录后直接进入正式页面并读取数据库数据。

## 手机号注册与登录

| 方法与路径 | JSON 请求字段 | 成功结果 |
| --- | --- | --- |
| `POST /api/c/login/sms` | `phone`、`request_id` | `challenge`、`expires_in`、`resend_after`、`local_preview` |
| `POST /api/c/login/phone` | `phone`、`challenge`、`code`、`request_id`、可选 `wx_code` | 顾客 `token`、`token_type`、`expires_in` |

使用 11 位中国大陆手机号和 6 位数字验证码。验证码 5 分钟有效，手机号发送间隔 60 秒，24 小时内最多 5 次，同一来源 IP 每小时最多 30 次。单个验证码连续输错 5 次后须重取。相同提交成功后的重试沿用原会话。正式登录的小程序可附带当前微信凭证，以便复用同一微信对应的已有会员档案。两个身份已分别占用时由门店核实，保护各自的历史记录。

### 本机演练

仅在本机开发库中，将 `.env` 的 `SMS_DRIVER` 设为 `local`，并设置 `MEMBER_PHONE_KEY`。打开微信开发者工具，选「顾客端」，输入 `19900000001` 并点击「获取验证码」。从 `后端PHP/runtime/sms-preview.txt` 读取最新的 6 位验证码，填入后点击「注册 / 登录」。本机模式仅可使用以 `1990000` 开头的测试号，生成的账号用于本机验收。

### 正式发送

`.env` 使用 `SMS_DRIVER=aliyun`，填入 `SMS_ACCESS_KEY_ID`、`SMS_ACCESS_KEY_SECRET`、审核通过的 `SMS_SIGN_NAME` 和 `SMS_TEMPLATE_CODE`，模板变量名使用 `code`。在部署端生成并保管独立的 `MEMBER_PHONE_KEY`，其值为 32 字节随机数编码成的 64 位十六进制字符串。已有手机号记录时须保留对应密钥，保证密文读取和唯一检索。部署 HTTPS 请求域名后，使用授权测试手机号验收真实收发。

## 第 7 章首批顾客接口

| 方法与路径 | 请求 | 成功数据 |
| --- | --- | --- |
| `GET /api/c/home`（P01） | 公开，无需令牌 | `brand_name`、`banner`、`tags`、已上架一级 `categories`、`point_mall_enabled` 和 `show_duration` |
| `POST /api/c/login`（补充约定） | JSON 请求体 `{"code":"微信临时凭证","request_id":"wx_唯一编号"}`，示意值请替换 | `token`、`token_type`、`expires_in`（604800 秒） |
| `GET /api/c/member/profile`（P13） | 请求头 `Authorization: Bearer {token}` | `member`、`store`、`stored_balance`、`gift_balance`、`remaining_times`、`points`、`todos` |
| `POST /api/c/member/profile` | 顾客令牌、`request_id`、`display_id`，可选 `avatar`（图片原始字节的 Base64） | `saved` |

P13 的 `member.display_id` 用于本人个人中心展示，手机号注册时默认使用本人手机号，微信未绑定时默认使用会员号。自定义 ID 在数据库中唯一。省略 `avatar` 保留当前头像。上传限 1 MB 以内的 JPEG、PNG、WebP，最长边 4096 像素，最多 800 万像素。PHP 需启用 GD。服务端将头像居中裁剪为最大 256 像素的正方形，保存为 JPEG，读取时通过 `member.avatar` 返回图片数据地址。头像不提供公开访问路径。

第 7 章未单列登录路径，按第 3 章的顾客身份流程增设 `/api/c/login`。小程序通过 `wx.login` 取得临时凭证，PHP 向微信换取身份，Redis 保存七天会话。请求编号为 1 至 64 位字母、数字、下划线或短横线。相同 AppID、临时凭证和请求编号在成功后五分钟内重试会返回同一结果。新的登录应重新取得凭证并生成新编号。

统一响应形如 `{"code":0,"msg":"ok","data":{},"request_id":"..."}`。参数错误为 1001，未登录或过期为 1002，账号停用为 1003，依赖不可用或系统异常为 9001。P13 根据令牌确定会员，`member.phone_bound` 仅指示是否绑定手机，`store` 无归属时为 null。只汇总正常且未过期的卡，本金和赠送金额均为单位元的两位小数字符串。`todos.pending_payment` 和 `todos.pending_verification` 分别为待支付、待核销笔数。`birthday_coupon.notice_id` 为当前生日券对应的未读「生日优惠券已发放」消息编号，无未读提示时为 `null`。

## 顾客护理目录与选配

以下请求使用顾客 Bearer 令牌，金额字段为两位小数的元字符串。

| 接口 | 请求 | 返回 |
| --- | --- | --- |
| P02 `GET /api/c/categories` | `top=face` 或 `top=body` | 一级分类及二级分类，每个二级分类包含可选配项目 |
| P03 `GET /api/c/projects/{id}` | 数据库项目编号 | 项目简介、参考起价、工序概览及可选产品数量 |
| P04 `GET /api/c/projects/{id}/steps` | `step`、按工序顺序排列的已选产品编号 `items`、可选 `scan_id` 及本步产品 `product_id` | 当前工序、可选产品、此前已选清单、金额与时长及前后步 |

例如第 2 步使用 `?step=2&items=3` 携带第 1 步确认的产品编号。服务端逐项校验产品的所属工序和上架状态，按当前数据库价格重算合计。跳步返回 2002，项目或产品不可用返回 2001。只使用请求者本人面诊记录生成推荐。点选当前产品先更新页面参考合计，确认后请求下一步。返回前面改选并确认后，之后的选择需要重做。

重新执行 `php think db:migrate --seed` 可补齐四个原型项目和对应选项。此步骤用于本地开发库，重复导入保留已有业务编码对应的配置。

## 下单、支付和到店凭证

| 接口 | 用途 |
| --- | --- |
| `GET /api/c/stores` | 可下单门店、会员归属门店和微信支付开通状态 |
| P09 `POST /api/c/order/quote` | 按数据库价格试算，返回明细、应付金额和 10 分钟有效的 `quote_id` |
| P10 `POST /api/c/order` | 复核试算并创建订单，返回订单号和到店结算凭证码 |
| P11 `POST /api/c/order/{no}/pay` | 创建或复用微信预支付会话，返回小程序支付参数 |
| P12 `GET /api/c/order/{no}` | 读取本人订单、金额快照、状态及适用的到店凭证 |
| `GET /api/c/orders` | 分页读取本人订单，参数为 `page` 和 `page_size`；可选 `todo=pending_payment`（待支付，status 0）或 `todo=pending_verification`（待核销，status 1）按待办筛选 |
| `POST /api/c/order/{no}/payment-status` | 主动向微信查单并补记已确认的收款 |
| `POST /api/c/order/{no}/credential` | 刷新有效期为 8 分钟的到店凭证 |
| `POST /api/pay/wechat/notify` | 微信支付通知，经验签、解密和金额核验后入账 |

顾客接口使用 Bearer 令牌，POST 请求带 `request_id`。P09 传入 `project_id`、`store_id` 和按工序排序的 `items`，每项包含 `step_id` 与 `product_id`。可选参数为 `scan_id`、`scan_skipped` 和 `use_points`。试算也返回适用的会员卡和积分抵扣上限。P10 额外提交 `quote_id` 和 `pay_type`，其中 1 为纯微信，2 为次卡，3 为到店储值卡，4 为到店现金，5 为储值卡与微信组合支付；类型 5 另传 `card_id`。类型 1、5 的积分与储值额先预留，整笔付款成功后才扣减。赠送余额优先，余额不足的部分走微信。服务前整单退款成功后按原流水恢复积分和储值余额，微信部分按原渠道退款。次卡仍在服务核销时扣次。价格变动或试算过期会返回 2003，小程序会重新试算并请顾客确认。相同创建请求号会复用原订单。

顾客卡包、消耗记录、积分商品与兑换和历史面诊，分别使用 `/api/c/member/cards`、`/api/c/member/consumption`、`/api/c/points/goods`、`/api/c/points/exchange` 和 `/api/c/member/scans`。面诊历史接口只读取本人已生成的结构化报告。

顾客自助充值使用 `POST /api/c/member/recharge`，传入 `amount`、可选 `card_id` 与唯一 `request_id`。首次充值会自动开通全门店通用储值卡；金额限 ¥1–¥5,000，不赠送余额。老板、店长、前台可在门店端协助授权门店的会员充值；老板和店长也可通过 Web 后台会员档案办理。模拟充值和付款仅在本地环境开启（`APP_ENV = local`、`PAYMENT_SIMULATION = 1`）。

Web 后台「数据看板」按付款日显示已付成交额，按核销日显示服务营业额、完成单数、到店人次和项目销量；模拟微信金额单列。老板选择全部门店时可同时查看各店和汇总。模拟充值只增加储值余额，不计为服务营收；模拟微信金额不计入真实收退款日结。

面诊使用 `POST /api/c/face-scans` 上传 JPEG，顾客须先单独勾选同意；`GET /api/c/face-tasks/{id}` 查询本人任务（包含 `worker_online` 队列进程在线状态）。检测任务由队列进程执行：本地「启动后端.cmd」会自动隐藏启动并守护 `php think face:worker`，手动运行时在后端目录执行 `php think face:worker` 即可。队列进程在 Redis 写入心跳，心跳缺失时提交检测会立即返回「AI 检测服务未启动，请稍后重试或跳过检测」。在 `.env` 设置火山方舟 API Key 与模型 Endpoint ID（`AI_API_KEY`、`AI_MODEL`），接口地址默认为官方兼容端点。模型配额或本地月/日上限耗尽时，任务停止并提示可跳过。请在火山方舟控制台开启免费额度保护（安心体验模式），不要把 API Key 填入小程序、日志或聊天。

在部署端使用与该小程序 AppID 绑定的普通商户号。按 `.env.example` 配置 `WXPAY_MCHID`、`WXPAY_MERCHANT_SERIAL`、`WXPAY_MERCHANT_KEY_PATH`、`WXPAY_KEY`（API v3 密钥）、`WXPAY_PUBLIC_KEY_ID`、`WXPAY_PUBLIC_KEY_PATH` 和 `WXPAY_NOTIFY_URL`。两个密钥文件使用部署机上的绝对路径，回调指向公网 HTTPS 域名下的 `/api/pay/wechat/notify`。小程序的 `HTTPS_BASE` 使用该部署域名。两家门店共用此商户配置，订单按顾客选择的门店归属。

线上订单自创建起可支付 30 分钟。部署端每五分钟运行 `php think order:close-timeout`，有过预支付的订单在微信侧确认后关单。到店结算单保留待收款。已收到的微信付款经后台确认后，在订单内展示已支付和可刷新的凭证。

## 本地回归测试

启动后端并导入种子数据后，在后端目录运行以下命令。小程序联调用例需要 Node.js 18 或以上，且前后端保持同级目录。

```powershell
php tests/customer.php
php tests/payment.php
node tests/miniapp.js
php tests/channels.php
```

测试只在本机开发库或测试库执行。顾客和支付用例在事务内运行并回滚。小程序用例通过本机 HTTP 覆盖选配、到店下单、订单列表与凭证。渠道用例通过同一个本机 HTTP 地址验证三端会话隔离、门店授权、代客开单、现金收款核销、顾客流水和积分兑换，两组 HTTP 用例均在结束时清理临时数据。支付用例使用本地临时密钥和模拟支付响应覆盖预支付、订单查验、回调及关单。实际收款需在部署后用真机验收。

## 在其他环境首次安装

准备 PHP 8.1 或以上的 PHP 8.x、Composer 2、MySQL 5.7 和 Redis。PHP 需启用 `mbstring`、`pdo_mysql`、`curl` 和 `openssl`，并为 HTTPS 配置有效的 CA 证书。PHP 首次配置可用 `php --ini` 核对实际读取的文件。Composer 安装 Predis，无需单独安装 PHP 的 Redis 扩展。

用 MySQL 管理员连接本机实例并执行以下 SQL。创建账号前，把密码占位文字换成自己的本地密码。已有开发账号时可直接为其授权并使用其连接参数。

```sql
CREATE DATABASE IF NOT EXISTS tangkuai_beauty_dev
    DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'tangkuai_dev'@'127.0.0.1' IDENTIFIED BY '替换为本地强密码';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES
    ON tangkuai_beauty_dev.* TO 'tangkuai_dev'@'127.0.0.1';
```

仅在后端目录还没有 `.env` 时执行 `Copy-Item .env.example .env`，填入实际 MySQL、Redis 和微信配置，启动数据库和 Redis 后执行以下命令。`--seed` 会导入演示门店、首页配置、分类、面部基础护理和话术。仅初始化空结构时运行 `php think db:migrate`。

```powershell
composer install
php think db:migrate --seed
php -S 127.0.0.1:8000 -t public public/router.php
```

另开终端检查接口。

```powershell
Invoke-RestMethod 'http://127.0.0.1:8000/api/health'
Invoke-RestMethod 'http://127.0.0.1:8000/api/ready'
Invoke-RestMethod 'http://127.0.0.1:8000/api/c/home'
```

`/api/health` 确认 PHP 和路由可用。`/api/ready` 核对十份迁移和 Redis 连接，微信密钥单独在登录时检查。`/api/c/home` 查询数据库里的全局首页配置和已上架一级分类。保留 `composer.lock` 以复现依赖版本。

## 门店工作台与配置

在微信小程序选择“门店端”，使用员工账号登录。工作台的营业额卡片打开看板，底部“我的”提供看板、配置中心和切换登录角色。老板可在看板选择全部门店。前台不显示看板，美容师只查看个人业绩。预览入口只读写本机演示数据。

- 在后端目录运行 php think db:migrate 升级结构。007 将历史目录保留为总部共享数据。门店新增的目录记录只在当前门店可见，修改共享记录使用门店覆盖值。
- /api/s/config/ 下支持 store、staff、category、project、steps、product、step-product、recommend、script、goods、settings。GET 支持列表、id 详情和 form=1 新增表单。POST 提交 store_id、request_id、fields，编辑时附带 id。员工账号权限见[员工角色与门店授权](../docs/业务规则确认.md#7-员工角色与门店授权)。店长可修改门店名称、地址、电话和营业时间。
- 顾客在首页选择服务门店后，首页、目录及选配请求带 store_id。未选店时读取共享配置。结算以实际选店重新试算。次卡默认次数、有效天数和绑定项目仅在开卡时使用，已有会员卡不追溯变更。
- 生产部署时由服务器调度器每天北京时间 06:00 在后端目录执行 php think reminder:generate。按护理周期、生日和次卡余额生成内部待办，同日重复执行会去重。项目周期设为 0 时不生成周期提醒。未关联项目的历史到店记录使用门店默认周期。跟进页的“发提醒”复制文案，员工自行发送。“记一笔”保存联系结果，周统计按联系之后的本店到店及开卡记录计算。
- 面诊照片经单独同意后发送到火山方舟豆包模型。原图在后端任务目录临时保存，任务结束时删除；结构化报告写入数据库。需先配置 API Key、模型 Endpoint ID、Redis 与队列 worker。`AI_MONTH_LIMIT`、门店月上限和会员每日上限共同限制调用；开启服务商免费额度保护，耗尽时不继续调用。

## 数据模型

| 迁移 | 表数 | 业务范围 |
| --- | ---: | --- |
| `001_organization_catalog.sql` | 11 | 门店、员工、授权、审计、系统配置、分类、项目、工序、产品、步骤选品和推荐规则 |
| `002_member_and_scan.sql` | 6 | 会员、会员卡、卡流水、面诊报告、话术与门店月额度 |
| `003_orders.sql` | 5 | 订单、订单明细、支付、核销和消耗 |
| `004_points_reminders.sql` | 5 | 积分账户、积分流水、积分商品、兑换、跟进 |
| `008_member_profile.sql` | 1 | 顾客自定义 ID、头像缩略图 |
| `009_face_scan_and_simulated_payment.sql` | 0 | 面诊授权记录、模拟支付标记 |
| `010_member_wallet_and_split_payment.sql` | 2 | 在线资产预留、订单拆分支付额、储值卡模拟充值记录 |

迁移命令另外维护 `schema_migration`，并记录每份 SQL 的校验和。四份基线迁移采用可重跑的建表语句，修改已执行结构时新增迁移文件。示例数据使用稳定业务编码，重复导入保留此前编辑的配置。

- 组织和交易用 `store_id` 记录归属。会员首次归属门店与会员卡适用范围分别记录。多店授权通过 `sys_user_store` 表表达。
- 金额字段使用 `DECIMAL(10,2)`，时间以中国标准时间写入 `DATETIME`。每笔订单保留项目、工序、产品和价格快照，面诊报告保留当次话术。流水同步保留变动后的储值、赠送余额、次数或积分。
- 订单请求号、支付渠道凭证、每单唯一成功核销、积分兑换请求号和提醒组合键都设置了唯一约束。具体事务和权限校验由后续业务服务实现。
- 第 6 章手机号要求同时加密与去重。本设计将 `phone` 作为二进制密文列，使用单独的 `phone_hash` 保存服务端生成的带密钥检索摘要。微信标识以 `wx_appid` 与 `wx_openid` 联合关联会员。未绑定手机号时密文和摘要均为空。
- 面诊原图只记录私有对象存储键。原图键可置空，以支持删除原图后保留报告。消耗方式补充枚举 `5` 表示线上已付，与说明书的现金 `4` 分开记账。
