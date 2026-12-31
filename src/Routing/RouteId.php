<?php

declare(strict_types=1);

namespace MulerTech\BlogBundle\Routing;

/**
 * The numbers an address may carry, an identifier or a page: a longer one exceeds the
 * integer of the database, which answers with an error instead of finding nothing.
 */
final class RouteId
{
    public const string PATTERN = '\d{1,9}';

    /**
     * The number a query parameter holds, or null when it is none a row or a page can have.
     *
     * @return positive-int|null
     */
    public static function parse(string $value): ?int
    {
        $number = 1 === preg_match('/^'.self::PATTERN.'$/D', $value) ? (int) $value : 0;

        return $number > 0 ? $number : null;
    }
}
