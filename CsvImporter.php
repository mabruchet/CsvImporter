<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace CsvImporter;

use CsvImporter\Hook\StaleHookPurger;
use CsvImporter\Image\ImageHttpClientFactory;
use CsvImporter\Job\RunCatalogImportJob;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Thelia\Core\Install\Database;
use Thelia\Module\BaseModule;

class CsvImporter extends BaseModule
{
    public static function configureServices(ServicesConfigurator $servicesConfigurator): void
    {
        $servicesConfigurator->load(self::getModuleCode().'\\', __DIR__)
            ->exclude([
                __DIR__.'/I18n/*',
                __DIR__.'/Model/*',
                __DIR__.'/Tests/*',
            ])
            ->autowire(true)
            ->autoconfigure(true);

        $servicesConfigurator->set('csv_importer.image_http_client', HttpClientInterface::class)
            ->factory([ImageHttpClientFactory::class, 'create']);
    }

    public static function loadConfiguration(ContainerBuilder $containerBuilder): void
    {
        $containerBuilder->loadFromExtension('framework', [
            'messenger' => ['routing' => [RunCatalogImportJob::class => 'async_heavy']],
        ]);
    }

    public function update($currentVersion, $newVersion, ?ConnectionInterface $con = null): void
    {
        (new StaleHookPurger())->purge(self::getModuleId());
    }

    /**
     * A schema change commits the open transaction: it is played once the update is committed. Nothing calls this again
     * if it fails, so the next activation plays the scripts too.
     */
    public function postUpdate(string $currentVersion, string $newVersion): void
    {
        $this->upgradeSchema(Propel::getConnection());
    }

    public function postActivation(?ConnectionInterface $con = null): void
    {
        (new StaleHookPurger())->purge(self::getModuleId());

        $connection = $con ?? Propel::getConnection();
        $this->installSchema($connection);
        $this->upgradeSchema($connection);
    }

    /**
     * TheliaMain.sql drops the tables before it creates them: it is played only on a shop that has none.
     */
    private function installSchema(ConnectionInterface $connection): void
    {
        $statement = $connection->prepare('SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN (\'csv_importer_profile\', \'csv_importer_job\', \'csv_importer_job_row\')');
        $statement->execute();

        if (0 === (int) $statement->fetchColumn()) {
            (new Database($connection))->insertSql(null, [__DIR__.'/Config/TheliaMain.sql']);
        }
    }

    /**
     * Every script of an update can be replayed. A module whose tables were never installed has nothing to upgrade.
     */
    private function upgradeSchema(ConnectionInterface $connection): void
    {
        $statement = $connection->prepare('SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = \'csv_importer_profile\'');
        $statement->execute();

        if (1 !== (int) $statement->fetchColumn()) {
            return;
        }

        $database = new Database($connection);

        foreach (glob(__DIR__.'/Config/update/*.sql') ?: [] as $script) {
            $database->insertSql(null, [$script]);
        }
    }
}
