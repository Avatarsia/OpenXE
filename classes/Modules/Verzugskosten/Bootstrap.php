<?php
declare(strict_types=1);

namespace Xentral\Modules\Verzugskosten;

use Xentral\Core\DependencyInjection\ContainerInterface;
use Xentral\Modules\Verzugskosten\Service\VerzugskostenCalculator;
use Xentral\Modules\Verzugskosten\Service\BasiszinssatzService;
use Xentral\Modules\Verzugskosten\Service\BundesbankBasiszinsParser;
use Xentral\Modules\Verzugskosten\install\Migration;
use Xentral\Modules\Verzugskosten\Service\VerzugskostenLog;

final class Bootstrap
{
    public static function registerServices(): array
    {
        return [
            'VerzugskostenCalculator' => 'onInitVerzugskostenCalculator',
            'BasiszinssatzService' => 'onInitBasiszinssatzService',
            'VerzugskostenLog' => 'onInitVerzugskostenLog',
        ];
    }

    public static function onInitVerzugskostenCalculator(ContainerInterface $container): VerzugskostenCalculator
    {
        return new VerzugskostenCalculator();
    }

    public static function onInitBasiszinssatzService(ContainerInterface $container): BasiszinssatzService
    {
        $db = $container->get('Database');
        Migration::ensure($db);
        return new BasiszinssatzService($db, new BundesbankBasiszinsParser());
    }

    public static function onInitVerzugskostenLog(ContainerInterface $container): VerzugskostenLog
    {
        $db = $container->get('Database');
        Migration::ensure($db);
        return new VerzugskostenLog($db);
    }
}
