<?php

$autoload = getenv('THINK_AGENT_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';
require $autoload;

use think\agent\Agent;
use think\agent\Harness;
use think\agent\tool\Args;
use think\agent\tool\FunctionCall;
use think\ai\Client;

function checkToolRegistration(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class CountingTool extends FunctionCall
{
    public function __construct(
        private object $counter,
        string $description,
    ) {
        $this->description = $description;
    }

    public function toLlm($name)
    {
        ++$this->counter->calls;

        return parent::toLlm($name);
    }

    protected function run(Args $args)
    {
        return null;
    }
}

final class ToolRegistrationProbe extends Agent
{
    protected function init($params)
    {
    }

    protected function buildPromptMessages()
    {
        return [];
    }

    protected function complete()
    {
    }

    protected function getClient(): Client
    {
        throw new RuntimeException('not used');
    }

    public function registerFunction(string $name, FunctionCall $tool): void
    {
        $this->addFunction($name, $tool);
    }

    public function registerPlugin(string $name, string $tool, array $options = []): void
    {
        $this->addPlugin($name, $tool, [], $options);
    }

    public function registerMcpServer(string $name, string $url): void
    {
        $this->addMcpServer($name, $url);
    }

    public function tools(): array
    {
        return $this->tools;
    }

    public function functions(): array
    {
        return $this->functions;
    }

    public function resetRegistrations(): void
    {
        $this->resetTools();
    }

    public function messageChunks(object $message): array
    {
        return $this->getMessageChunks($message);
    }
}

checkToolRegistration(!property_exists(Agent::class, 'canUseTool'), 'Agent 不应再声明 canUseTool');
checkToolRegistration(!property_exists(Harness::class, 'canUseTool'), 'Harness 不应再声明 canUseTool');
checkToolRegistration(!property_exists(Agent::class, 'plugins'), 'Agent 不应保存插件配置副本');
checkToolRegistration(!property_exists(Agent::class, 'mcpServers'), 'Agent 不应保存 MCP 配置副本');

$agent = new ToolRegistrationProbe();
checkToolRegistration($agent->tools() === [], '未注册工具时应返回空列表');

$counter = (object)['calls' => 0];
$original = new CountingTool($counter, 'original');

$agent->registerPlugin('deepseek', 'search', ['alias' => 'web_search']);
$agent->registerMcpServer('docs', 'https://mcp.example.com/sse');
$agent->registerFunction('existing', $original);

$tools = $agent->tools();
checkToolRegistration(count($tools) === 3, '函数、插件和 MCP 应直接进入工具列表');
checkToolRegistration(($tools[0]['type'] ?? null) === 'plugin', '插件应在注册时立即追加');
checkToolRegistration(($tools[1]['type'] ?? null) === 'mcp', 'MCP 应在注册时立即追加');
checkToolRegistration(($tools[2]['function']['name'] ?? null) === 'existing', '函数应在注册时立即追加');
checkToolRegistration($counter->calls === 1, '函数定义应在注册时生成一次');
checkToolRegistration(array_keys($agent->functions()) === ['existing'], '函数应同时进入执行注册表');

$agent->tools();
checkToolRegistration($counter->calls === 1, '读取工具列表不应重新生成工具定义');

$snapshot = $agent->tools();
$dynamic = new CountingTool($counter, 'dynamic');
$agent->registerFunction('dynamic', $dynamic);
checkToolRegistration(count($snapshot) === 3, '新注册不应修改已经取得的工具快照');
checkToolRegistration($counter->calls === 2, '函数注册时应只生成新函数的定义');

$tools = $agent->tools();
checkToolRegistration(count($tools) === 4, '注册后工具列表应立即包含新函数');
checkToolRegistration($counter->calls === 2, '读取工具列表不应再次生成定义');
checkToolRegistration(
    array_keys($agent->functions()) === ['existing', 'dynamic'],
    '动态函数注册应立即更新执行注册表',
);
$functions = array_values(array_filter(
    $tools,
    fn (array $tool) => ($tool['type'] ?? null) === 'function',
));
$names = array_column(array_column($functions, 'function'), 'name');
checkToolRegistration($names === ['existing', 'dynamic'], '函数工具应按注册顺序排列');

$replacement = new CountingTool($counter, 'replacement');
$agent->registerFunction('existing', $replacement);
$tools = $agent->tools();
$functions = array_values(array_filter(
    $tools,
    fn (array $tool) => ($tool['type'] ?? null) === 'function',
));
checkToolRegistration($counter->calls === 3, '同名函数应只生成一次替换定义');
checkToolRegistration(count($tools) === 4, '同名函数重新注册不应改变工具数量');
checkToolRegistration(count($functions) === 2, '同名函数重新注册不应产生重复工具');
checkToolRegistration(
    ($functions[0]['function']['description'] ?? null) === 'replacement',
    '同名函数重新注册应使用最新定义',
);

$history = $agent->messageChunks((object)[
    'chunks' => [[
        'tools' => [[
            'id' => 'call_1',
            'name' => 'removed_tool',
            'arguments' => '{"value":1}',
            'response' => ['ok' => true],
        ]],
    ]],
]);
checkToolRegistration(count($history) === 2, '历史消息应还原工具调用和响应');
checkToolRegistration(($history[0]['role'] ?? null) === 'assistant', '历史应保留 assistant 工具调用');
checkToolRegistration(($history[1]['role'] ?? null) === 'tool', '历史应保留 tool 响应');
checkToolRegistration(($history[1]['name'] ?? null) === 'removed_tool', '已注销工具的历史仍应还原');

$agent->resetRegistrations();
checkToolRegistration($agent->tools() === [], '重置后不应残留函数、插件或 MCP 工具');
checkToolRegistration($agent->functions() === [], '重置后不应残留函数执行注册');

echo "tool registration tests passed\n";
