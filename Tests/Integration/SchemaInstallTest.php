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

namespace CsvImporter\Tests\Integration;

use CsvImporter\CsvImporter;
use Propel\Runtime\Propel;
use Thelia\Core\Install\Database;
use Thelia\Test\IntegrationTestCase;

/**
 * A schema statement commits the transaction of a test: this one runs without, and gives the tables back.
 */
final class SchemaInstallTest extends IntegrationTestCase
{
    protected bool $useTransaction = false;

    protected function tearDown(): void
    {
        if (3 !== $this->countTables()) {
            (new Database(Propel::getConnection()))->insertSql(null, [\dirname(__DIR__, 2).'/Config/TheliaMain.sql']);
        }

        parent::tearDown();
    }

    public function testTheFirstActivationCreatesTheTables(): void
    {
        Propel::getConnection()->exec('DROP TABLE `csv_importer_job_row`, `csv_importer_job`, `csv_importer_profile`');
        self::assertSame(0, $this->countTables());

        (new CsvImporter())->postActivation(Propel::getConnection());

        self::assertSame(3, $this->countTables());
    }

    public function testActivatingAgainKeepsTheProfiles(): void
    {
        $connection = Propel::getConnection();
        $name = 'Kept '.bin2hex(random_bytes(4));
        $connection->prepare('INSERT INTO `csv_importer_profile` (`name`, `mapping`) VALUES (?, \'{}\')')->execute([$name]);

        try {
            (new CsvImporter())->postActivation($connection);

            $statement = $connection->prepare('SELECT COUNT(*) FROM `csv_importer_profile` WHERE `name` = ?');
            $statement->execute([$name]);
            self::assertSame(1, (int) $statement->fetchColumn());
        } finally {
            $connection->prepare('DELETE FROM `csv_importer_profile` WHERE `name` = ?')->execute([$name]);
        }
    }

    private function countTables(): int
    {
        $statement = Propel::getConnection()->prepare('SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` LIKE \'csv\\_importer\\_%\'');
        $statement->execute();

        return (int) $statement->fetchColumn();
    }
}
