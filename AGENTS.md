# fast-admin · 智能体作业说明

`create-project` 骨架仓：装完即得一个可跑的后台站点（`www/` + `app/` + `config/`），业务框架是
**编译进 PHP 的 `xqkeji` 扩展**，不在本仓源码里。本文件讲这里的目录、双入口和清单怎么用；
框架本身的作业规则在框架源码仓 `AGENTS.md`（见 §6 指针）。

## 1. 装机后的目录

| 路径 | 作用 | 入库? |
|---|---|---|
| `www/index.php` | fpm 入口，只此一个 PHP | 是 |
| `psr-worker.php` + `.rr.yaml` | RoadRunner 常驻入口与契约，**注释即文档** | 是 |
| `app/<模块>/` | 业务模块（示例模块 `app/example`） | 是 |
| `app/composer/Install.php` | `composer create-project` 末尾的交互装机（生成 `config/container.php`） | 是 |
| `config/{param,event,midware,router}.php` | 全局参数、事件、中间件、**站点入口路由**（`/` 由站点自己声明，需扩展 ≥ 1.6.9；旧版不读） | 是 |
| `config/{container,loader,composer}.php` | **装机时生成**，`.gitignore` 排除 | 否 |
| `www/asset/`、`www/upload/`、`resource/`、`vendor/` | 运行时目录，只留 `.gitkeep` | 否 |
| `docs/*.json` | 由 `bin/agentdoc.php` 生成的清单 | 是（生成物） |
| `bin/release.sh` + `.githooks/` | 发布与标签拦截 | 是 |

## 2. 模块形状（看 `app/example`）

`config/{router,container,acl,menu,event,param}.php` + `controller/action/` + `event/` +
`form/{element,template}/` + `lang/zh_cn.php` + `model/` + `view/`。

骨架目录是空的，**形状写在文件头注释里**：`config/router.php` 给了 `rule/handler/host/method`
四键与 `[2]@[3]` 占位符语法，`lang/zh_cn.php` 给了 `{模块} {页面} {动作}` 的键约定。新增页面先照抄注释，
不要凭 PHP 习惯造新键。控制器动作放在 `controller/action/`，由框架的 `mvc\Action` 体系调度。

根路径 `/` 由站点根的 `config/router.php`（§1 那一格）声明，模块不注册 `/`：静态路由后注册的赢、
动态的先注册的赢，方向相反，只有这个全局文件被框架放在两头都赢的位置。换门面就是改那一行的 `handler`。

## 3. 双入口：改行为要先认准是哪条路

- **fpm**：`www/index.php` —— 每请求新建，超全局与静态属性天然干净。
- **RR 常驻**：`psr-worker.php` + `.rr.yaml` —— 进程跨请求复用，**必须**按 `.rr.yaml` 与
  `psr-worker.php` 里的注释维持契约（`App::reset()` 顺序、catch 里 `SessionManager::endRound()`、
  `display_errors=0`、`error_log=/home/log/...`、`XQ_TRUSTED_PROXIES`、`num_workers`/`max_jobs`）。
  那些注释是实测结论，本文件不复述；要动常驻行为，先读它们。

框架侧的常驻支持在 `xqkeji` 扩展里（`XQ_RESIDENT` 入口与 reset 批次），别在应用层重复造一轮清理。

## 4. 框架清单（本仓的核心便利）

`docs/*.json` 是**维护机上从同级仓现编现出的清单**，不是手写文档：`xqkeji-api.json`（应用侧真用到的框架类与方法，
带中文语义）、`app-inventory.json`（应用侧表单元素/表格/事件/模型的名录）、`js-assets.json`
（`xq-res/*` 前端包的 globals 与站点落点）。每份 JSON 的 `meta` 带**版本三元组**
（框架版本 / 源 ref / 标签 / 生成时间）——引用框架行为时先核对这三个值。

30 秒自证现场版本：

```
php -r "echo phpversion('xqkeji'), PHP_EOL;"
```

与 `docs/xqkeji-api.json` 的 `meta.ext_version` 不符 → 清单可能超前或滞后，改用反射现取名录：
`php bin/agentdoc.php`（源码仓缺失时它自己降级到 `--from-reflection`），或直接在站点里
`get_declared_classes()` + `ReflectionClass`。

重新生成（会同时重写本文件的三个生成区块）：

```
php bin/agentdoc.php           # 生成三份 JSON 并重写区块；改写区块不算漂移，退出码 0
php bin/agentdoc.php --check    # 只判断产物与源码是否漂移，CI/提交前用（有差异退出码 1）
php bin/agentdoc.php --paths     # 只打印各输入源解析到的位置与可用性，不落盘（换机器第一步自检）
```

装配器**用当前进程的 php.ini** 起子进程跑框架仓的 `tools/agentdoc.php`（它要 mbstring 截断中文注释）；子进程的
stderr 与 stdout **分流**——并流会把「扫描目录不存在」这类告警拼在 JSON 前面，把「布局不同」误报成「生成失败」。
告警原样转述到本进程 stderr。是否降级只看产物的 `meta.mode`：`zep-source` 带中文语义，`reflection` 只有名录，
`unavailable` 说明既没有源码仓、本进程也没装载扩展。

### 这份清单是谁跑的

**只有维护机跑**：三个输入源按同级 checkout 摆放（下表），生成器把结果落进 `docs/*.json` 和下面三个区块。
装机用户 `composer create-project` 之后只读这些 JSON，不必重跑。本文与产物都不写盘符，换布局只改环境变量。

| 输入源 | 默认位置（相对本仓根）｜覆盖变量 | 它供给哪一列 | 缺失后果 |
|---|---|---|---|
| 框架源码仓 | `../../xqkeji`｜`XQ_EXT_REPO` | `xqkeji-api.json`：中文 docblock、全量成员（含 protected、`{get,set}` 展开）、`used` 的排序依据 | 退回 `reflection`（前提是本进程装载了扩展，否则 `unavailable`）：只有本类 public 方法，`doc`/`used` 恒空 → §7 只剩「按方法数取前 15」 |
| 应用侧引用扫描 | `../xq-app-base/src,../xq-app-admin/src,app`｜`XQ_APP_REPOS` | 两处：框架清单的 `used` 计数（决定 §7 取舍）**和** §8「角色\|数量\|代表类」整块 | §8 少一块来源；全都不存在时 `used` 无出处，源码模式返回 0 个类并告警 |
| 前端资产包 | `../../xq-res`｜`XQ_RES_DIR` | `js-assets.json` 的五列：包 / 标签 / 站点目录 / `window` 全局 / README 契约小节 | §9 只剩一行提示，五列一起没（契约列 18 包里只有 4 包有） |

装机后同一份信息在哪：

- **前端资产包**：映射就写在 `vendor/xqkeji/xq-res-*/composer.json` 的 `extra.post-package-install` 里，
  装完之后 `www/asset/<包>/` 是拷好的结果——这两处都不需要重跑生成器。
- **应用侧源码**：`vendor/xqkeji/xq-app-{base,admin}/src` 也在（这些包没设 `export-ignore`），但 `used`
  计数是「框架侧看谁在用我」的视图，消费者用不上。
- **框架源码**：vendor 里**没有**——框架是编译进 PHP 的扩展。消费者要现场核对 API 只能反射
  （`get_declared_classes()` + `ReflectionClass`），或者直接读本仓已落盘的 `docs/xqkeji-api.json`。

把 `XQ_RES_DIR` 指到 `vendor/xqkeji` 会拿错版本号：包的 `ref`/标签是 `git -C` 现取的，vendor 里没有 `.git`
时 git 向上冒泡到**消费方自己的仓**，每个包都记成同一个假标签（`--paths` 会就此告警）。装机版本要看
`vendor/composer/installed.json` 的 `version` / `source.reference`，生成器目前不读它。

`docs/*.json` 与三个区块只记仓名和相对配置串，跨机器重跑不会制造只属于本机的 diff。
**注意 `../xqkeji` 不是框架源码仓**——那是运行环境/部署文档仓，框架源码在 `../../xqkeji`。

下面三个区块由 `bin/agentdoc.php` 维护，**不要手改**；要改内容就改生成脚本或源仓注释。

## 5. 雷区（都撞过）

1. `xq-res/*` 前端包靠 composer 的 `extra.post-package-install` 调 `xqkeji\composer\Asset::copyDirs`
   把 `vendor/xqkeji/<pkg>/src/` 拷进 `www/asset/<目录>/`。而 `www/asset/**` 被 `.gitignore` 排除——
   **`composer require` 之后没有真正 install 过，框架里 `addJsFile('/asset/...')` 会静默 404**，
   页面没有报错只有空白。判据：看 `www/asset/<目录>` 是否存在，而不是看 `vendor/` 里有没有包。
2. `config/container.php` / `loader.php` / `composer.php` 是装机生成的，仓库里根本没有；
   找不到它们时先跑 `composer install`，别在仓里新建。
3. 框架 API 不确定时**先查 `docs/xqkeji-api.json`，再 `ReflectionClass`，最后才问维护者**；
   扩展是编译产物，grep 本仓 `app/` 找不到调用点不代表框架没有这个方法。
4. `.rr.yaml` 与 `psr-worker.php` 的注释里写明了每个键的实测依据，**改动要连着注释一起改**；
   只调数值不留依据会让下一轮重新踩。
5. 发布走 `bin/release.sh`（写 CHANGELOG → 提交 → 打标签 → 推送）。`git tag` 被
   `.githooks/reference-transaction` 拦住的情形是"该版本不在 CHANGELOG.md"；绕过方式是
   `git -c core.hooksPath= tag <版本> <提交>`，只在补打历史标签时用。
6. 本仓是公开仓（AGPL 双重授权）：不要把框架源码仓的 `.zep` 设计散文抄进来，清单只保留
   名录、签名与一句话语义。

## 6. 指针

指针一律写「仓名 + 相对默认位置」，别人机器上盘符不同也能靠 §4 的布局表换算。

| 要做什么 | 去哪里 |
|---|---|
| 改框架源码 / Zephir 语法雷区 / 发版与二进制校验 | 框架源码仓 `xqkeji` 根部的 `AGENTS.md`（默认 `../../xqkeji/AGENTS.md`） |
| `xq` 命令精确参数 | `vendor/xqkeji/composer/AGENTS.md`（**`composer install` 之后才存在**，没装 vendor 时这条是死链） |
| 运行环境、容器拓扑、站点/端口 | 运行环境仓 `dnmmp` 的 `AGENTS.md`（默认 `../dnmmp/AGENTS.md`）与 `../xqkeji/README.md`（部署文档仓） |
| 框架二进制的版本对应关系 | 二进制仓 `php-xqkeji`（默认 `../../php-xqkeji`，远端见 `git -C ../../php-xqkeji remote -v`）：`CHANGELOG.md` + `.dll`/`.so` |

## 7. 框架类清单（应用侧实际引用）

<!-- BEGIN xqkeji-api -->
<!-- 由 bin/agentdoc.php 生成，勿手改 -->
出处：`xqkeji` 1.6.9 / 4c53513 / 标签 1.6.9

| 类 | 公开方法 | 被 app 引用 | 说明 |
|---|--:|--:|---|
| `xqkeji\form\element\ListItem` | 9 | 40 | TableHtml |
| `xqkeji\mvc\builder\Model` | 1 | 15 | 模型构建器用于动态生成模型，可以选择是否编译成表单类文件 |
| `xqkeji\form\element\Text` | 1 | 13 | AbstractElement |
| `xqkeji\form\Form` | 1 | 10 | This component allows to build forms using an object-oriented interface |
| `xqkeji\form\element\ListFoot` | 2 | 8 | TableElement |
| `xqkeji\form\Table` | 17 | 7 | AbstractForm |
| `xqkeji\form\element\Button` | 1 | 7 | Component INPUT[type=submit] for forms |
| `xqkeji\App` | 29 | 6 |  |
| `xqkeji\form\element\Number` | 1 | 6 | AbstractElement |
| `xqkeji\form\element\Div` | 0 | 6 | Html |
| `xqkeji\mvc\Controller` | 21 | 4 | Service |
| `xqkeji\form\element\Password` | 1 | 4 | AbstractElement |
| `xqkeji\Event` | 14 | 3 |  |
| `xqkeji\mvc\model\Config` | 7 | 3 | Model |
| `xqkeji\form\element\Select` | 6 | 3 | AbstractElement |
<!-- END xqkeji-api -->

## 8. 应用侧名录（元素/表格/事件/模型）

<!-- BEGIN app-inventory -->
<!-- 由 bin/agentdoc.php 生成，勿手改 -->
出处：本仓 b52ad65；扫描目录 ../xq-app-base/src,../xq-app-admin/src,app

| 角色 | 数量 | 代表类 |
|---|--:|---|
| form | 85 | `xqkeji\app\admin\form\ChangePassword` |
| table | 68 | `xqkeji\app\admin\table\Attach` |
| composer | 2 | `xqkeji\app\admin\composer\Install` |
| controller | 14 | `xqkeji\app\admin\controller\Doc` |
| event | 1 | `xqkeji\app\admin\event\Dept` |
| model | 3 | `xqkeji\app\admin\model\Dept` |
| traits | 2 | `xqkeji\app\admin\traits\FileDelete` |
<!-- END app-inventory -->

## 9. 前端资产包

<!-- BEGIN js-assets -->
<!-- 由 bin/agentdoc.php 生成，勿手改 -->
出处：`../../xq-res`（相对本仓根，`XQ_RES_DIR` 可覆盖；「标签」列是逐包 `git describe` 现取，包目录自己没有 `.git` 时会向上冒泡成宿主仓的同一个标签，vendor 安装下不可信，装机版本看 `vendor/composer/installed.json`）

| 包 | 标签 | 站点目录 | window 全局 | README 契约小节 |
|---|---|---|---|---|
| `xqkeji/xq-res-admin-layout` | v1.1.9 | www/asset/xq-admin-layout | xqAddTab |  |
| `xqkeji/xq-res-admin-page` | v1.7.4 | www/asset/xq-admin-page | xqConfirm xqMask xqRows xqUnMask |  |
| `xqkeji/xq-res-bootstrap` | v1.0.6 | www/asset/bootstrap |  |  |
| `xqkeji/xq-res-bootstrap-fileinput` | v1.0.6 | www/asset/bootstrap-fileinput |  |  |
| `xqkeji/xq-res-bootstrap-icons` | v1.0.5 | www/asset/bootstrap-icons |  |  |
| `xqkeji/xq-res-bootstrap-select` | v1.0.7 | www/asset/bootstrap-select |  |  |
| `xqkeji/xq-res-click-captcha` | v2.1.7 | www/asset/xq-click-captcha | xqClickCaptcha | 3：接口契约、宿主表单复位契约 |
| `xqkeji/xq-res-hugerte` | v1.0.4 | www/asset/hugerte |  |  |
| `xqkeji/xq-res-image-captcha` | v2.1.1 | www/asset/xq-image-captcha | xqImageCaptcha | 3：接口契约、宿主表单复位契约 |
| `xqkeji/xq-res-jquery` | v1.0.5 | www/asset/jquery |  |  |
| `xqkeji/xq-res-overlayscrollbars` | v1.0.5 | www/asset/overlayscrollbars |  |  |
| `xqkeji/xq-res-rows` | v1.0.3 | www/asset/xq-rows | xqConfirm xqRows | 1：标记契约 |
| `xqkeji/xq-res-slide-captcha` | v2.1.6 | www/asset/xq-slide-captcha | xqSlideCaptcha | 3：接口契约、宿主表单复位契约 |
| `xqkeji/xq-res-tab-form` | v1.0.10 | www/asset/xq-tab-form |  |  |
| `xqkeji/xq-res-tinymce` | v1.0.7 | www/asset/tinymce |  |  |
| `xqkeji/xq-res-treegrid` | v1.0.11 | www/asset/xq-treegrid | xqConfirm xqTreegrid |  |
| `xqkeji/xq-res-xq-confirm` | v1.0.15 | www/asset/xq-confirm | xqConfirm |  |
| `xqkeji/xq-res-xq-mask` | v1.0.9 | www/asset/xq-mask | xqMask xqUnMask |  |
<!-- END js-assets -->
