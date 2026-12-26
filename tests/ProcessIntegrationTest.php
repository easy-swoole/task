<?php

use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\ProcessSupervisor;
use EasySwoole\Task\AbstractInterface\TaskInterface;
use EasySwoole\Task\Config;
use EasySwoole\Task\Task;
use EasySwoole\Task\TaskStatus;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Swoole\Atomic;
use Swoole\Coroutine;

final class ProcessProbeTask implements TaskInterface
{
    public static Atomic $blockingPid;

    public function __construct(private bool $block = false)
    {
    }

    public function run(int $taskId, int $workerIndex): array
    {
        if ($this->block) {
            self::$blockingPid->set(getmypid());
            $deadline = hrtime(true) + 600_000_000;
            // 真实占用事件循环，验证另一个进程能够观察到心跳停顿。
            while (hrtime(true) < $deadline) {
            }
        }
        return ['pid' => getmypid(), 'workerIndex' => $workerIndex];
    }

    public function onException(Throwable $throwable, int $taskId, int $workerIndex): mixed
    {
        throw $throwable;
    }
}

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ProcessIntegrationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = '/tmp/es-task-process-' . bin2hex(random_bytes(4));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    private function await(callable $condition): mixed
    {
        $deadline = microtime(true) + 5;
        do {
            $result = $condition();
            if ($result) {
                return $result;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);
        self::fail('等待 Task 与 Process 的状态变化超时');
    }

    private function stopSupervisor(ProcessSupervisor $supervisor): void
    {
        $supervisor->shutdown();
        try {
            $this->await(static function () use ($supervisor): bool {
                $supervisor->wait(false);
                return !$supervisor->hasChildren();
            });
        } finally {
            if ($supervisor->hasChildren()) {
                foreach (array_keys($supervisor->getRegistry()->getProcessList()) as $id) {
                    $supervisor->kill($id);
                }
                while ($supervisor->hasChildren()) {
                    $supervisor->wait();
                }
            }
        }
    }

    public function testHandledStartupFailureKeepsWorkerOutOfSchedulingDespiteHeartbeat(): void
    {
        $handled = new Atomic();
        $config = new Config();
        $config->setWorkerNum(1);
        $config->setTempDir($this->directory);
        $config->setOnWorkerStart(static function (): void {
            throw new RuntimeException('startup failed');
        });
        $config->setOnException(static function (Throwable $error) use ($handled): void {
            if ($error->getMessage() === 'startup failed') {
                $handled->add();
            }
        });
        $task = new Task($config);
        $registry = new ProcessRegistry(8);
        $task->attachRegistry($registry);
        $id = $config->getServerName() . '.TaskWorker.0';
        $worker = $registry->getProcess($id);
        $supervisor = new ProcessSupervisor($registry);
        $supervisor->start();
        try {
            $this->await(static fn () => $handled->get() === 1
                && $registry->getProcessInfo($id)['lastHeartbeatDelayMs'] !== null);
            self::assertSame([], $task->status());
            self::assertFileDoesNotExist($worker->getConfig()->getSocketFile());
            self::assertSame(TaskStatus::ERROR_PROCESS_BUSY, $task->sync(new ProcessProbeTask()));
        } finally {
            $this->stopSupervisor($supervisor);
        }
        self::assertNotNull($registry->getProcessInfo($id)['shutdownAt']);
    }

    public function testSupervisorSharesHeartbeatsAndRestartsTaskWorkers(): void
    {
        $config = new Config();
        $config->setWorkerNum(2);
        $config->setTempDir($this->directory);
        $config->setServerName('ProcessTest');
        $task = new Task($config);
        $registry = new ProcessRegistry(8);
        $task->attachRegistry($registry);
        ProcessProbeTask::$blockingPid = new Atomic();
        $supervisor = new ProcessSupervisor($registry);
        $supervisor->start();

        try {
            $this->await(static fn () => count(array_filter(
                $registry->getProcessInfoList(),
                static fn (array $row) => $row['lastHeartbeatDelayMs'] !== null,
            )) === 2 && count($task->status()) === 2);
            Coroutine\run(static function () use ($task, &$reply, &$taskId): void {
                $reply = $task->sync(new ProcessProbeTask());
                $taskId = $task->async(new ProcessProbeTask(true));
            });
            self::assertIsInt($taskId);
            self::assertContains($reply['pid'], array_column($registry->getProcessInfoList(), 'pid'));
            $blockingPid = $this->await(static fn () => ProcessProbeTask::$blockingPid->get());
            $row = array_values(array_filter(
                $registry->getProcessInfoList(),
                static fn (array $row) => $row['pid'] === $blockingPid,
            ))[0];
            $id = $row['processId'];
            usleep(120_000);
            self::assertSame($row['lastHeartbeatAt'], $registry->getProcessInfo($id)['lastHeartbeatAt']);
            $this->await(static fn () => $registry->getProcessInfo($id)['maxHeartbeatDelayMs'] >= 300);
            $this->await(static fn () => array_sum(array_column($task->status(), 'running')) === 0);

            // 先回收另一个 Worker，确保重启后的任务只能由新进程接单。
            foreach (array_keys($registry->getProcessList()) as $otherId) {
                if ($otherId !== $id) {
                    self::assertTrue($supervisor->stop($otherId));
                    $this->await(static fn () => $supervisor->wait(false));
                }
            }
            self::assertTrue($supervisor->restart($id));
            $this->await(static fn () => $supervisor->wait(false));
            $replacement = $this->await(static function () use ($registry, $id, $row) {
                $current = $registry->getProcessInfo($id);
                return $current['generation'] > $row['generation'] && $current['lastHeartbeatAt'] !== null
                    ? $current : null;
            });
            self::assertNotSame($blockingPid, $replacement['pid']);
            $this->await(static fn () =>
                (array_column($task->status(), 'accepting', 'pid')[$replacement['pid']] ?? 0) === 1
            );
            Coroutine\run(static function () use ($task, &$reply): void {
                $reply = $task->sync(new ProcessProbeTask());
            });
            self::assertIsArray($reply);
            self::assertSame($replacement['pid'], $reply['pid']);
        } finally {
            $this->stopSupervisor($supervisor);
        }
        self::assertSame([], $task->status());
        self::assertSame([], glob($this->directory . '/*.sock'));
        foreach ($registry->getProcessInfoList() as $row) {
            self::assertNotNull($row['shutdownAt']);
        }
    }

    public function testServerAttachmentReportsWorkersAndRunsTasks(): void
    {
        $log = $this->directory . '/server.log';
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/process-server.php', $this->directory],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
        );
        self::assertIsResource($process);
        try {
            $this->await(fn () => is_file($this->directory . '/port'));
            $port = (int) file_get_contents($this->directory . '/port');
            $request = static function (string $path) use ($port): array {
                $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $error, $message, 2);
                if ($socket === false) {
                    throw new RuntimeException($message, $error);
                }
                stream_set_timeout($socket, 3);
                fwrite($socket, "GET {$path} HTTP/1.0\r\nHost: localhost\r\nConnection: close\r\n\r\n");
                $response = stream_get_contents($socket);
                fclose($socket);
                return json_decode(explode("\r\n\r\n", $response, 2)[1], true, flags: JSON_THROW_ON_ERROR);
            };
            $state = $this->await(static function () use ($request) {
                $state = $request('/status');
                return count($state['processes']) === 3 && count($state['tasks']) === 2
                    && count(array_filter($state['processes'], static fn (array $row) => $row['lastHeartbeatDelayMs'] !== null)) === 3
                    ? $state : null;
            });
            $reply = $request('/sync');
            self::assertContains($reply['pid'], array_column($state['tasks'], 'pid'));
            self::assertSame('native-worker', $state['processes']['http/0']['processName']);
            self::assertSame(2, count(array_filter(
                $state['processes'], static fn (array $row) => $row['processGroup'] === 'ServerTest.TaskWorker',
            )));
            $old = $state['processes']['ServerTest.TaskWorker.0'];
            self::assertSame(['pid' => $old['pid']], $request('/restart'));
            $replacement = $this->await(static function () use ($request, $old) {
                $state = $request('/status');
                $row = $state['processes']['ServerTest.TaskWorker.0'];
                return $row['generation'] > $old['generation'] && $row['lastHeartbeatDelayMs'] !== null
                    && ($state['tasks'][0]['accepting'] ?? 0) === 1 ? $row : null;
            });
            self::assertNotSame($old['pid'], $replacement['pid']);
            self::assertIsInt($request('/sync')['pid']);
            self::assertSame(['stopping' => true], $request('/stop'));
            $this->await(static fn () => !proc_get_status($process)['running']);
            self::assertSame([], glob($this->directory . '/*.sock'));
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
                $this->await(static fn () => !proc_get_status($process)['running']);
            }
            proc_close($process);
        }
        self::assertStringNotContainsString('Fatal error', file_get_contents($log));
    }
}
