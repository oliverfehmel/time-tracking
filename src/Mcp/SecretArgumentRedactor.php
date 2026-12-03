<?php

namespace App\Mcp;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * The MCP SDK logs the arguments of every tool call (debug level, channel "mcp"). In production the fingers_crossed
 * handler writes those records to the log when anything in the same request fails, so passwords
 * (admin_create_user, admin_update_user) and uploaded logos (admin_upload_logo) are removed first.
 */
#[AsMonologProcessor(channel: 'mcp')]
final class SecretArgumentRedactor implements ProcessorInterface
{
    public const array SECRET_ARGUMENTS = ['password', 'content'];

    public function __invoke(LogRecord $record): LogRecord
    {
        $arguments = $record->context['arguments'] ?? null;
        if (!is_array($arguments) || array_intersect_key($arguments, array_flip(self::SECRET_ARGUMENTS)) === []) {
            return $record;
        }

        foreach (self::SECRET_ARGUMENTS as $name) {
            if (array_key_exists($name, $arguments)) {
                $arguments[$name] = '[redacted]';
            }
        }

        return $record->with(context: ['arguments' => $arguments] + $record->context);
    }
}
