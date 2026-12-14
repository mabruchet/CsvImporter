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

namespace CsvImporter\Tests\Unit\Admin;

use CsvImporter\Admin\ImageArchiveExtractor;
use CsvImporter\Admin\UploadRefused;
use CsvImporter\Admin\UploadStore;
use CsvImporter\Tests\Unit\Reader\XlsxFixtureTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class UploadStoreTest extends TestCase
{
    use XlsxFixtureTrait {
        tearDown as private removeTemporaryFiles;
    }

    protected function tearDown(): void
    {
        (new ImageArchiveExtractor())->remove($this->directory().'/project');
        $this->removeTemporaryFiles();
    }

    public function testAnXlsxWorkbookIsStagedAsAnXlsxFileWithItsHeaders(): void
    {
        $staged = $this->store()->store($this->upload($this->workbook(['Stock' => [['ref', 'titre'], ['06015162', 'Casque']]]), 'Stock 2026.xlsx'));

        self::assertSame(['ref', 'titre'], $staged['headers']);
        self::assertSame('Stock 2026.xlsx', $staged['name']);
        self::assertStringEndsWith('.xlsx', $staged['path']);
        self::assertFileExists($staged['path']);
        self::assertSame(0o600, fileperms($staged['path']) & 0o777);
    }

    public function testACsvFileIsStagedAsBefore(): void
    {
        $staged = $this->store()->store($this->upload($this->file("ref;titre\nA1;Chaise\n"), 'products.csv'));

        self::assertSame(['ref', 'titre'], $staged['headers']);
        self::assertStringEndsWith('.csv', $staged['path']);
    }

    public function testTheExtensionOfAnXlsxUploadIsAcceptedWhateverItsCase(): void
    {
        $staged = $this->store()->store($this->upload($this->workbook(['Stock' => [['ref'], ['A1']]]), 'STOCK.XLSX'));

        self::assertStringEndsWith('.xlsx', $staged['path']);
    }

    public function testAnXlsxWorkbookWithMoreColumnsThanTheLimitIsRefusedAndNothingStaysOnDisk(): void
    {
        $header = array_map(static fn (int $index): string => 'col'.$index, range(1, UploadStore::MAX_COLUMNS + 1));

        try {
            $this->store()->store($this->upload($this->workbook(['Stock' => [$header, array_fill(0, \count($header), 'x')]]), 'wide.xlsx'));
            self::fail('The workbook has too many columns');
        } catch (UploadRefused $refused) {
            self::assertSame('The file has more than %max columns', $refused->getMessage());
        }

        self::assertSame([], glob($this->directory().'/project/var/csv-importer/uploads/*') ?: []);
    }

    public function testAnXlsxWorkbookWithExactlyTheColumnLimitIsAccepted(): void
    {
        $header = array_map(static fn (int $index): string => 'col'.$index, range(1, UploadStore::MAX_COLUMNS));

        self::assertCount(UploadStore::MAX_COLUMNS, $this->store()->store($this->upload($this->workbook(['Stock' => [$header, array_fill(0, \count($header), 'x')]]), 'wide.xlsx'))['headers']);
    }

    public function testATextFileNamedXlsxIsRefusedAndNothingStaysOnDisk(): void
    {
        $path = $this->directory().'/fake';
        file_put_contents($path, "ref;titre\nA1;Chaise\n");

        try {
            $this->store()->store($this->upload($path, 'fake.xlsx'));
            self::fail('The file is not a workbook');
        } catch (UploadRefused $refused) {
            self::assertSame('The file is not a valid Excel workbook: save it again as .xlsx', $refused->getMessage());
        }

        self::assertSame([], glob($this->directory().'/project/var/csv-importer/uploads/*') ?: []);
    }

    public function testAnExtensionOutsideTheListIsRefused(): void
    {
        $this->expectException(UploadRefused::class);
        $this->expectExceptionMessage('The file must be a .csv, .tsv, .txt or .xlsx file');

        $this->store()->store($this->upload($this->workbook(['Stock' => [['ref'], ['A1']]]), 'stock.xls'));
    }

    public function testTheImagesOfAnXlsxImportLiveBesideTheStagedFileAndGoWithIt(): void
    {
        $store = $this->store();
        $staged = $store->store($this->upload($this->workbook(['Stock' => [['ref'], ['A1']]]), 'stock.xlsx'));
        $archive = $this->directory().'/images.zip';
        $zip = new \ZipArchive();
        $zip->open($archive, \ZipArchive::CREATE);
        $zip->addFromString('mug.png', 'png');
        $zip->close();

        $store->storeImages(new UploadedFile($archive, 'images.zip', null, null, true), $staged['path']);
        $images = $store->imagesDirectoryOf($staged['path']);

        self::assertSame(substr($staged['path'], 0, -\strlen('.xlsx')).'.images', $images);
        self::assertFileExists($images.'/mug.png');

        $store->discard($staged['path']);

        self::assertFileDoesNotExist($staged['path']);
        self::assertDirectoryDoesNotExist($images);
    }

    public function testAnXlsxWorkbookWhoseFormulaHasNoResultIsRefusedAndNothingStaysOnDisk(): void
    {
        try {
            $this->store()->store($this->upload($this->workbook(['Stock' => [['prix', 'net'], [40, '=A2*1.8']]]), 'formula.xlsx'));
            self::fail('The formula has no result');
        } catch (UploadRefused $refused) {
            self::assertSame('The cell %cell holds a formula without a result: open the workbook in a spreadsheet program and save it again', $refused->getMessage());
            self::assertSame(['%cell' => 'B2'], $refused->parameters);
        }

        self::assertSame([], glob($this->directory().'/project/var/csv-importer/uploads/*') ?: []);
    }

    public function testAFileOnDiskIsStagedAndOwnedLikeAnUpload(): void
    {
        $store = $this->store();
        $source = $this->file("ref;titre\nA1;Chaise\n");

        $staged = $store->stageFromPath($source, 'work file.csv');

        self::assertSame(['ref', 'titre'], $staged['headers']);
        self::assertSame('work file.csv', $staged['name']);
        self::assertNotSame($source, $staged['path']);
        self::assertSame(0o600, fileperms($staged['path']) & 0o777);
        self::assertTrue($store->owns($staged['path']));
        self::assertFalse($store->owns($source));
        self::assertFileExists($source, 'the source is left where it was');
    }

    public function testAWorkbookOnDiskIsStagedAsAnXlsxFile(): void
    {
        $staged = $this->store()->stageFromPath($this->workbook(['Stock' => [['ref'], ['A1']]]), 'stock.xlsx');

        self::assertStringEndsWith('.xlsx', $staged['path']);
        self::assertSame(['ref'], $staged['headers']);
    }

    public function testAFileOnDiskWithMoreColumnsThanTheLimitIsRefusedAndNothingStaysOnDisk(): void
    {
        $header = implode(';', array_map(static fn (int $index): string => 'col'.$index, range(1, UploadStore::MAX_COLUMNS + 1)));

        try {
            $this->store()->stageFromPath($this->file($header."\n".implode(';', array_fill(0, UploadStore::MAX_COLUMNS + 1, 'x'))."\n"), 'wide.csv');
            self::fail('The file has too many columns');
        } catch (UploadRefused $refused) {
            self::assertSame('The file has more than %max columns', $refused->getMessage());
        }

        self::assertSame([], glob($this->directory().'/project/var/csv-importer/uploads/*') ?: []);
    }

    public function testAPathThatDoesNotExistIsRefused(): void
    {
        $this->expectException(UploadRefused::class);
        $this->expectExceptionMessage('The file cannot be read');

        $this->store()->stageFromPath($this->directory().'/missing.csv', 'missing.csv');
    }

    public function testADirectoryIsRefused(): void
    {
        $this->expectException(UploadRefused::class);
        $this->expectExceptionMessage('The file cannot be read');

        $this->store()->stageFromPath($this->directory(), 'directory.csv');
    }

    public function testASymbolicLinkIsRefusedEvenWhenItPointsAtAValidFile(): void
    {
        $source = $this->file("ref;titre\nA1;Chaise\n");
        $link = $this->directory().'/link.csv';
        symlink($source, $link);

        try {
            $this->store()->stageFromPath($link, 'link.csv');
            self::fail('A link is refused');
        } catch (UploadRefused $refused) {
            self::assertSame('The file cannot be read', $refused->getMessage());
        } finally {
            unlink($link);
        }

        self::assertSame([], glob($this->directory().'/project/var/csv-importer/uploads/*') ?: []);
    }

    public function testAnExtensionOutsideTheListIsRefusedOnDisk(): void
    {
        $path = $this->directory().'/notes.pdf';
        file_put_contents($path, 'x');

        $this->expectException(UploadRefused::class);
        $this->expectExceptionMessage('The file must be a .csv, .tsv, .txt or .xlsx file');

        $this->store()->stageFromPath($path, 'notes.pdf');
    }

    public function testAWorkFileLargerThanADepositIsStagedButADepositThatLargeIsRefused(): void
    {
        $path = $this->directory().'/large.csv';
        $handle = fopen($path, 'w');
        fwrite($handle, "ref;titre\n");
        $line = str_repeat('x', 1000).';'.str_repeat('y', 1000)."\n";

        while (ftell($handle) <= UploadStore::MAX_BYTES + 1024) {
            fwrite($handle, $line);
        }

        fclose($handle);

        try {
            $staged = $this->store()->stageFromPath($path, 'large.csv');
            self::assertSame(['ref', 'titre'], $staged['headers']);
            self::assertGreaterThan(UploadStore::MAX_BYTES, filesize($staged['path']));
            $this->store()->discard($staged['path']);

            try {
                $this->store()->store($this->upload($path, 'large.csv'));
                self::fail('A deposit above the limit is refused');
            } catch (UploadRefused $refused) {
                self::assertSame('The file is larger than %limit MB', $refused->getMessage());
                self::assertSame(['%limit' => '50'], $refused->parameters);
            }
        } finally {
            unlink($path);
        }
    }

    public function testAWorkFileAboveItsOwnCeilingIsRefusedBeforeBeingCopied(): void
    {
        $path = $this->directory().'/huge.csv';
        $handle = fopen($path, 'w');
        fwrite($handle, "ref;titre\n");
        ftruncate($handle, UploadStore::MAX_WORK_FILE_BYTES + 1);
        fclose($handle);

        try {
            $this->store()->stageFromPath($path, 'huge.csv');
            self::fail('The work file is above the ceiling');
        } catch (UploadRefused $refused) {
            self::assertSame(['%limit' => '512'], $refused->parameters);
        } finally {
            unlink($path);
        }

        self::assertSame([], glob($this->directory().'/project/var/csv-importer/uploads/*') ?: []);
    }

    private function store(): UploadStore
    {
        return new UploadStore($this->directory().'/project', new ImageArchiveExtractor());
    }

    private function upload(string $path, string $name): UploadedFile
    {
        return new UploadedFile($path, $name, null, null, true);
    }
}
