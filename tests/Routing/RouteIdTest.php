<?php

declare(strict_types=1);

namespace MulerTech\BlogBundle\Tests\Routing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Routing\Loader\YamlFileLoader;

final class RouteIdTest extends TestCase
{
    /**
     * An identifier beyond the integer of PostgreSQL fails the query instead of finding
     * nothing: the route must not match it.
     */
    #[DataProvider('identifiers')]
    public function testNoRouteTakesAnIdentifierTheDatabaseCannotHold(?string $requirement): void
    {
        self::assertNotNull($requirement, 'the identifier has no requirement');
        self::assertMatchesRegularExpression('{^(?:'.$requirement.')$}D', '999999999');
        self::assertDoesNotMatchRegularExpression('{^(?:'.$requirement.')$}D', '2147483648');
        self::assertDoesNotMatchRegularExpression('{^(?:'.$requirement.')$}D', 'abc');
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function identifiers(): iterable
    {
        $loader = new YamlFileLoader(new FileLocator(\dirname(__DIR__, 2).'/config'));

        foreach (['routes.yaml', 'admin_routes.yaml'] as $file) {
            foreach ($loader->load($file) as $name => $route) {
                foreach ($route->compile()->getPathVariables() as $variable) {
                    if (1 === preg_match('/id$/i', $variable)) {
                        yield $name.' {'.$variable.'}' => [$route->getRequirement($variable)];
                    }
                }
            }
        }
    }
}
