# iOS 软件源管理系统

搭建自己的 iOS 软件源，支持按需订阅、自动同步、卡密激活和在线获取 UDID。

[**下载完整安装包**](https://github.com/iiidcc/ios-source-manager/releases/latest/download/ios-source-manager-full.zip) · [查看发布说明](https://github.com/iiidcc/ios-source-manager/releases/latest)

| 首页与卡密激活 | 应用中心 | 订阅源管理 |
| :---: | :---: | :---: |
| [![首页与卡密激活][home]][home] | [![应用中心][catalog]][catalog] | [![订阅源管理][admin]][admin] |

[home]: https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/home.png
[catalog]: https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/catalog.png
[admin]: https://raw.githubusercontent.com/iiidcc/ios-source-manager/main/assets/preview/admin.png

## 宝塔安装

| 用途 | 需要启用的 PHP 8.x 扩展 |
| --- | --- |
| **安装必需** | `PDO`、`pdo_mysql`、`session`、`ctype`、`filter` |
| 订阅同步（可选） | `curl`、`json` |
| 在线获取 UDID（可选） | `dom`、`libxml`、`openssl`、`json` |

> 缺少扩展时，进入宝塔「软件商店 → 已安装 → 本站使用的 PHP 版本 → 设置 → 安装扩展」，按提示补齐后刷新安装页。PHP 8.x 已内置 `json`，无需另装。

1. **建站**　在宝塔添加 PHP 8.x 网站，绑定域名并开启 HTTPS。新建一个本机 MySQL 或 MariaDB 空数据库，记下库名、用户名和密码。
2. **解压**　将完整安装包解压到网站根目录，运行目录选 `/`。确认根目录下能直接看到 `index.php`、`install.php` 和 `admin/`，默认首页设为 `index.php`。
3. **安装**　打开域名，填写数据库信息，核对站点地址，创建管理员账号，点击「安装并创建站点」。

安装完成后，点击「登录管理后台」，或访问 `https://你的域名/admin/login.php`。

<details>
<summary><strong>可选：自动同步订阅源</strong></summary>

在宝塔「计划任务」中添加一条 **Shell 脚本**，建议每小时执行一次，所有订阅源共用。

```sh
/bin/sh "/www/wwwroot/你的域名/alt-sync/run.sh"
```

请把引号内的示例改为本站 `alt-sync/run.sh` 的实际绝对路径。

</details>

---

基于 [XooUooX/iOS_AppStore](https://github.com/XooUooX/iOS_AppStore) 开发 · [Apache-2.0](LICENSE) · [第三方声明](NOTICE.md)
