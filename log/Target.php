<?php

namespace baibaratsky\yii\rollbar\log;

use Rollbar\Rollbar;
use yii\log\Logger;

class Target extends \yii\log\Target
{
    private const MAX_DATA_DEPTH = 8;

    protected $requestId;

    /**
     * @return void
     */
    public function init()
    {
        $this->requestId = uniqid(gethostname(), true);
        parent::init();
    }

    /**
     * @return void
     */
    public function export()
    {
        foreach ($this->messages as $message) {
            $levelName = self::getLevelName($message[1]);
            $value = $message[0];
            $context = [
                'category' => $message[2],
                'request_id' => $this->requestId,
                'timestamp' => (int)$message[3],
            ];

            // Keep throwables intact so Rollbar can report their structured stack traces.
            if ($value instanceof \Throwable || is_string($value)) {
                $text = $value;
            } elseif ($value instanceof \Stringable) {
                $text = (string)$value;
            } elseif (is_array($value) || is_object($value)) {
                $text = is_array($value) ? $message[2] : get_debug_type($value);

                // Rollbar builds a trace chain from the message itself.
                if (is_array($value) && ($value['exception'] ?? null) instanceof \Throwable) {
                    $text = $value['exception'];
                    unset($value['exception']);
                }

                // Preserve field names for Rollbar's scrubber and keep SDK context keys separate.
                $context['data'] = self::normalizeData($value, self::MAX_DATA_DEPTH);
            } elseif (is_scalar($value) || $value === null) {
                $text = var_export($value, true);
            } else {
                $text = get_debug_type($value);
            }

            Rollbar::log($levelName, $text, $context);
        }
    }

    protected static function getLevelName($level): string
    {
        if (in_array($level,
            [Logger::LEVEL_PROFILE, Logger::LEVEL_PROFILE_BEGIN, Logger::LEVEL_PROFILE_END, Logger::LEVEL_TRACE])) {
            return 'debug';
        }

        return Logger::getLevelName($level);
    }

    private static function normalizeData(mixed $value, int $depth): mixed
    {
        if (!is_array($value) && !is_object($value)) {
            return (is_resource($value) ? get_debug_type($value) : $value);
        }

        // The SDK traverses nested arrays recursively. Bound the depth even for cyclic input.
        if ($depth === 0) {
            return '[max depth reached]';
        }

        // Keep secondary exceptions useful without serializing trace frames or arguments.
        if ($value instanceof \Throwable) {
            return [
                'class' => get_debug_type($value),
                'message' => $value->getMessage(),
                'code' => $value->getCode(),
                'file' => $value->getFile(),
                'line' => $value->getLine(),
            ];
        }

        $data = [];
        foreach ((array)$value as $key => $item) {
            // PHP prefixes private and protected property keys with a NUL byte.
            if (is_object($value) && is_string($key) && str_starts_with($key, "\0")) {
                continue;
            }

            $data[$key] = self::normalizeData($item, $depth - 1);
        }

        return $data;
    }
}
