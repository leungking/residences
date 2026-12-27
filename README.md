# leungking/residences — 房屋与邀请码

Flarum 2.1 扩展（PHP ^8.3）：房屋数据、绑定房屋的邀请码注册、住户认证、
认证纠错与审计。

## 我的房屋总价（1.3.0）

`/my-houses` 显示本人已认证房屋的房屋总价、单价与面积
（`sale_total_price`/`unit_price`/`forecast_area` 等导入字段）；
`GET /api/hooey/my-residences` 只返回本人房屋并带这些字段，
供房贷计算器一键带入总价。新建贷款方案时购房总价自动预填，
方案汇总显示总价、首付与购房总支出。

## 安装

```bash
composer require leungking/residences
php flarum migrate
php flarum cache:clear
```

然后在后台启用扩展，在扩展设置页核对自检结果（组解析、缺失组、旧邀请码）。

## 设置键

| 键 | 默认 | 说明 |
|---|---|---|
| `hooey-residences.group_resident` | 空 | 认证住户组 id；空时按组名「认证住户」解析 |
| `hooey-residences.group_merchant` | 空 | 商家组 id；空时按组名「商家」解析 |
| `hooey-residences.group_official` | 空 | 公务/物业组 id；空时按「物业服务/物业/公务」解析 |
| `hooey-residences.max_members_per_house` | 4 | 每户活跃认证人数上限，0 为不限 |
| `hooey-residences.allow_unbound_invites` | 0 | 是否允许未绑定房屋的旧业主/住户码注册时自选房屋 |

组映射不能指向 Admin(1)/Guest(2)；指向 Member(3)/Mod(4) 会给出警告。
映射可清空（清空后按组名解析）。

## 邀请码流程

- 业主/住户码**必须绑定具体房屋**生成（后台搜索选房，或
  `php flarum hooey:invite-generate --type=resident --residence=<id>`）。
- 邀请码只存 SHA-256 哈希，明文仅在生成时显示一次，请当场保存发放；
  后台列表只显示掩码、绑定房屋、批次与用量。
- 注册时所选房屋必须与邀请码绑定房屋一致，不一致拒绝；兑现是原子
  事务，并发不会超过可用次数；每户人数上限同时生效。
- 旧的未绑定业主/住户码默认**拒绝注册**（`allow_unbound_invites=0`），
  建议作废后换发绑定码；确需过渡时可在设置里临时开启。
- 部分使用的码可以作废剩余次数；解绑不会恢复邀请码次数，兑换记录
  永久保留备查。

## 认证纠错

用户在「我的房屋」页提交纠错（目标房屋 + 原因），管理员在后台
「认证纠错」页审核；通过后事务性迁移认证并同步认证住户组。
全部关键动作写入 `hooey_residence_audit_log`。

## 自检

`GET /api/hooey/admin/residences/self-check`（管理员）：组解析结果、
缺失的预期组、不安全映射、邀请码统计、认证人数与超上限房屋。

## 注册/登录与主程序升级

注册/登录的全部自研改动都在本扩展内（邀请码带房屋、房号候选、
昵称/邮箱/房号登录、注册弹窗字段），未改核心文件。依赖核心公开
扩展点：`Extend\Frontend/Routes/Event/ApiResource/Settings`、
`User\Event\Registered/Saving`、前端 `flarum.reg.onLoad` 懒加载
`SignUpModal`/`LogInModal` 后用 `extend()` 补丁其原型。随机用户名
与唯一昵称用官方 nicknames 扩展设置
（`random_username=1`、`unique=1`、`set_on_registration=0`），
不是自研逻辑。`composer.json` 约束 `flarum/core ^2.1`：2.x 内
小版本升级可直接走下面流程；大版本（如 3.0）需先把约束放宽并
回归弹窗补丁（懒加载组件名/字段结构是最可能变化的点）。

升级流程：

1. 全站备份（数据库 + `composer.json/lock` + `extend.php` + `storage`）。
2. `composer update flarum/core -W`（连带官方扩展一起升）。
3. `php flarum migrate && php flarum cache:clear`。
4. 回归：注册弹窗只有邮箱/邀请码/房屋/密码、填邀请码带出房屋、
   填房号出候选且精确匹配、昵称/邮箱/房号登录、改昵称后新昵称
   登录、我的房屋与认证纠错、失败任务为 0。
5. 异常则恢复备份的 `composer.json/lock` 后 `composer install`
   并还原数据库。

## 单身姻缘隐私（1.5.0）

整合在本插件（按房屋认证判断，不新建插件）：单身姻缘板块（slug 后台可改，默认 `dating`）帖子默认仅认证住户、作者与管理员可见，访客与未认证用户在列表、详情与帖子接口均不可见（服务端可见性范围）。作者可在帖内改可见范围（仅认证住户/公开）；联系方式单独填写、默认隐藏，作者开启后才显示。发帖时有提示。后台设置页可开关并改板块 slug。
