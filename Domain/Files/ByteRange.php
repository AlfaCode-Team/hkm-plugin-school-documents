<?php

declare(strict_types=1);

namespace Plugins\SchoolDocuments\Domain\Files;

/**
 * One `bytes=a-b` range from a `Range` header, resolved against a known size.
 *
 * Only a single range is honoured. A multi-range request is answered with the
 * whole object, which RFC 9110 permits and which keeps the response one part.
 * An unsatisfiable range is returned as null, and the caller answers the whole
 * object rather than a 416: the legacy never served ranges, so there is no
 * client depending on the 416, and a wrong range header is not worth a refusal.
 */
final readonly class ByteRange
{
    private function __construct(
        public int $start,
        public int $end,
    ) {}

    public function length(): int
    {
        return $this->end - $this->start + 1;
    }

    public static function parse(?string $header, int $size): ?self
    {
        if ($header === null || $size <= 0) {
            return null;
        }

        if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) !== 1) {
            return null;
        }

        [$first, $last] = [$m[1], $m[2]];

        if ($first === '' && $last === '') {
            return null;
        }

        if ($first === '') {
            // A suffix range: the final N bytes.
            $n = (int) $last;

            if ($n <= 0) {
                return null;
            }

            return new self(max(0, $size - $n), $size - 1);
        }

        $start = (int) $first;
        $end   = $last === '' ? $size - 1 : min((int) $last, $size - 1);

        if ($start > $end || $start >= $size) {
            return null;
        }

        return new self($start, $end);
    }
}
