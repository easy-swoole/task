<?php

use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessReporter;
use EasySwoole\Task\AbstractInterface\TaskInterface;
use EasySwoole\Task\Config;
use EasySwoole\Task\Task;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Http\Server;
use Swoole\Timer;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

final class ServerProbeTask implements TaskInterface
{
    public function run(int $taskId, int $workerIndex): array
    {
        return ['pid' => getmypid(), 'workerIndex' => $workerIndex];
    }

    public function onException(Throwable $throwable, int $taskId, int $workerIndex): mixed
    {
        throw $throwable;
    }
}

$directory = $argv[1];
$config = new Config();
$config->setWorkerNum(2);
$config->setTempDir($directory);
$config->setServerName('ServerTest');
$task = new Task($config);
$server = new Server('127.0.0.1', 0, SWOOLE_PROCESS);
$server->set(['worker_num' => 1, 'reactor_num' => 1, 'max_wait_time' => 2, 'log_file' => $directory . '/swoole.log']);
$registry = new ProcessRegistry();
$task->attachRegistry($registry);
$registry->attachToServer($server);
$reporter = null;
$timer = null;

$server->on('Start', static function (Server $server) use ($directory): void {
    file_put_contents($directory . '/port', (string) $server->port);
});
$server->on('WorkerStart', static function (Server $server, int $workerId) use ($registry, &$reporter, &$timer): void {
    $reporter = $registry->registerCurrent("http/{$workerId}", 'native-worker', 'http');
    $reporter->heartBeat();
    $timer = Timer::tick(ProcessReporter::HEARTBEAT_INTERVAL_MS, static fn () => $reporter->heartBeat());
});
$server->on('WorkerStop', static function () use (&$reporter, &$timer): void {
    if ($timer !== null) {
        Timer::clear($timer);
    }
    $reporter?->shutdown();
});
$server->on('Request', static function (Request $request, Response $response) use ($task, $registry, $server): void {
    $response->header('Content-Type', 'application/json');
    $result = match ($request->server['request_uri']) {
        '/sync' => $task->sync(new ServerProbeTask()),
        '/restart' => ['pid' => $task->status()[0]['pid']],
        '/stop' => ['stopping' => true],
        default => ['tasks' => $task->status(), 'processes' => $registry->getProcessInfoList()],
    };
    $response->end(json_encode($result, JSON_THROW_ON_ERROR));
    if ($request->server['request_uri'] === '/stop') {
        Timer::after(10, static fn () => $server->shutdown());
    } elseif ($request->server['request_uri'] === '/restart') {
        \Swoole\Process::kill($result['pid'], SIGTERM);
    }
});
$server->start();
