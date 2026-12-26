# EasySwoole Task

基于 EasySwoole Process 和 Unix Socket 实现的任务组件，支持同步与异步投递、按负载选择 Worker、并发限制、任务过期控制和运行状态统计。

`Task::status()` 提供接单状态、并发数和任务统计。`ProcessRegistry` 提供进程心跳、内存和启动代次。

## 环境要求

- PHP 8.2+
- Swoole 6.2.0+
- `easyswoole/process` `^1.0.3`

## 安装

```bash
composer require easyswoole/task
```

## 定义任务

所有任务都必须实现 `TaskInterface`：

```php
<?php

use EasySwoole\Task\AbstractInterface\TaskInterface;

final class ExampleTask implements TaskInterface
{
    public function __construct(private readonly string $name = 'EasySwoole')
    {
    }

    public function run(int $taskId, int $workerIndex): mixed
    {
        return sprintf(
            'hello %s, taskId=%d, workerIndex=%d',
            $this->name,
            $taskId,
            $workerIndex
        );
    }

    public function onException(
        Throwable $throwable,
        int $taskId,
        int $workerIndex
    ): mixed {
        // 记录日志或执行任务级异常处理
        return null;
    }
}
```

任务实例会随 `Package` 使用 PHP 原生序列化传递给 Worker，因此任务属性也会一并保留。任务对象及其属性必须可序列化，不要保存闭包、连接、文件句柄等无法序列化的运行时资源。

必须传入任务实例，不支持传递类名。任务需要构造参数时，应先在应用层完成实例化：

```php
$task->async(new ExampleTask('EasySwoole'));
```

## 基本使用

以下示例使用前文定义的 `ExampleTask`，假设该类已配置自动加载。在 Server 启动前调用 `attachToServer()`，在请求协程中投递任务。

```php
<?php

use EasySwoole\Task\Task;
use Swoole\Http\Server;

require __DIR__ . '/vendor/autoload.php';

$server = new Server('127.0.0.1', 9501);
$task = new Task();
$task->attachToServer($server);

$server->on('Request', static function ($request, $response) use ($task): void {
    $taskId = $task->async(new ExampleTask('async'));
    $result = $task->sync(new ExampleTask('sync'));
    $response->end(json_encode(['taskId' => $taskId, 'result' => $result]));
});
$server->start();
```

每个 `Task` 实例只能挂载一次。`attachToServer()` 会先保存注册器，再逐个挂载 Worker。即使中途失败，也不能对同一实例重复挂载，以免重复登记已经添加的进程。

挂载后可以通过注册器查看 Task Worker 的心跳、内存和启动代次。

```php
$registry = $task->getProcessRegistry();
$processes = $registry->getProcessInfoList();
```

实际记录在 Worker 启动后出现。注册器必须在 Server fork 前创建，并由查询进程继承同一实例。

## 与其他进程共用注册器

使用 `createProcesses()` 取得 Task Worker，把它们放入应用创建的同一个注册器，再统一挂载。

```php
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Task\Task;

$registry = new ProcessRegistry();
$task = new Task();

foreach ($task->createProcesses() as $worker) {
    $registry->addProcess($worker);
}
// 在这里继续登记应用的其他自定义进程。
$registry->attachToServer($server);
$server->start();
```

此流程由应用持有注册器并负责挂载，进程信息通过 `$registry` 查询。`Task::getProcessRegistry()` 在此流程返回 `null`，该方法仅返回 `Task::attachToServer()` 创建的注册器。

每次 `createProcesses()` 创建一组新的 Worker。配置应在创建前完成，同一组任务的 Socket 路径由一批运行中的 Worker 独占。Worker 的进程 ID 为 `<serverName>.TaskWorker.<编号>`，长度受 Process 组件的 63 字节限制；同一注册器中 ID 唯一。

## 独立启动 Task Worker

独立命令行父进程可以用 `ProcessSupervisor` 启动和回收 Worker。

```php
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessSupervisor;
use EasySwoole\Task\Config;
use EasySwoole\Task\Task;

require __DIR__ . '/vendor/autoload.php';

$config = new Config();
$config->setTempDir('/tmp');
$config->setServerName('TaskDemo');
$task = new Task($config);
$registry = new ProcessRegistry();
foreach ($task->createProcesses() as $worker) {
    $registry->addProcess($worker);
}
$supervisor = new ProcessSupervisor($registry);
$supervisor->start();

try {
    $deadline = microtime(true) + 5;
    while (!array_filter($task->status(), static fn (array $worker) => $worker['accepting'] === 1)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Task Worker 启动超时');
        }
        usleep(10_000);
    }
    // ExampleTask 使用前文的任务定义。
    Swoole\Coroutine\run(static function () use ($task): void {
        var_dump($task->sync(new ExampleTask('standalone')));
    });
} finally {
    $supervisor->shutdown();
    while ($supervisor->hasChildren()) {
        $supervisor->wait();
    }
}
```

父进程在协程外启动、重启和回收 Worker。调用方在 Worker 的 `accepting=1` 后投递任务，在需要时用协程调用 `sync()` 或 `async()`。独立模式的停止与重启由监管父进程执行，Server 模式由 Swoole 管理。具体控制方式可参考 Process 组件的 `ProcessSupervisor`。

## 投递超时

`pushTimeOut` 是一次调用的总时间预算，包括任务序列化、连接 Worker、发送请求、等待响应和解码结果。

```php
$taskId = $task->async(new ExampleTask(), 1.5);
$result = $task->sync(new ExampleTask(), 3.0);
```

异步方法默认使用配置中的超时时间，同步方法默认为 3 秒。超时时间必须是有限数值，传入 `NAN` 或 `INF` 会抛出 `InvalidArgumentException`。小于等于 `0` 表示不设置投递截止时间和任务过期时间。

若调用协程在发送前被取消，客户端检测到取消后会停止投递并返回 `ERROR_CANCELED`。请求发出后，取消只会停止调用方等待，Worker 会继续执行已接单的任务。

超时和取消按阶段检查。业务对象的序列化或解码回调可能运行到截止时间之后，客户端会在回调结束时复查预算。若回调内部的协程 I/O 被取消，应及时返回，后续 I/O 可能清除 Swoole 的取消状态。

**重试前先确认业务结果。** 超时、断开连接或取消时，Worker 可能已经执行了任务。对扣款、写入和通知等操作，应使用业务幂等键避免重复执行。

## Worker 选择与繁忙处理

客户端会读取共享状态表，从尚未达到 `maxRunningNum` 的 Worker 中选择 `running` 最小的一个投递；多个 Worker 负载相同时随机选择。

一次调用只会向一个 Worker 投递一次：

- 不使用任务队列。
- 不会因连接失败、超时或 Worker 竞态繁忙而自动改投其他 Worker。
- 没有可用 Worker，或者选中的 Worker 在投递期间达到并发上限时，返回 `TaskStatus::ERROR_PROCESS_BUSY`。
- 连接失败、发送不完整或收到 EOF 时返回 `ERROR_TRANSPORT_ERROR`。等待超时或总预算耗尽时返回 `ERROR_SOCK_TIMEOUT`。

异步投递成功时，`async()` 返回正整数任务 ID，表示 Worker 已接单，任务可能仍在执行。若成功响应中的 ID 为零、负数或非整数（包括数字字符串），客户端返回 `TaskStatus::ERROR_PROTOCOL_ERROR`。该校验只适用于异步投递，`sync()` 仍可返回负整数、`null` 等业务数据。

## Worker 退出与任务编码注意事项

Worker 收到 SIGTERM 后停止接单并退出监听，等待已开始的任务执行完毕后正常退出。

因此，任务实现必须能够在有限时间内自行结束：

- 不要编写没有退出条件的 `while (true)` 等无限循环。
- 不要执行永久阻塞的网络、文件或进程调用。
- CPU 密集循环不会主动让出协程调度，可能导致信号和其他协程无法及时处理。
- 长循环应设置明确的结束条件，并在适当位置使用协程 I/O 或 `Coroutine::sleep()` 让出执行权。
- 仅添加 `Coroutine::sleep()` 不能让一个永不结束的任务支持优雅退出；任务本身仍然必须具备退出条件。

例如：

```php
use Swoole\Coroutine;

while (!$this->shouldStop()) {
    $this->processBatch();
    Coroutine::sleep(0.001);
}
```

如果任务发生 CPU 死循环或永久阻塞，Worker 将无法完成优雅退出。这属于任务代码问题，组件不会通过强制取消协程来掩盖它。

## 配置

配置必须在调用 `attachToServer()` 或 `createProcesses()` 前完成：

```php
$config = $task->getConfig();

$config->setWorkerNum(4);
$config->setMaxRunningNum(128);
$config->setMaxPackageSize(2 * 1024 * 1024);
$config->setPushTimeOut(5.0);
$config->setServerName('MyApplication');
$config->setTempDir('/tmp');

// 可选任务白名单；每次注册一个 TaskInterface 实现类
$config->addRegistryTask(ExampleTask::class);

$config->setOnWorkerStart(
    static function (\EasySwoole\Task\Worker $worker): void {
        // 每个 Worker 启动后执行一次，可在这里初始化 Worker 级资源
    }
);

$config->setOnException(
    static function (Throwable $throwable, int $workerIndex): void {
        error_log("Task Worker {$workerIndex} failed: {$throwable->getMessage()}");
        throw $throwable;
    }
);
```

| 配置 | 默认值 | 说明 |
| --- | ---: | --- |
| `workerNum` | `3` | Task Worker 数量，范围为 1～512 |
| `maxRunningNum` | `128` | 每个 Worker 的最大并发任务数 |
| `maxPackageSize` | `2 MiB` | Socket 完整帧最大大小（包含 4 字节长度头，最小 512 字节） |
| `pushTimeOut` | `5.0` | 异步投递的默认等待时间 |
| `serverName` | `EasySwoole` | Worker 进程名和 Socket 文件名前缀 |
| `tempDir` | 当前工作目录 | Unix Socket 文件目录 |
| `taskRegistry` | `[]` | 可选任务类白名单；空数组表示不限制 |
| `onWorkerStart` | `null` | Worker 启动回调；每个 Worker 执行一次并接收当前 `Worker` 实例 |
| `onException` | `null` | Worker 级异常处理回调 |

`onWorkerStart` 在每个 Worker 开始监听前调用一次，适合初始化数据库连接等进程内资源。初始化期间 `accepting=0`。Socket 监听成功后，Process 调用 `onListenReady()`，Worker 才将 `accepting` 设为 `1`。启动回调抛出异常、绑定失败或初始化期间收到退出信号时，Worker 会清理状态记录。

完整 Unix Socket 路径由 `tempDir`、`serverName` 和 Worker ID 组成，按字节计算不能超过 100 字节；路径过长会在创建 Worker 前抛出 `InvalidArgumentException`。项目目录较深时建议将 `tempDir` 设置为 `/tmp` 等短路径。

### 异常处理

单个任务的异常先交给 `TaskInterface::onException()`。正常返回时，返回值可作为同步结果，该任务仍计入 `fail`。继续抛出的异常会交给 Worker 级 `onException`。未配置 Worker 级回调时，异常继续向上抛出。

启动或监听失败后，Worker 级回调若只记录日志并返回，Process 的心跳定时器可能让进程继续运行，但监听不会自动恢复。应用可选择重新抛出异常，或由监管进程安排重启。判断 Worker 是否可接单时，请查看 `$task->status()` 中的 `accepting` 和 `running`，不能只看心跳。

## 状态码

组件状态码定义在 `TaskStatus` 枚举中：

```php
use EasySwoole\Task\TaskStatus;

$status = TaskStatus::ERROR_PROCESS_BUSY;

echo $status->value;     // -2
echo $status->message(); // task process busy

if ($result instanceof TaskStatus) {
    echo $result->message();
}
```

| 枚举 | 值 | 说明 |
| --- | ---: | --- |
| `ERROR_PROCESS_BUSY` | `-2` | Worker 繁忙 |
| `ERROR_PROTOCOL_ERROR` | `-3` | 协议错误 |
| `ERROR_ILLEGAL_PACKAGE` | `-4` | 非法任务包 |
| `ERROR_TASK_ERROR` | `-5` | 任务执行异常 |
| `ERROR_PACKAGE_EXPIRE` | `-6` | 任务包已过期 |
| `ERROR_SOCK_TIMEOUT` | `-7` | 投递预算耗尽或 Socket 等待超时 |
| `ERROR_PACKAGE_TOO_LARGE` | `-8` | 任务包超过大小限制 |
| `ERROR_RESPONSE_TOO_LARGE` | `-9` | 同步任务返回值超过大小限制 |
| `ERROR_TRANSPORT_ERROR` | `-10` | 连接失败、发送不完整、等待完整响应时连接断开 |
| `ERROR_CANCELED` | `-11` | 调用方协程被取消 |

协议响应是包含版本号、成功标记、状态码和业务数据的序列化数组。公开 API 对失败状态返回 `TaskStatus` 枚举，业务返回的负整数仍是普通 `int`，两者不会混淆。组件不负责阻止重复投递；需要幂等的任务应由应用层按业务主键处理。

同步任务返回值也通过 PHP 原生序列化传输。无法序列化的返回值会被视为任务错误；编码后的响应超过 `maxPackageSize` 时返回 `ERROR_RESPONSE_TOO_LARGE`。

## 查看 Worker 状态

```php
$status = $task->status();
```

每个 Worker 的状态包含以下字段。

- `accepting` 为 `1` 表示可接单，初始化和退出期间为 `0`
- `running` 为当前占用的并发名额数
- `success` 为成功任务数
- `fail` 记录执行或结果序列化失败的任务数，接单前拒绝的请求不计入
- `pid` 为 Worker 进程 ID
- `startUpTime` 为 Worker 启动时间戳

## 运行测试

```bash
composer test
```

## 设计实现

### 进程与共享状态

`Task` 在 Swoole Server 启动前创建一个共享 `Swoole\Table` 和一个共享任务 ID 原子计数器，然后按照 `workerNum` 创建独立的 Task Worker 进程。

每个 Worker 拥有独立的 Unix Domain Socket，文件名格式为：

```text
{tempDir}/{serverName}.TaskWorker.{workerId}.sock
```

**同一 `tempDir` 下同时运行的多个 Task 实例必须使用不同的 `serverName`。** Process 会在绑定前清理同路径的旧 Socket。每个 Worker 必须独占自己的路径，直到进程退出。运行期间不要替换该路径上的文件。

路径已被普通文件、目录或符号链接占用时，Worker 会拒绝启动。Worker 创建 Socket 时临时使用 `umask(0177)`，使 Socket 权限为 `0600`。监听就绪或绑定失败时恢复原掩码，业务代码沿用原来的文件权限设置。

完整路径按字节计算最多允许 100 字节。macOS 的 `sockaddr_un.sun_path` 通常为 104 字节，Linux 通常为 108 字节；限制为 100 字节是为了给结尾空字符和不同系统实现预留空间。

共享状态表中的每一行对应一个 Worker：

```text
accepting   是否接受新任务
running     当前执行中的任务数
success     成功任务数
fail        失败任务数
pid         Worker 进程 ID
startUpTime Worker 启动时间
```

### Worker 选择

客户端投递任务前读取共享状态表：

1. 排除尚未启动、已经退出或 `accepting != 1` 的 Worker。
2. 排除 `running >= maxRunningNum` 的 Worker。
3. 在剩余 Worker 中选择 `running` 最小的一个。
4. 多个 Worker 负载相同时随机选择。

状态表是负载快照，多个客户端仍可能同时选中同一个 Worker。因此 Worker 收包后还会使用 `Swoole\Table::incr()` 原子增加 `running`，再次检查并发上限。竞态下超过上限的请求会先撤回本次计数，再返回 `ERROR_PROCESS_BUSY`。

组件不会排队，也不会自动改投其他 Worker。这样可以避免调用方不知道任务是否已经送达时发生隐式二次执行。

### 投递协议

任务实例被封装为 `Package`，使用 PHP 原生序列化传输。每一帧由 4 字节网络字节序长度头和序列化数据组成：

```text
+----------------------+-----------------------+
| 4 字节数据长度       | 序列化 Package/响应   |
+----------------------+-----------------------+
```

客户端和 Worker 按序列化数据的字节数加 4 判断帧大小，刚好等于 `maxPackageSize` 时允许传输。Worker 验证长度头后接收包体，反序列化并校验包类型、`TaskInterface` 和可选任务注册表，再检查任务是否过期。

响应使用结构化数组区分状态码和业务结果，因此业务返回负整数时不会被误认为 `TaskStatus`。

### 同步与异步任务

同步任务执行结束时，若已超过截止时间，Worker 跳过结果序列化和回写，按业务执行情况计入 `success` 或 `fail`，并释放并发名额。仍有时间或未设置截止时间时，Worker 将结果序列化一次并通过原连接返回。返回帧超过 `maxPackageSize` 时返回 `ERROR_RESPONSE_TOO_LARGE`。

异步任务分配 ID 后即已接单。Worker 尝试回写 ID，关闭连接，随后在当前协程中执行业务。即使 ID 发送失败，已接单的任务仍会执行。并发名额在业务结束后释放。

### 投递截止时间

客户端用单调时钟计算 `pushTimeOut` 的剩余预算，通过 `Package::expire` 传递 Unix 绝对时间。Worker 收包后只换算一次，在接单、同步结果序列化和回写时共用同一个单调时钟截止时间。非有限的包内截止时间会被判为非法任务包。

Worker 在占用并发名额前检查一次过期时间，已过期的任务返回 `ERROR_PACKAGE_EXPIRE`，不会分配任务 ID 或执行业务。同步结果和异步任务 ID 都按剩余预算回写。若序列化期间预算耗尽，Worker 跳过回写。关闭投递超时后，正常响应也不设发送截止时间。协议错误、繁忙等错误帧最多等待 50 毫秒。

### 优雅退出

Worker 收到 SIGTERM 后先退出调度，再由 Process 关闭监听。

- 空闲 Worker 立即删除状态行。
- 忙碌 Worker 将 `accepting` 设为 `0`，保留运行统计，直到最后一个任务释放并发名额时删除状态行。

正常退出时，Swoole 释放监听 Socket 并清理路径。进程被强杀后若留下 Socket 文件，Process 会在下次启动时清理并复用该路径。

组件不会主动取消已经开始的任务。任务必须具备明确退出条件；CPU 死循环和永久阻塞会阻止 Worker 完成优雅退出。
