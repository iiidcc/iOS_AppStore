# iOS 软件源管理系统

用它搭建自己的 iOS 软件源。用户可以在网页上搜索应用、查看版本和简介。将软件源添加到全能签、轻松签或万能签后，就能在签名工具里下载应用。

[**⬇ 下载最新版完整安装包**](https://github.com/iiidcc/ios-source-manager/releases/latest/download/ios-source-manager-full.zip) · [更新说明](https://github.com/iiidcc/ios-source-manager/releases/latest)

| 首页与卡密激活 | 应用中心 | 订阅源管理 |
| :---: | :---: | :---: |
| [![首页与卡密激活][home]][home] | [![应用中心][catalog]][catalog] | [![订阅源管理][admin]][admin] |

[home]: https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/home.png
[catalog]: https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/catalog.png
[admin]: https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/admin.png

## 主要功能

- **管理应用**：添加应用、整理分类，随时上架或下架。
- **同步更新**：定时从多个软件源获取新应用和新版本，不用逐个手动更新。
- **设置下载权限**：可以免费开放应用，也可以要求用户先激活卡密。
- **发放卡密**：可以免费送卡，也能在用户站内付款后自动发卡。用户验证邮箱后可找回本站发放的卡密。
- **查看统计**：看看哪些应用下载最多，站内订单带来了多少收入。

## 服务器推荐 · 雨云香港三区（推广）

**免备案 · 极速三网 · 不限流量 · 年付 7 折**

<p align="center">
  <a href="https://www.rainyun.com/NTc3NDY3_" target="_blank" rel="noopener noreferrer"><img src="https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/hk-entry.png" width="208" alt="雨云香港三区 KVM 入门版，1 核 1 GB，¥25/月起，点击购买（推广）"></a>&nbsp;
  <a href="https://www.rainyun.com/NTc3NDY3_" target="_blank" rel="noopener noreferrer"><img src="https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/hk-standard.png" width="208" alt="雨云香港三区 KVM 标配版，2 核 2 GB，¥33/月起，点击购买（推广）"></a>&nbsp;
  <a href="https://www.rainyun.com/NTc3NDY3_" target="_blank" rel="noopener noreferrer"><img src="https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/hk-plus.png" width="208" alt="雨云香港三区 KVM 中配版，2 核 4 GB，¥48/月起，点击购买（推广）"></a>
</p>

消费按[会员等级](https://www.rainyun.com/docs/platform/expense/vip)返积分。基础用户返 **10%**，完成实名认证并升至 **V 级会员** 后再购买返 **20%**。<br>
绑定支付宝后，满 **60,000 积分（30 元）** 即可[申请提现](https://www.rainyun.com/docs/platform/reward/withdraw)，审核通过后到账。

**选购路径**：登录后进入控制台 → 云产品 → 云服务器 → 亚太地区 → 中国香港 → 极速三网（三区）

## 运行环境与宝塔安装

**新站**请下载完整包 `ios-source-manager-full.zip`。已有站点请看[系统更新](#系统更新)，无需重装。

| 运行环境 | 安装要求 |
| --- | --- |
| 网站 | Nginx 或 Apache，域名已解析到服务器 |
| 数据库 | 本机 MySQL 或 MariaDB，支持 InnoDB 和 `utf8mb4` |
| PHP 版本 | PHP 8.x，已内置 `json`，无需另装 |
| PHP 扩展<br>共 12 项 | **安装必需（5 项）**：`PDO`、`pdo_mysql`、`session`、`ctype`、`filter`<br>**使用全部功能还需（7 项）**：`curl`、`openssl`、`dom`、`libxml`、`zip`、`sodium`、`tokenizer` |
| 目录权限 | 网站根目录、会话目录和临时目录需可写 |

**只需补齐缺少的扩展。** 在宝塔「软件商店 → 已安装」找到对应的 PHP 版本，点击「设置 → 安装扩展」。

### 安装步骤

1. **添加站点**：进入宝塔「网站 → PHP 项目 → 添加站点」，填写域名，数据库选 **MySQL**，PHP 版本选 **8.x**。宝塔会同时创建数据库，记下库名、用户名和密码即可。
2. **开启 HTTPS**：在站点设置中为域名配置 SSL 证书。运行目录选 `/`，默认首页设为 `index.php`。
3. **上传解压**：将完整包解压到网站根目录，确认能直接看到 `index.php`、`install.php`、`install.sql` 和 `admin/`。无需手动导入 SQL。
4. **打开向导**：访问 `https://你的域名/install.php`，填写第 1 步记下的数据库信息。地址和端口一般保持默认即可。
5. **完成安装**：核对站点名称和地址，创建管理员账号，点击「安装并创建站点」。成功后点击「登录管理后台」。

**后台入口**：`https://你的域名/admin/login.php`

> **安装按钮不可用？** 查看向导顶部「环境检查 → 安装必需」，按提示补齐后刷新页面。

## 自动同步订阅源

**所有订阅源共用一条任务。** 不使用订阅源可跳过。

1. 在网站后台「订阅源管理」启用订阅源，选好要同步的应用。
2. 在宝塔「计划任务」中添加任务，类型选 **Shell 脚本**，名称填「软件源自动同步」，执行周期选 **每小时的第 0 分钟**。
3. 把下面这行粘贴到「脚本内容」，将 `/www/wwwroot/你的域名` 换成网站的实际根目录，保存任务。

```sh
/bin/sh "/www/wwwroot/你的域名/alt-sync/run.sh"
```

下个整点后，到「订阅源管理」查看同步记录。

## 系统更新

**v2.0.2 及以上版本**：先备份网站和数据库，再到后台「网站管理 → 系统更新」按提示升级。

## 更多说明

<details open>
<summary><strong>目录结构</strong></summary>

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
├── purchase.php        软件源统一购买入口
├── buy.php             本站购卡、邮箱查单与设备查卡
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

</details>

---

由 [iiidcc](https://github.com/iiidcc) 基于 [XooUooX/iOS_AppStore](https://github.com/XooUooX/iOS_AppStore) 开发 · [Apache-2.0](LICENSE) · [第三方声明](NOTICE.md)
