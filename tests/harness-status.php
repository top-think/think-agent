<?php

$autoload = getenv('THINK_AGENT_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';
require $autoload;

use think\agent\Harness;
use think\ai\Client;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class HarnessStatusProbe extends Harness
{
    public array $saved = [];

    public function setState(bool $stopped, bool $iterable, array $chunks = []): void
    {
        $this->stopped  = $stopped;
        $this->iterable = $iterable;
        $this->chunks   = $chunks;
        $this->start    = microtime(true);
        $this->saved    = [];
    }

    public function runComplete(): array
    {
        return iterator_to_array($this->complete());
    }

    protected function checkConfig($params)
    {
    }

    protected function getSystemPrompt()
    {
        return '';
    }

    protected function getHistoryMessages($round)
    {
        return [];
    }

    protected function resolveConversation($id)
    {
        return null;
    }

    protected function createConversation($data)
    {
        return null;
    }

    protected function createMessage($params)
    {
        return null;
    }

    protected function consumeTokens(): int
    {
        return 0;
    }

    protected function getClient(): Client
    {
        throw new RuntimeException('not used');
    }

    protected function saveMessage(array $data): void
    {
        $this->saved[] = $data;
    }
}

$agent = new HarnessStatusProbe();
$chunks = [['content' => 'done']];

$agent->setState(false, true, $chunks);
$events = $agent->runComplete();
check(($events[0]['stats'] ?? null) !== null, 'complete 应首先发送 stats 事件');
check(($agent->saved[0]['status'] ?? null) === Harness::STATUS_COMPLETED, '正常完成应保存为 STATUS_COMPLETED');
check(($agent->saved[0]['chunks'] ?? null) === $chunks, '正常完成应保存 chunks');

$agent->setState(false, false, $chunks);
$agent->runComplete();
check(($agent->saved[0]['status'] ?? null) === Harness::STATUS_SUSPEND, '挂起结束应保存为 STATUS_SUSPEND');
check(($agent->saved[0]['chunks'] ?? null) === $chunks, '挂起结束应保存 chunks');

$agent->setState(false, true, $chunks);
$agent->stop();
check(($agent->saved[0]['status'] ?? null) === Harness::STATUS_CANCELED, 'stop 应保存为 STATUS_CANCELED');

$agent->runComplete();
check(!array_key_exists('status', $agent->saved[1]), '已停止时 complete 不应覆盖取消状态');

echo "harness status tests passed\n";
