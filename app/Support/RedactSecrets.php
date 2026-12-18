<?php

namespace App\Support;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

/**
 * Log tap: masks values under secret-looking keys anywhere in context/extra, as a
 * second line of defence behind "credentials never leave the OnlyFans repository".
 */
class RedactSecrets
{
    private const PATTERN = '/(authorization|api[_-]?key|cookie|token|secret|password|credential|sign|x-bc|session)/i';

    public function __invoke(Logger $logger): void
    {
        foreach ($logger->getHandlers() as $handler) {
            $handler->pushProcessor(fn (LogRecord $record) => $record->with(
                context: $this->redact($record->context),
                extra: $this->redact($record->extra),
            ));
        }
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    public function redact(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match(self::PATTERN, $key)) {
                $values[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $values[$key] = $this->redact($value);
            }
        }

        return $values;
    }
}
