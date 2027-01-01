<?php

declare(strict_types=1);

namespace PdfLib\Tests\Archive;

/**
 * Stream that takes at most 1000 bytes at a time, and no more than a given amount.
 */
final class SlowStream
{
    public static string $received = '';

    public static int $capacity = PHP_INT_MAX;

    /** @var resource|null */
    public $context;

    /**
     * @return resource
     */
    public static function open(int $capacity = PHP_INT_MAX)
    {
        self::$received = '';
        self::$capacity = $capacity;
        if (!in_array('slow', stream_get_wrappers(), true)) {
            stream_wrapper_register('slow', self::class);
        }
        $handle = fopen('slow://x', 'wb');
        if ($handle === false) {
            throw new \RuntimeException('Could not open the stream');
        }

        return $handle;
    }

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        $count = min(1000, strlen($data), self::$capacity - strlen(self::$received));
        self::$received .= substr($data, 0, $count);

        return $count;
    }
}
