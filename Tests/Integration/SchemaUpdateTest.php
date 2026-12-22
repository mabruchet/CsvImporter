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
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ColumnTarget;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Profile\ImportProfile;
use CsvImporter\Profile\ProfileRepository;
use Propel\Runtime\Propel;
use Thelia\Test\IntegrationTestCase;

/**
 * A schema statement commits the transaction of a test: this one runs without, and gives the table its shape back.
 */
final class SchemaUpdateTest extends IntegrationTestCase
{
    protected bool $useTransaction = false;

    protected function tearDown(): void
    {
        Propel::getConnection()->exec('ALTER TABLE `csv_importer_profile` MODIFY `mapping` MEDIUMTEXT NOT NULL');
        parent::tearDown();
    }

    private function typeOfTheMapping(): string
    {
        $statement = Propel::getConnection()->prepare('SELECT `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = \'csv_importer_profile\' AND `COLUMN_NAME` = \'mapping\'');
        $statement->execute();

        return (string) $statement->fetchColumn();
    }

    public function testAShopOfTheLastReleaseGetsTheLargeMappingAndTheUpdateReplays(): void
    {
        Propel::getConnection()->exec('ALTER TABLE `csv_importer_profile` MODIFY `mapping` TEXT NOT NULL');
        self::assertSame('text', $this->typeOfTheMapping());

        (new CsvImporter())->postUpdate('2.1.0', '2.1.1');
        (new CsvImporter())->postUpdate('2.1.0', '2.1.1');

        self::assertSame('mediumtext', $this->typeOfTheMapping());
    }

    public function testAProfileOfSeveralThousandColumnsIsKeptWhole(): void
    {
        $columns = ['Ref' => new ColumnTarget(CatalogField::Reference)];

        for ($column = 1; $column <= 1500; ++$column) {
            $columns['Caractéristique '.$column] = new ColumnTarget(CatalogField::Feature, 'Caractéristique '.$column);
        }

        $repository = new ProfileRepository();
        $saved = $repository->save(new ImportProfile(null, 'Large '.bin2hex(random_bytes(4)), ';', 'UTF-8', ',', new ImportMapping($columns)));

        try {
            self::assertGreaterThan(65535, \strlen($saved->mapping->toJson()));
            self::assertCount(1501, $repository->find($saved->id)->mapping->targets);
        } finally {
            Propel::getConnection()->prepare('DELETE FROM `csv_importer_profile` WHERE `id` = ?')->execute([$saved->id]);
        }
    }
}
