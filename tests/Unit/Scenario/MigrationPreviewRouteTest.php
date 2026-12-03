<?php declare(strict_types=1);
/**
 * @link      https://github.com/monarc-project for the canonical source repository
 * @copyright Copyright (c) 2016-2026 Luxembourg House of Cybersecurity LHC.lu - Licensed under GNU Affero GPL v3
 * @license   MONARC is licensed under GNU Affero General Public License version 3
 */

namespace Monarc\FrontOffice\Tests\Unit\Scenario;

use Laminas\Http\PhpEnvironment\Request;
use Laminas\Router\Http\TreeRouteStack;
use PHPUnit\Framework\TestCase;

/** @coversNothing */
final class MigrationPreviewRouteTest extends TestCase
{
    public function testSpecificSourceRoutesReachAnrMiddlewareAndNormalPermissionAllowlist(): void
    {
        $config = require dirname(__DIR__, 3) . '/config/module.config.php';
        $router = TreeRouteStack::factory(['routes' => $config['router']['routes']]);
        foreach (['source' => 'GET', 'proposal' => 'POST'] as $operation => $method) {
            $name = 'scenario_v1_migration_' . $operation;
            $request = new Request();
            $request->setMethod($method);
            $request->setUri('http://localhost/api/scenario/v1/anrs/78/migration-preview/' . $operation);
            $match = $router->match($request);
            self::assertNotNull($match);
            self::assertSame($name, $match->getMatchedRouteName());
            self::assertSame('78', $match->getParam('anrid'));
            self::assertContains($name, $config['permissions']);
            self::assertStringContainsString('AnrValidationMiddleware', serialize($config['router']['routes'][$name]));
        }
        $request->setUri('http://localhost/api/scenario/v1/anrs/78/migration-preview/source/other');
        self::assertNull($router->match($request));
        $request->setUri('http://localhost/api/scenario/v1/anrs/invalid/migration-preview/source');
        self::assertNull($router->match($request));
    }
}
