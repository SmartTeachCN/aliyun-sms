# SmartTeachCN Aliyun SMS

`smartteachcn/aliyun-sms` 是供 Flarum 后端扩展使用的短信与一次性验证码服务，许可证为 MIT。对外 PHP 接口位于 `SmartTeachCN\AliyunSms\Contracts`。没有短信 HTTP 端点、手机号字段、绑定流程、OAuth 同步或账户注销逻辑。

## 安装

需要 PHP 8.1 以上的 8.x 版本和 Flarum 1.8.x 或 2.0.x，同时满足对应 Core 和 SDK 的依赖约束。请先在测试站点验证。对于未发布的源码，在论坛根目录用 Composer 的 path 仓库指向本扩展目录。

```sh
composer config repositories.smartteachcn-sms path /absolute/path/to/aliyun-sms
composer require 'smartteachcn/aliyun-sms:@dev'
```

如果已有可用的稳定版本，直接 `composer require smartteachcn/aliyun-sms`。在管理后台启用 **Aliyun SMS**，启用时自动建表。升级时运行 `php flarum migrate` 和 `php flarum cache:clear`。无需额外的队列或缓存服务。

## 配置

### 通过管理后台保存 AccessKey

管理员可以在 **管理后台 → Aliyun SMS → 阿里云访问凭据** 输入 AccessKey ID 和 AccessKey Secret，点击 **保存凭据**。请使用 HTTPS 和仅允许 `dysms:SendSms` 的 RAM 用户。凭据独立保存，与下方模板等设置的保存操作互不影响。保存后页面只提供状态，不能读取原值。更换时必须重新输入完整的一对密钥。清除后台凭据不会撤销阿里云上的 AccessKey，也不会修改环境变量。

后台录入需要 PHP `sodium` 扩展和可写的私有 `storage` 目录。首次保存时自动生成 `storage/aliyun-sms/key`，凭据经认证加密后写入独立的 `aliyun_sms_credentials` 表。禁止通过 Web 访问 `storage`，请将密钥文件与数据库分开安全备份。多节点须共享同一密钥。密钥丢失后需恢复备份或重新录入凭据。升级已有站点时需先执行 `php flarum migrate` 和 `php flarum cache:clear`。

### 通过服务器环境变量配置（优先）

环境变量优先于后台凭据。只要配置了以下任一非空变量，服务就只使用服务器凭据，后台不能新增或替换凭据。配置不完整会报错，不会混用两套凭据。移除全部变量并重载 PHP 后，已有的后台凭据会重新生效。STS 临时凭据请通过环境变量配置。

下面是变量名示例，实际值通过密钥管理系统注入。PHP-FPM 需在对应进程池允许这些变量，变更后重新加载进程。

```sh
export ALIBABA_CLOUD_ACCESS_KEY_ID='<RAM AccessKey ID>'
export ALIBABA_CLOUD_ACCESS_KEY_SECRET='<RAM AccessKey Secret>'
# 仅 STS 临时凭据需要
export ALIBABA_CLOUD_SECURITY_TOKEN='<STS token>'
```

请勿将密钥写入 Flarum 普通设置、仓库、日志或诊断输出。生产环境关闭调试，禁止在反向代理和监控工具中记录凭据接口的请求体及 SDK 请求。避免记录手机号、验证码和挑战 ID。

### 验证码设置

在 **管理后台 → Aliyun SMS** 填写以下设置。保存后刷新页面查看本地配置状态。状态检查凭据是否可读取和设置是否完整，不会发短信，也不能证明账号权限、模板审核或实际送达。

| 设置 | 说明 |
| --- | --- |
| 短信签名 | 阿里云审核通过的签名名称 |
| 默认验证码模板 ID | 必填，例如 `SMS_123456789`，模板只有 `${code}` 一个变量 |
| 按用途指定模板 | 可留空，JSON 对象，例如 `{"gdpr.erasure":"SMS_987654321"}`，区分大小写，未匹配时回退到默认模板 |
| 有效期 | 默认 300 秒，允许 1 至 86400 秒 |
| 重发间隔 | 默认 60 秒，允许 1 至 86400 秒。用户和手机号分别限流，跨用途生效 |
| 最大尝试次数 | 默认每个挑战 5 次，允许 1 至 100 次 |

在现有的 Flarum 定时任务中每分钟执行 `php flarum schedule:run`，本扩展每小时删除过期挑战和限流记录。也可手动运行 `php flarum aliyun-sms:prune`。到期即拒绝验证，清理延迟不会延长有效期。

## 在其他扩展中使用

必选依赖可通过构造函数直接注入 `SmsVerificationInterface` 或 `SmsSenderInterface`。若短信属于可选功能，在调用方的 `composer.json` 中声明 `suggest`，由站点自行选择是否安装和启用。

```json
{
  "suggest": {
    "smartteachcn/aliyun-sms": "为敏感操作提供短信二次验证"
  }
}
```

可选依赖请在处理请求时检查接口及容器绑定，避免在扩展启动时强制注入。缺少服务时应阻止要求短信验证的操作，或采用已经授权的其他验证方式。

```php
use Illuminate\Contracts\Container\Container;
use SmartTeachCN\AliyunSms\Contracts\SmsVerificationInterface;

function verificationService(Container $container): ?SmsVerificationInterface
{
    if (!interface_exists(SmsVerificationInterface::class) || !$container->bound(SmsVerificationInterface::class)) {
        return null;
    }

    return $container->make(SmsVerificationInterface::class);
}
```

### GDPR 调用示例

调用方负责鉴权、防 CSRF、选择固定用途、校验操作归属和更新业务状态。两次请求均由服务端从可信来源取得当前用户已验证的手机号。不要使用浏览器传来的手机号。支持单个中国大陆手机号，可带 `+86`、`86` 或 `0086` 前缀。

```php
// 第一次请求。$user 是已鉴权的 Flarum\User\User。
$sms = verificationService($container) ?? throw new RuntimeException('短信验证不可用');
$challengeId = $sms->send($user, $verifiedPhone, 'gdpr.erasure');
// 将返回的不透明 ID 与当前申请关联，后续请求取回同一个 ID。
```

```php
// 第二次请求。$code 必须保留前导零，按字符串传入。
$sms = verificationService($container) ?? throw new RuntimeException('短信验证不可用');
if (!$sms->verify($user, $verifiedPhone, 'gdpr.erasure', $challengeId, $code)) {
    throw new RuntimeException('验证码无效或已过期');
}
// 仅在此分支由 GDPR 扩展更新自己的申请状态。
```

`send()` 请在可回滚的业务事务之外调用，数据库回滚不能撤销已经提交给运营商的短信。验证码为 6 位随机数字。挑战绑定到用户、规范化号码和用途。重新发送受理后仅替换同一组合的旧挑战。验证错误会扣减该挑战的剩余次数，成功后原子删除。安全保管挑战 ID，服务只持久化其摘要，并用该随机 ID 作密钥计算验证码 HMAC。

### 直接发送模板短信

```php
use SmartTeachCN\AliyunSms\Contracts\SmsSenderInterface;

$sender = $container->make(SmsSenderInterface::class);
$sender->send($verifiedPhone, 'SMS_123456789', ['name' => '张三'], '已审核签名');
```

第四个参数省略时使用后台签名。通用发送接口不创建挑战，也不提供验证码服务的频控。仅供可信 PHP 代码调用，调用方需限制频率和允许的模板。根据 [阿里云 SendSms 文档](https://help.aliyun.com/zh/sms/developer-reference/api-dysmsapi-2017-05-25-sendsms)，正常返回只表示 `Code=OK`，实际送达需查询运营商回执。本扩展不查询回执。

## 错误处理

下列业务异常位于 `SmartTeachCN\AliyunSms\Exceptions`。

| 结果 | 调用方处理 |
| --- | --- |
| `ConfigurationException` | 缺少凭据、签名、默认模板或配置无效。提示管理员检查配置，向用户显示服务暂不可用 |
| `RateLimitedException` | 读取 `$e->retryAfter` 获取剩余秒数，等待用户再次主动请求 |
| `SendFailedException` | `$e->outcomeUnknown` 为 `false` 时请求被拒绝，可用 `$e->providerCode` 排查。为 `true` 时可能已经受理，先查回执，禁止盲目重试 |
| `InvalidArgumentException` / `JsonException` | 检查用户、手机号、用途、模板及可编码的模板参数 |
| `verify()` 返回 `false` | 验证码错误、过期、耗尽、已消费或绑定不匹配。向用户给出统一提示，禁止继续敏感操作 |

`SendFailedException` 提供以下可空的只读属性，供服务端排查：

| 属性 | 阿里云字段 | 用途 |
| --- | --- | --- |
| `$e->providerCode` | `Code` | 定位错误类别 |
| `$e->providerMessage` | `Message` | 查看服务商返回的单行错误说明，最多 512 个字符 |
| `$e->requestId` | `RequestId` | 关联阿里云请求，不是短信回执 `BizId` |
| `$e->failureKind` | 本地分类 | `provider_error`（服务商返回错误）、`transport_error`（HTTP 传输、网络或 TLS 异常）、`sdk_error`（本地 SDK 或 PHP 运行时异常）、`invalid_response`（响应无法解析或缺少有效 `Code`） |
| `$e->exceptionType` | 本地类型 | 解开 Dara 重试包装后的异常类名；正常返回的业务错误没有底层异常，此时为 `null` |

`failureKind` 用于排查原因，不表示能否重发。即使是 `provider_error`，服务端错误也可能无法确认受理结果。只以 `outcomeUnknown` 判断受理状态。网络、TLS 和运行时故障只提供分类与类型，不读取异常文本来猜测原因，也不传递原异常、请求或调用栈。

HTTP 成功但业务拒绝、SDK 返回结构化错误时均可读取。字段缺失、格式不合法或包含收件号码、凭据原值或至少 4 字节的模板参数值时，对应属性为 `null`。网络超时可能没有任何服务商字段。`getMessage()` 仍只返回通用提示，不附带原始 SDK 异常。请勿将异常对象或服务商消息直接返回前端。日志优先记录错误码和请求 ID，服务商消息仍应视作不可信数据，按业务要求脱敏后再使用。

明确拒绝或缺少配置会释放本次占位。结果未知时保留占位至少 30 秒，默认 60 秒。失败不会激活新挑战，原挑战仍按原期限和次数验证。数据库故障也应中止操作，尤其是发送后写库异常时，不能据此认定短信未发出。

## 本地验证

`composer install` 后运行 `composer test:unit`。集成测试使用 Flarum 测试框架，先设置 `DB_DRIVER=mysql`、`DB_HOST`、`DB_PORT`、`DB_DATABASE`、`DB_USERNAME`、`DB_PASSWORD`，并为每套依赖指定独立的 `FLARUM_TEST_TMP_DIR`。**`composer test:setup` 会清空目标数据库，只能指定一次性测试库。** 初始化后运行 `composer test:integration`。测试使用 SDK 替身与内存短信记录器，不向阿里云发请求。并发测试使用独立 PHP 子进程和临时 SQLite 文件，需要 `proc_open` 和 `pdo_sqlite`。修改后台源码后在 `js` 目录执行 `npm install`、`npm run build`。
