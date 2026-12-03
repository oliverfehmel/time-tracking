<?php

namespace App\Mcp;

use JsonSerializable;
use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * The MCP SDK logs tool calls on channel "mcp" (debug level): the raw JSON-RPC payload, the arguments, and on a tool
 * error the request object. Those records end up in dev.log, test.log and any production setup that logs at debug
 * level, so passwords (admin_create_user, admin_update_user) and uploaded logos (admin_upload_logo) are removed first —
 * at any depth, also inside JSON strings and serialisable objects.
 */
#[AsMonologProcessor(channel: 'mcp')]
final class SecretArgumentRedactor implements ProcessorInterface
{
    public const array SECRET_ARGUMENTS = ['password', 'content'];

    private const string REDACTED = '[redacted]';

    public function __invoke(LogRecord $record): LogRecord
    {
        $context = self::redact($record->context);

        return $context === $record->context ? $record : $record->with(context: $context);
    }

    private static function redact(mixed $value): mixed
    {
        if ($value instanceof JsonSerializable) {
            return self::redact($value->jsonSerialize());
        }

        // The raw JSON-RPC payload
        if (is_string($value) && in_array(ltrim($value)[0] ?? '', ['{', '['], true)) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $redacted = self::redact($decoded);

                return $redacted === $decoded ? $value : json_encode($redacted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }

            // Not valid JSON (the SDK logs it before decoding): mask the string values of the secret keys. Possessive
            // quantifiers, so a value of several MB does not exhaust the PCRE limits; if it fails anyway, nothing is kept
            return preg_replace('/"(' . implode('|', self::SECRET_ARGUMENTS) . ')"\s*+:\s*+"(?:[^"\\\\]++|\\\\.)*+"?/s', '"$1":"' . self::REDACTED . '"', $value) ?? self::REDACTED;
        }

        if (!is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            $value[$key] = in_array($key, self::SECRET_ARGUMENTS, true) ? self::REDACTED : self::redact($item);
        }

        return $value;
    }
}
