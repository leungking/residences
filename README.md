# leungking/residences — 房屋与邀请链接

Flarum 2.1 扩展（PHP ^8.3）：房屋数据、绑定房屋的邀请链接注册、住户认证、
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

然后在后台启用扩展，在扩展设置页核对自检结果（组解析、缺失组、旧邀请链接）。

## 设置键

| 键 | 默认 | 说明 |
|---|---|---|
| `hooey-residences.group_resident` | 空 | 认证住户组 id；空时按组名「认证住户」解析 |
| `hooey-residences.group_merchant` | 空 | 商家组 id；空时按组名「商家」解析 |
| `hooey-residences.group_official` | 空 | 公务/物业组 id；空时按「物业服务/物业/公务」解析 |
| `hooey-residences.max_members_per_house` | 4 | 每户活跃认证人数上限，0 为不限 |
| `hooey-residences.allow_unbound_invites` | 0 | 是否允许未绑定房屋的旧业主/住户邀请链接注册时自选房屋 |
| `hooey-residences.house_disputes_enabled` | 1 | 房号异议开关（后台「设置」页签可见）；关闭后前台隐藏且不能新举报，已有待处理仍可处理 |

组映射不能指向 Admin(1)/Guest(2)；指向 Member(3)/Mod(4) 会给出警告。
映射可清空（清空后按组名解析）。

## 邀请链接流程

- 业主/住户邀请链接**必须绑定具体房屋**生成（后台搜索选房，或
  `php flarum hooey:invite-generate --type=resident --residence=<id>`）。
- 邀请链接只存 SHA-256 哈希，明文仅在生成时显示一次，请当场保存发放；
  后台列表只显示掩码、绑定房屋、批次与用量。
- 注册时所选房屋必须与邀请链接绑定房屋一致，不一致拒绝；兑现是原子
  事务，并发不会超过可用次数；每户人数上限同时生效。
- 旧的未绑定业主/住户邀请链接默认**拒绝注册**（`allow_unbound_invites=0`），
  建议作废后换发绑定码；确需过渡时可在设置里临时开启。
- 部分使用的码可以作废剩余次数；解绑不会恢复邀请链接次数，兑换记录
  永久保留备查。

## 商家邀请链接（1.5.7）

商家邀请链接注册后标记为待补齐（`hooey_merchant_certs.status='incomplete'`，
需商家团购扩展），暂不加入商家组：无商家徽章、不能在商家团购板块
发帖、不能填明码标价，登录后跳转 `/merchant-cert` 补齐商家信息。
商家邀请链接本身即已认证，补齐后自动完整并加入商家组，不再人工审核。

## 认证纠错

用户在「我的房屋」页提交纠错（目标房屋 + 原因），管理员在后台
「认证纠错」页审核；通过后事务性迁移认证并同步认证住户组。
全部关键动作写入 `hooey_residence_audit_log`。

## 自检

`GET /api/hooey/admin/residences/self-check`（管理员）：组解析结果、
缺失的预期组、不安全映射、邀请链接统计、认证人数与超上限房屋。

## 注册/登录与主程序升级

注册/登录的全部自研改动都在本扩展内（邀请链接带房屋、房号候选、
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
4. 回归：注册弹窗只有邮箱/邀请链接/房屋/密码、填邀请链接带出房屋、
   填房号出候选且精确匹配、昵称/邮箱/房号登录、改昵称后新昵称
   登录、我的房屋与认证纠错、失败任务为 0。
5. 异常则恢复备份的 `composer.json/lock` 后 `composer install`
   并还原数据库。

## 身份选举（1.7.0）

楼栋联络员、业委会筹备组、小区志愿者、业委会成员仅认证住户可申请，
无邀请链接，后台不直接审核通过。`/my-roles` 申请后自动在业委会筹备
板块（标签 slug 后台可配，默认 `hoa`）发竞选帖；认证住户在帖内或
`/elections`（按四身份分栏）投支持/反对，一人一票、可改票、申请人
不投自己。默认投票 7 天、赞成至少 3 票且赞成多于反对则当选
（天数/门槛/是否须多于反对/板块 slug 均在后台「身份与临时受邀」
可配）；到期自动公布，管理员可提前截止公布或违规取消，结果回复
在竞选帖并通知申请人，达标自动入组。管理员特殊任命保留为明示的
非选举通道。`/my-roles` 管当前身份与申请入口，`/elections` 管
投票与结果，两页互链。

## 房号异议（1.9.0）

登录后显示名带房号+昵称，同户成员互相监督：已认证成员在「我的房屋」
看到本户全部已认证账号（昵称/角色/数量，仅本户；访客与外户不可见，
接口不接受房屋参数、无法枚举他户），可对本户账号举报冒填/填错
（理由 5-1000 字）。不能举报自己（自己的填错走「认证纠错」），同一
举报人对同一账号的待处理异议不可重复提交；仅同户已认证成员可举报，
被举报人也须仍为本户已认证成员。

管理员在后台「房号异议」页签处理：驳回异议（保留认证）或撤销被举报
认证（移除其本户认证，无其他房屋时同步移出认证住户组；同账号同户的
其他待处理异议一并结案）。全部记录按状态可查（举报人/被举报人/房号/
角色/理由/处理人/备注均留痕，账号或认证移除后记录仍可读）。提交与
处理结果均站内通知管理员、举报人与被举报人。真实住户填错房号的，
管理员原有改房号（认证迁移）保留，用迁移不要撤销。

接口：`GET /api/hooey/my-house-members`（本户账号+我提交的异议）、
`POST /api/hooey/house-disputes`（提交）、
`GET /api/hooey/admin/house-disputes?status=pending`、
`POST /api/hooey/admin/house-disputes/{id}/reject|revoke`（管理员）。
迁移新增 `hooey_house_disputes` 表，升级后执行 `php flarum migrate`。
