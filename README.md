# iOS 软件源管理系统

搭建自己的 iOS 软件源，支持按需订阅、自动同步、在线购卡和自动发卡。用 iPhone 或 iPad 的 Safari 获取 UDID，购卡或领卡后点击「去激活」，首页会自动填入卡密和对应的 UDID。

[**下载完整安装包**](https://github.com/iiidcc/ios-source-manager/releases/latest/download/ios-source-manager-full.zip) · [查看发布说明](https://github.com/iiidcc/ios-source-manager/releases/latest)

| 首页与卡密激活 | 应用中心 | 订阅源管理 |
| :---: | :---: | :---: |
| [![首页与卡密激活][home]][home] | [![应用中心][catalog]][catalog] | [![订阅源管理][admin]][admin] |

[home]: https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/home.png
[catalog]: https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/catalog.png
[admin]: https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/admin.png

## 宝塔安装

### 🖥️ 运行环境

| 项目 | 要求 |
| --- | --- |
| Web 服务器 | Nginx 或 Apache，网站运行目录选 `/`，默认首页设为 `index.php` |
| 域名与证书 | 域名已解析到服务器，公网安装前开启 HTTPS |
| PHP | PHP 8.x，扩展见下表 |
| 数据库 | 同一台服务器上的 MySQL 或 MariaDB，支持 InnoDB 和 `utf8mb4` |
| 目录权限 | 安装时 PHP 可写网站根目录、会话目录和临时目录 |

### 🌤️ 服务器推荐 · 雨云香港三区

**免备案 · 极速三网 · 不限流量 · 年付 7 折**

<p align="center">
  <a href="https://www.rainyun.com/NTc3NDY3_" target="_blank" rel="noopener noreferrer"><img src="https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/hk-entry.png" width="208" alt="雨云香港三区 KVM 入门版，1 核 1 GB，¥25/月起，点击购买（推广）"></a>&nbsp;
  <a href="https://www.rainyun.com/NTc3NDY3_" target="_blank" rel="noopener noreferrer"><img src="https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/hk-standard.png" width="208" alt="雨云香港三区 KVM 标配版，2 核 2 GB，¥33/月起，点击购买（推广）"></a>&nbsp;
  <a href="https://www.rainyun.com/NTc3NDY3_" target="_blank" rel="noopener noreferrer"><img src="https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/hk-plus.png" width="208" alt="雨云香港三区 KVM 中配版，2 核 4 GB，¥48/月起，点击购买（推广）"></a>
</p>

消费按[会员等级](https://www.rainyun.com/docs/platform/expense/vip)返积分。基础用户返 **10%**，完成实名认证并升至 **V 级会员** 后再购买返 **20%**。<br>
绑定支付宝后，满 **60,000 积分（30 元）** 即可[申请提现](https://www.rainyun.com/docs/platform/reward/withdraw)，审核通过后到账。

**选购路径**：登录后进入控制台 → 云产品 → 云服务器 → 亚太地区 → 中国香港 → 极速三网（三区）

### 🧩 PHP 扩展

| 用途 | 需要启用的 PHP 8.x 扩展 |
| --- | --- |
| **安装必需** | `PDO`、`pdo_mysql`、`session`、`ctype`、`filter` |
| 订阅同步（可选） | `curl`、`json` |
| 在线获取 UDID（可选） | `dom`、`libxml`、`openssl`、`json` |
| 支付宝收款（可选） | `curl`、`openssl`、`json`，本站 HTTPS |

> 缺少扩展时，进入宝塔「软件商店 → 已安装 → 本站使用的 PHP 版本 → 设置 → 安装扩展」，按提示补齐后刷新安装页。PHP 8.x 已内置 `json`，无需另装。

### 🚀 安装步骤

1. **建站**　在宝塔新建 PHP 网站，绑定域名并开启 HTTPS。创建本机空数据库和专用账号，记下库名、用户名和密码。
2. **解压**　将完整安装包解压到网站根目录，确认能直接看到 `index.php`、`install.php` 和 `admin/`。
3. **安装**　打开域名，填写数据库信息（默认 `127.0.0.1:3306`），核对站点地址，创建管理员账号，点击「安装并创建站点」。

安装完成后，点击「登录管理后台」，或访问 `https://你的域名/admin/login.php`。

<details>
<summary><strong>💳 卡密购买与支付宝收款（可选）</strong></summary>

默认使用「软件源配置」里的**外部发卡地址**。要在站内收款，进入后台「支付管理」：

1. **先测试**：在「支付设置」点击「仅管理员实测」，暂停普通用户下单。选择「站内支付」，分别配置需要的渠道。支持普通公钥和公钥证书，切换入口不会覆盖外部发卡地址。
2. **确认收款**：用正式资料从管理员实测入口支付 **¥0.01–¥0.10**。这是实际付款，测试单不发卡、不计入套餐营收。沙箱须使用单独的沙箱资料。
3. **开放购买**：在「套餐管理」设置价格和时长（**0 天代表永久**），确认套餐已上架，再点击「开放购买」。同时开启多个渠道时，买家可自行选择。

| 渠道 | 设置说明 |
| --- | --- |
| 支付宝当面付 | 确保支付宝可通过 HTTPS 访问本站 `/pay-notify.php`。收到并验证付款通知，或主动查单确认成功后发卡。 |
| 免挂支付 · 收款码支付 | 上传收款码图片在本机识别，或手填收款码链接。只支持**金额递增、金额递减**，买家按实付金额一次付清，无需备注。 |
| 免挂支付 · 个人转账 / 扫码转账 | 使用正式环境，填写收款账户的 16 位 PID。查账单时还可选「固定金额＋备注」或「递增＋备注」。请核对支付宝实际显示的金额和数字备注。 |

**免挂支付怎么查账？** 账单模式核对入账流水；按金额区分时需要两次查到同一笔唯一入账。「余额＋账单」同时查询两者，按金额区分时还要有对应的余额变动。仅查余额时按相邻两次的净增额匹配，不能识别付款人，其他同额入账可能误匹配，建议使用专用账户。

同一收款账户或无法区分账户时，不要把纯余额模式与当面付同时开启，可改用账单或余额＋账单。遇到异常，在「订单管理」核实真实入账后再处理；已正常发卡的订单不能重复补发。

#### 后台查款

默认支付时限 5 分钟，查账间隔 10 秒。付款页在前台时约每 2 秒读取一次本站订单状态，并非每 2 秒请求支付宝。没有待支付订单时停止查款。

- **按需启动**：Linux PHP-FPM 可调用同版本 PHP CLI 时，下单后自动尝试启动看护。需要 FPM 允许 `exec`，CLI 支持 `proc_open` 系列函数并启用支付所需扩展。
- **独立看护**：在站点根目录，以站点运行用户执行 `php includes/pay-worker.php --watch`，可交给进程管理器常驻。空闲时只检查本站订单，不用改订阅计划任务。
- **确认状态**：在「订单管理」查看看护是否在线。在线时，买家关闭付款页后仍可继续查款发卡；离线时请保留付款页核对结果。当面付通知独立运行。

买家可在「我的订单」查看卡密、继续付款或去激活。换设备前请保存查询凭证。取消订单不会撤回转账；超时后请勿继续扫描原收款码。

商户配置使用从 `API_SECRET` 派生的密钥加密后存入数据库。请妥善保存本站 `config.php`，不要提交到仓库或用其他站点的文件替换。

</details>

<details>
<summary><strong>⏱️ 自动同步订阅源（可选）</strong></summary>

确认命令行 PHP 也使用 8.x 并启用 `curl`。在宝塔「计划任务」中添加一条 **Shell 脚本**，建议每小时执行一次，所有订阅源共用。

```sh
/bin/sh "/www/wwwroot/你的域名/alt-sync/run.sh"
```

请把引号内的示例改为本站 `alt-sync/run.sh` 的实际绝对路径。

</details>

## 📊 监控与下载统计

- **监控记录**：默认只记录，不自动拉黑。可分别开关监控和自动拉黑，保留 7、30 或 90 天，无需新增计划任务。客户端上报只供参考。
- **下载统计**：按今天、近 7 天或近 30 天查看热门应用和独立设备。已登录的管理员可在「最近请求」查看下载链接绑定的完整设备 UDID，历史记录会自动匹配。下载请求不代表安装成功。
- 同一设备、同一应用在每个 10 分钟时段计一次。下载链接最长有效 7 天，失效后刷新软件源。文件仍由原站提供。特殊直链和启用统计前的下载不补计。可单独关闭统计，PHP 缺少 OpenSSL 时仍可使用原直链。

## 📁 目录结构

完整安装包直接解压到网站根目录：

```text
网站根目录/
├── admin/              管理后台
│   └── login.php       后台登录
├── alt-sync/           订阅同步程序
│   └── run.sh          宝塔计划任务入口
├── appstore/           软件源访问入口 /appstore/
├── assets/             样式、脚本和字体
├── includes/           公共功能和数据库操作
├── uploads/            随包提供的默认图标
├── index.php           首页与卡密激活
├── app.php             应用中心
├── appstore.php        软件源内容生成
├── download.php        已授权下载跳转与统计
├── api.php             卡密激活与设备验证接口
├── kami.php            卡密领取
├── buy.php             本站购卡与订单查询
├── pay-notify.php      支付宝异步通知
├── udid.php            在线获取 UDID
├── docs.php            帮助文档
├── install.php         网页安装向导
├── install.sql         安装向导使用的建表脚本
├── version.txt         版本号
├── README.md           安装说明
├── LICENSE             开源协议
└── NOTICE.md           来源与第三方声明
```

安装成功后，根目录会自动生成 `config.php`（站点配置）和 `install.lock`（安装锁），无需手动创建。

---

基于 [XooUooX/iOS_AppStore](https://github.com/XooUooX/iOS_AppStore) 开发 · [Apache-2.0](LICENSE) · [第三方声明](NOTICE.md)
