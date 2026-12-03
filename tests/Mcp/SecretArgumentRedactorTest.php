<?php

namespace App\Tests\Mcp;

use App\Mcp\SecretArgumentRedactor;
use DateTimeImmutable;
use JsonSerializable;
use Mcp\Schema\Request\CallToolRequest;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The records the MCP SDK writes for a tool call (Protocol: "Received message payload.", CallToolHandler: "Executing
 * tool" and "Error while executing tool") must not keep passwords or uploaded logos.
 */
final class SecretArgumentRedactorTest extends KernelTestCase
{
    public function testToolArgumentsAreRedacted(): void
    {
        $record = self::redact(['name' => 'admin_create_user', 'arguments' => ['email' => 'a@example.test', 'password' => 'secret123']]);

        self::assertSame(['email' => 'a@example.test', 'password' => '[redacted]'], $record->context['arguments']);
        self::assertSame('admin_create_user', $record->context['name']);

        $record = self::redact(['arguments' => ['content' => base64_encode('image'), 'filename' => 'logo.png']]);
        self::assertSame(['content' => '[redacted]', 'filename' => 'logo.png'], $record->context['arguments']);
    }

    public function testTheRawPayloadIsRedacted(): void
    {
        $payload = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'admin_update_user', 'arguments' => ['userId' => 7, 'password' => 'secret123']]]);

        $message = self::redact(['message' => $payload])->context['message'];

        self::assertStringNotContainsString('secret123', $message);
        self::assertSame(['userId' => 7, 'password' => '[redacted]'], json_decode($message, true)['params']['arguments']);

        // JSON may start with whitespace, and a batch is an array
        self::assertStringNotContainsString('secret123', self::redact(['message' => "\n " . $payload])->context['message']);
        self::assertStringNotContainsString('secret123', self::redact(['message' => ' [' . $payload . ']'])->context['message']);

        // Not valid JSON (a trailing comma, a truncated body): the values of the secret keys are masked
        $largeLogo = '{"params":{"arguments":{"content":"' . str_repeat('QUJD', 750_000) . 'ret123"},}}';
        foreach (['{"arguments":{"password":"sec\\"ret123",},}', '{"arguments":{"content": "secret123', $largeLogo] as $broken) {
            $masked = self::redact(['message' => $broken])->context['message'];
            self::assertStringNotContainsString('ret123', $masked, $broken);
            self::assertStringContainsString('[redacted]', $masked);
        }
    }

    public function testTheRequestObjectOfAFailedCallIsRedacted(): void
    {
        $request = CallToolRequest::fromArray([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'admin_create_user', 'arguments' => ['password' => 'secret123']],
        ]);

        $record = self::redact(['arguments' => ['password' => 'secret123', '_request' => $request], 'exception' => $exception = new RuntimeException('duplicate')]);

        self::assertStringNotContainsString('secret123', (string) json_encode($record->context));
        self::assertSame($exception, $record->context['exception'], 'other objects stay as they are');
    }

    public function testOtherRecordsStayAsTheyAre(): void
    {
        foreach ([['arguments' => ['start' => '08:00']], ['message' => '{"method":"tools/list"}'], ['message' => '{not json'], []] as $context) {
            $record = new LogRecord(new DateTimeImmutable(), 'mcp', Level::Debug, 'x', $context);
            self::assertSame($record, (new SecretArgumentRedactor())($record));
        }

        $nested = self::redact(['response' => new class implements JsonSerializable {
            public function jsonSerialize(): array
            {
                return ['result' => ['userId' => 1]];
            }
        }]);
        self::assertSame(['result' => ['userId' => 1]], $nested->context['response']);
    }

    public function testTheMcpLoggerRedacts(): void
    {
        /** @var Logger $logger */
        $logger  = static::getContainer()->get('monolog.logger.mcp');
        $handler = new TestHandler();
        $logger->pushHandler($handler);

        $logger->debug('Executing tool', ['name' => 'admin_update_user', 'arguments' => ['userId' => 1, 'password' => 'secret123']]);

        self::assertSame(['userId' => 1, 'password' => '[redacted]'], $handler->getRecords()[0]->context['arguments']);
    }

    /**
     * @param array<string,mixed> $context
     */
    private static function redact(array $context): LogRecord
    {
        return (new SecretArgumentRedactor())(new LogRecord(new DateTimeImmutable(), 'mcp', Level::Debug, 'Executing tool', $context));
    }
}
