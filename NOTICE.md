# 来源与保留声明

- 上游网站：Ning.Si 软件源管理系统，[XooUooX/iOS_AppStore](https://github.com/XooUooX/iOS_AppStore)。构建基线固定为 [`c0649bf26f594b14c6b1be22a312f942c78a2354`](https://github.com/XooUooX/iOS_AppStore/tree/c0649bf26f594b14c6b1be22a312f942c78a2354)，不跟随 main 自动升级。
- 上游该提交的 [LICENSE 正文](https://github.com/XooUooX/iOS_AppStore/blob/c0649bf26f594b14c6b1be22a312f942c78a2354/LICENSE) 为 Apache License 2.0；[上游 README](https://github.com/XooUooX/iOS_AppStore/blob/c0649bf26f594b14c6b1be22a312f942c78a2354/README.md) 尾部写的是 MIT，两处文字不一致。本目录按原样保留 [LICENSE 正文副本](LICENSE) 和相关署名，不替上游改写声明。
- 本项目修改了首页、应用列表、卡密及文档页、后台登录/首页/导航/应用管理/配置页面、公共 API、客户端导出和应用查询，并新增选择性订阅引擎与后台、批量操作辅助、默认图标、安装与维护工具。修改的上游文件保留来源和改动说明。
- 仓库根目录已包含部署所需的站点基础类和静态资源。部分界面资源来自上游，版权归各自权利人所有。保留 CSS/JS 中随附的版权/许可注释；Font Awesome Free 的图标、字体、代码分别见其 CSS 头注释与[组件许可](https://fontawesome.com/license/free)，请勿将它们与项目自有代码笼统标为同一许可证。
- 软件源是运营者自行添加的数据服务，不是网站代码的上游。仓库不收录第三方源的应用清单、IPA、用户上传或线上数据快照。
- 本项目新增代码由 [iiidcc](https://github.com/iiidcc) 按 [Apache License 2.0](LICENSE) 发布。第三方组件及素材沿用各自的许可和署名。

## jsQR

`admin/assets/js/jsqr.js` 使用 [jsQR 1.4.0](https://github.com/cozmo/jsQR)（Cosmo Wolfe 及贡献者，Apache-2.0），用于在浏览器中识别收款码。原始许可随脚本保留。

## QR Code Generator for JavaScript

`assets/js/qrcode.js` 来自 npm [qrcode-generator 1.4.4](https://www.npmjs.com/package/qrcode-generator/v/1.4.4)，用于在浏览器本地生成支付二维码。

```text
MIT License

Copyright (c) 2009 Kazuhiko Arase

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```
