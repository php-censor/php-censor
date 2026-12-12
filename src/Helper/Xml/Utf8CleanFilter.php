<?php

declare(strict_types=1);

namespace PHPCensor\Helper\Xml;

use Override;
use php_user_filter;

use function preg_replace;
use function stream_bucket_append;
use function stream_bucket_make_writeable;

/**
 * @author Dmitry Khomutov <poisoncorpsee@gmail.com>
 */
class Utf8CleanFilter extends php_user_filter
{
    final public const string PATTERN = '/[^\x{0009}\x{000a}\x{000d}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}]+/u';

    /**
     * @param resource $in
     * @param resource $out
     * @param int      $consumed
     * @param bool     $closing
     */
    #[Override]
    public function filter($in, $out, &$consumed, $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            // stream_bucket_make_writeable() returns a mutable bucket; Psalm's stub marks $data as readonly.
            /** @psalm-suppress InaccessibleProperty */
            $bucket->data = preg_replace(self::PATTERN, '', (string) $bucket->data);
            $consumed += $bucket->datalen;

            stream_bucket_append($out, $bucket);
        }

        return \PSFS_PASS_ON;
    }
}
