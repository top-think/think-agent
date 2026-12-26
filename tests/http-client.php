<?php

$autoload = getenv('THINK_AGENT_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';
require $autoload;
require_once dirname(__DIR__) . '/src/sandbox/Client.php';
require_once dirname(__DIR__) . '/src/sandbox/RequestClient.php';
require_once dirname(__DIR__) . '/src/sandbox/HttpClient.php';

use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use think\agent\sandbox\HttpClient;
use think\agent\sandbox\RequestClient;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class RecordingRequestClient extends RequestClient
{
    public array $requests = [];

    public function __construct()
    {
    }

    public function get(string $uri, array $query = []): array
    {
        $this->requests[] = compact('uri', 'query');

        return [
            'data' => [
                'path' => $query['path'] ?? '/workspace',
                'files' => [],
            ],
        ];
    }
}

final class StreamingRequestClient extends RequestClient
{
    public function __construct(private $source)
    {
    }

    public function rawRequest(string $method, string $uri, array $options): ResponseInterface
    {
        return new Response(200, [], new PumpStream($this->source));
    }
}

$request = new RecordingRequestClient();
$client = new HttpClient($request, 'sandbox-id');

$client->listFiles('/workspace/shared');
check(
    ($request->requests[0]['query']['path'] ?? null) === '/workspace/shared',
    'listFiles 应传递共享文件夹路径'
);

$client->listFiles('/workspace/shared/projects');
check(
    ($request->requests[1]['query']['path'] ?? null) === '/workspace/shared/projects',
    'listFiles 应传递嵌套目录路径'
);

$client->listFiles();
check(
    $request->requests[2]['query'] === [],
    'listFiles 未指定路径时不应传递 path 参数'
);

$produced = 0;
$chunks = [
    "data: {\"type\":\"stdout\",\"content\":\"first\"}\n\n"
        . 'data: {"type":"stdout","content":',
    "\"second\"}\n\n",
    "data: {\"type\":\"exit\",\"exit_code\":0}\n\n",
];
$streamRequest = new StreamingRequestClient(
    static function () use (&$produced, &$chunks): ?string {
        if ($chunks === []) {
            return null;
        }

        $produced++;
        return array_shift($chunks);
    }
);
$streamClient = new HttpClient($streamRequest, 'sandbox-id');
$events = $streamClient->executeCommandStream('printf test');

$events->rewind();
check($events->valid(), '命令流应产出首个事件');
check(
    $events->current() === ['type' => 'stdout', 'content' => 'first'],
    '命令流应立即解析首个完整事件'
);
check(
    $produced === 1,
    '首个事件不应等待后续输出或流结束'
);

$events->next();
check(
    $events->current() === ['type' => 'stdout', 'content' => 'second'],
    '命令流应拼接被拆分的 SSE 事件'
);

$events->next();
check(
    $events->current() === ['type' => 'exit', 'exit_code' => 0],
    '命令流应在退出后结束'
);
$events->next();
check(!$events->valid(), '收到退出事件后命令流应停止');

$errorChunks = [
    "data: {\"type\":\"error\",\"message\":\"failed\"}\n\n",
    "data: {\"type\":\"stdout\",\"content\":\"unexpected\"}\n\n",
];
$errorRequest = new StreamingRequestClient(
    static function () use (&$errorChunks): ?string {
        return array_shift($errorChunks);
    }
);
$errorEvents = (new HttpClient($errorRequest, 'sandbox-id'))
    ->executeCommandStream('printf test');

$errorEvents->rewind();
check(
    $errorEvents->current() === ['type' => 'error', 'message' => 'failed'],
    '命令流应产出错误事件'
);
$errorEvents->next();
check(!$errorEvents->valid(), '收到错误事件后命令流应停止');

echo "http client tests passed\n";
