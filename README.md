# 论文降重工具｜论文段落改写与重复表述调整辅助平台

面向论文写作场景的段落改写与重复表述调整会员平台。提供公开的论文降重工具入口，任务提交后按 ThinkPHP 会员本地价格计费。实际改写服务需要先在 [智检学术上游平台](https://xueshu.51hots.com) 开通会员并创建 API Key；部署后加入 QQ 群领取体验额度。

本仓库只发布 ThinkPHP 会员门户、公开工具页、Admin 后台与网关代码，不包含其他服务端源码。上游 API Key 只配置在服务器端，不提交到 GitHub。

## 界面预览

| 首页 | 论文降重工具 |
| --- | --- |
| ![首页](docs/screenshots/homepage.png) | ![论文降重工具](docs/screenshots/service-paper-rewrite.png) |

## 主要功能

- 论文降重工具页公开可浏览，任务提交需会员登录
- 论文标题、正文、改写强度和风险段处理选项
- 会员余额、调用账单、充值订单和钱包流水
- 邀请奖励、每日签到、余额卡兑换
- Admin 会员、订单、套餐、服务价格、支付和上游服务配置
- `/install` 首次安装向导：测试 MySQL、初始化空数据库、设置 Admin

## 上游服务开通

1. 访问 [智检学术上游平台](https://xueshu.51hots.com) 开通会员。
2. 在上游平台创建 API Key。
3. 将 Key 配置到 ThinkPHP 服务器端环境变量或部署 Secret。
4. 加入 QQ 群，按群公告领取体验额度。

本项目不连接或替代文献库查重；改写后的内容需要由使用者自行核对引用、数据和研究论证。

## 安装

要求 PHP 8.2+、Composer 2、MySQL 8，并启用 `pdo_mysql`、`mbstring`、`openssl`、`bcmath`、`curl`、`fileinfo`。

```bash
composer install
php think run -H 127.0.0.1 -p 8092
```

生产部署请将 Web document root 指向 `public/`。首次访问进入 `/install`；安装器只接受空数据库，不会删除或覆盖已有数据。

## 关键词

论文降重、论文降重工具、论文查重降重、论文段落改写、论文重复率修改、论文重复表述调整、论文改写辅助、论文修改降重、学术论文改写、毕业论文降重、ThinkPHP 8 会员平台、知网AIGC检测、论文降AI。

## QQ 交流群

![智检学术 QQ 交流群二维码](docs/qrcode_1797817518913.jpg)

## 免责声明

本项目是独立第三方软件，不代表中国知网或任何检测机构。论文降重辅助不替代文献库查重，也不保证任何第三方检测结果；请遵守学术规范。

## License

Apache-2.0，详见 [LICENSE.txt](LICENSE.txt)。