<?php

namespace App\Tests\Mcp;

use App\Mcp\SecretArgumentRedactor;
use DateTimeImmutable;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SecretArgumentRedactorTest extends KernelTestCase
{
    public function testPasswordsAndLogosAreRemovedFromToolArguments(): void
    {
        $record = (new SecretArgumentRedactor())(self::record(['name' => 'admin_create_user', 'arguments' => ['email' => 'a@example.test', 'password' => 'secret123']]));

        self::assertSame(['email' => 'a@example.test', 'password' => '[redacted]'], $record->context['arguments']);
        self::assertSame('admin_create_user', $record->context['name']);

        $record = (new SecretArgumentRedactor())(self::record(['arguments' => ['content' => base64_encode('image'), 'filename' => 'logo.png']]));
        self::assertSame(['content' => '[redacted]', 'filename' => 'logo.png'], $record->context['arguments']);
    }

    public function testOtherRecordsStayAsTheyAre(): void
    {
        $record = self::record(['arguments' => ['start' => '08:00']]);
        self::assertSame($record, (new SecretArgumentRedactor())($record));

        $record = self::record(['exception' => 'x']);
        self::assertSame($record, (new SecretArgumentRedactor())($record));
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
    private static function record(array $context): LogRecord
    {
        return new LogRecord(new DateTimeImmutable(), 'mcp', Level::Debug, 'Executing tool', $context);
    }
}
