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

namespace CsvImporter\Import;

use CsvImporter\Image\ImagePass;
use CsvImporter\Job\ImportJobRepository;
use CsvImporter\Job\JobStatus;
use CsvImporter\Lookup\CatalogLookupFactory;
use CsvImporter\Mapping\CatalogField;
use CsvImporter\Mapping\ImportMapping;
use CsvImporter\Mapping\MappingValidator;
use CsvImporter\Model\CsvImporterJob;
use CsvImporter\Profile\ProfileRepository;
use CsvImporter\Reader\ReaderFactory;
use CsvImporter\Reader\SourceRow;
use CsvImporter\Reader\TabularReader;
use CsvImporter\Reader\UnreadableFileException;
use CsvImporter\Report\ReportMessage;
use CsvImporter\Rule\RuleDefinitionException;
use CsvImporter\Rule\RuleSet;
use CsvImporter\Rule\RuleSetFactory;
use Propel\Runtime\Propel;
use Symfony\Component\Lock\LockFactory;
use Thelia\Log\Tlog;
use Thelia\Model\Currency;
use Thelia\Model\Lang;

final readonly class CatalogImportRunner
{
    private const PROGRESS_STEP = 25;

    /** lines of a simulation whose values changed by a rule are shown, next to the values of the file */
    public const PREVIEW_LINES = 10;

    private const PREVIEW_LENGTH = 80;

    public function __construct(
        private ProfileRepository $profiles,
        private ImportJobRepository $jobs,
        private MappingValidator $validator,
        private RowProcessor $processor,
        private CatalogLookupFactory $lookups,
        private LockFactory $locks,
        private ImagePass $images,
        private ReaderFactory $readers,
        private RuleSetFactory $ruleSets,
        private StockAnnouncementFlusher $stockAnnouncements,
    ) {
    }

    public const LOCK_KEY = 'csv-importer-catalog';

    public const UNEXPECTED_ERROR = 'The import stopped on an unexpected error';

    private const LOCK_TTL_SECONDS = 21600;

    public function run(CsvImporterJob $job, ?\Closure $onRow = null, ?string $imagesDirectory = null, bool $imagesOnly = false): void
    {
        try {
            $this->execute($job, $onRow, $imagesDirectory, $imagesOnly);
        } catch (\Throwable $failure) {
            $job->reload();

            if (JobStatus::Running->value === $job->getStatus()) {
                $this->jobs->markFailed($job, new ReportMessage(self::UNEXPECTED_ERROR));
            }

            throw $failure;
        }
    }

    private function execute(CsvImporterJob $job, ?\Closure $onRow, ?string $imagesDirectory, bool $imagesOnly): void
    {
        if (!$this->jobs->claim($job)) {
            return;
        }

        $mode = ImportMode::tryFrom($job->getMode());

        if (null === $mode) {
            $this->jobs->markFailed($job, new ReportMessage('The import mode is unknown'));

            return;
        }

        $profile = null === $job->getProfileId() ? null : $this->profiles->find($job->getProfileId());

        if (null === $profile) {
            $this->jobs->markFailed($job, new ReportMessage('The import profile does not exist anymore'));

            return;
        }

        $issues = $this->validator->validate($profile->mapping, $mode);

        if ([] !== $issues) {
            $this->refuse($job, $issues, 'The columns of the file cannot be imported as mapped');

            return;
        }

        try {
            $rules = $this->ruleSets->fromArray($profile->mapping->rules);
        } catch (RuleDefinitionException $refused) {
            $this->refuse($job, [new ReportMessage(RuleValidator::REFUSED, ['%reason' => $refused->getMessage()])], 'The columns of the file cannot be imported as mapped');

            return;
        }

        $decimalSeparator = $this->readers->decimalSeparatorOf($job->getSourcePath(), $profile->decimalSeparator);

        try {
            $reader = $this->readers->open($job->getSourcePath(), $profile->delimiter, $profile->encoding, $profile->mapping->sheet, $decimalSeparator);
        } catch (UnreadableFileException $unreadable) {
            $this->jobs->markFailed($job, new ReportMessage($unreadable->getMessage(), $unreadable->parameters));

            return;
        }

        $missing = array_values(array_diff($profile->mapping->headers(), $reader->headers(), $rules->producedColumns()));

        if ([] !== $missing) {
            $this->refuse($job, array_map(static fn (string $column): ReportMessage => new ReportMessage('The column "%column" of the profile is not in the file', ['%column' => $column]), $missing), 'The file does not match the profile');

            return;
        }

        $dryRun = 1 === $job->getDryRun();
        $lock = $dryRun ? null : $this->locks->createLock(self::LOCK_KEY, self::LOCK_TTL_SECONDS);

        if (null !== $lock && !$lock->acquire()) {
            $this->jobs->markFailed($job, new ReportMessage('Another catalog import is running: start this one again when it is over'));

            return;
        }

        $poolingWasEnabled = Propel::isInstancePoolingEnabled();
        Propel::disableInstancePooling();

        try {
            $options = new ImportOptions($mode, $dryRun, Lang::getDefaultLanguage()->getLocale(), Currency::getDefaultCurrency()->getId(), $decimalSeparator, true, (int) $job->getId(), (int) $profile->id, null === $profile->decimalSeparator && null !== $decimalSeparator);
            $this->jobs->markRunning($job, $this->count($reader));

            if (!$imagesOnly && !$this->process($job, $reader, $profile->mapping, $options, $rules, $onRow)) {
                return;
            }

            if (!$this->images->run($job, $reader, $profile->mapping, $dryRun, $options->locale, $imagesDirectory, !$imagesOnly, $this->preparation($rules, $options, $profile->mapping->headerFor(CatalogField::Reference)))) {
                return;
            }

            $this->jobs->markDone($job);
        } catch (UnreadableFileException $unreadable) {
            $this->jobs->markFailed($job, new ReportMessage($unreadable->getMessage(), $unreadable->parameters));
        } catch (\Throwable $failure) {
            Tlog::getInstance()->error(\sprintf('Catalog import %d stopped: %s: %s', $job->getId(), $failure::class, $failure->getMessage()));
            $this->jobs->markFailed($job, new ReportMessage(self::UNEXPECTED_ERROR));

            throw $failure;
        } finally {
            $poolingWasEnabled && Propel::enableInstancePooling();
            $lock?->release();
        }
    }

    private function refuse(CsvImporterJob $job, array $issues, string $summary): void
    {
        foreach ($issues as $issue) {
            $this->jobs->addLine($job, 0, RowOutcome::Failed->value, null, $issue);
        }

        $this->jobs->markFailed($job, new ReportMessage($summary));
    }

    private function process(CsvImporterJob $job, TabularReader $reader, ImportMapping $mapping, ImportOptions $options, RuleSet $rules, ?\Closure $onRow): bool
    {
        $lookup = $this->lookups->create($options);
        $referenceHeader = $mapping->headerFor(CatalogField::Reference);
        $counts = [];
        $seen = [];
        $kept = [];
        $processed = 0;
        $previewable = $options->dryRun && !$rules->isEmpty();
        $previewed = 0;

        foreach ($reader->rows() as $row) {
            $source = $row;
            $row = $this->prepared($row, $rules, $options, $referenceHeader);

            if ($row instanceof RowResult) {
                $result = $row;
            } else {
                // A line is a sale element: its reference is the one a file may not repeat.
                $reference = null === $referenceHeader ? '' : ($row->cells[$referenceHeader] ?? '');
                $key = mb_strtolower($reference);

                if (null === $row->problem && '' !== $reference && isset($seen[$key])) {
                    $result = new RowResult($row->lineNumber, RowOutcome::Skipped, $reference, new ReportMessage('The reference was already processed at line %line', ['%line' => $seen[$key]]));
                } else {
                    $result = $this->processor->process($row, $mapping, $options, $lookup);

                    if ('' !== $reference && RowOutcome::Failed !== $result->outcome) {
                        $seen[$key] = $row->lineNumber;
                    }
                }
            }

            ++$processed;
            $counts[$result->outcome->value] = ($counts[$result->outcome->value] ?? 0) + 1;
            $this->report($job, $result);

            if ($previewable && $previewed < self::PREVIEW_LINES && $row instanceof SourceRow) {
                ++$previewed;
                $this->preview($job, $mapping, $source, $row, $result);
            }

            foreach ($result->kept as $reason => $count) {
                $kept[$reason] = ($kept[$reason] ?? 0) + $count;
            }

            null === $onRow || $onRow($result);

            if (0 === $processed % self::PROGRESS_STEP) {
                $options->dryRun || $this->stockAnnouncements->flush();
                $this->jobs->saveProgress($job, $processed, $counts);

                if (!$this->jobs->touch($job)) {
                    return false;
                }
            }
        }

        $options->dryRun || $this->stockAnnouncements->flush();
        $this->jobs->saveProgress($job, $processed, $counts);

        foreach ($kept as $reason => $count) {
            $this->jobs->addLine($job, 0, 'warning', null, new ReportMessage('%count fields were kept: %reason', ['%count' => (string) $count, '%reason' => (string) $reason]));
        }

        return true;
    }

    /**
     * What the import writes where a rule changed the value of the file: only for the first lines of a simulation,
     * and only from the two rows already read, so a large file costs nothing more.
     */
    private function preview(CsvImporterJob $job, ImportMapping $mapping, SourceRow $source, SourceRow $prepared, RowResult $result): void
    {
        foreach ($mapping->headers() as $header) {
            $target = $mapping->targetOf($header);
            $from = trim($source->cells[$header] ?? '');
            $to = trim($prepared->cells[$header] ?? '');

            if (null === $target || CatalogField::Image === $target->field || $from === $to) {
                continue;
            }

            $named = null !== $target->name && '' !== $target->name;
            $this->jobs->addLine($job, $result->lineNumber, 'info', $result->reference, new ReportMessage($named ? 'Preview, %target "%name": %from → %to' : 'Preview, %target: %from → %to', [
                '%target' => $target->field->value,
                ...($named ? ['%name' => mb_substr((string) $target->name, 0, self::PREVIEW_LENGTH)] : []),
                '%from' => '' === $from ? '-' : mb_substr($from, 0, self::PREVIEW_LENGTH),
                '%to' => '' === $to ? '-' : mb_substr($to, 0, self::PREVIEW_LENGTH),
            ]));
        }
    }

    /**
     * The row as the import reads it, before anything looks at its cells: the rules of the profile
     * transform them here. A row a rule filters out or cannot compute is answered right away.
     */
    private function prepared(SourceRow $row, RuleSet $rules, ImportOptions $options, ?string $referenceHeader): SourceRow|RowResult
    {
        if (null !== $row->problem) {
            return $row;
        }

        $outcome = $rules->apply($row->cells, $options->decimalSeparator);

        if (null === $outcome->cells && $options->guessWhenSeparatorRefuses) {
            $guessed = $rules->apply($row->cells, null);
            $outcome = null === $guessed->cells ? $outcome : $guessed;
        }

        if (null !== $outcome->cells) {
            return new SourceRow($row->lineNumber, $outcome->cells);
        }

        $reference = null === $referenceHeader ? null : trim($row->cells[$referenceHeader] ?? '');

        return new RowResult($row->lineNumber, null === $outcome->skipReason ? RowOutcome::Failed : RowOutcome::Skipped, '' === $reference ? null : $reference, $outcome->skipReason ?? $outcome->failure);
    }

    /**
     * The same transformation for the passes that read the file again: a row left out answers null.
     */
    private function preparation(RuleSet $rules, ImportOptions $options, ?string $referenceHeader): \Closure
    {
        return fn (SourceRow $row): ?SourceRow => ($prepared = $this->prepared($row, $rules, $options, $referenceHeader)) instanceof SourceRow ? $prepared : null;
    }

    private function report(CsvImporterJob $job, RowResult $result): void
    {
        $this->jobs->addLine($job, $result->lineNumber, $result->outcome->value, $result->reference, $result->message);

        foreach ($result->warnings as $warning) {
            $this->jobs->addLine($job, $result->lineNumber, 'warning', $result->reference, $warning);
        }

        foreach ($result->notes as $note) {
            $this->jobs->addLine($job, $result->lineNumber, 'info', $result->reference, $note);
        }

        foreach ($result->creations as $creation) {
            $this->jobs->addLine($job, $result->lineNumber, 'creation', $result->reference, new ReportMessage('The %kind "%name" is created', ['%kind' => $creation->kind, '%name' => $creation->name]));
        }
    }

    private function count(TabularReader $reader): int
    {
        $count = 0;

        foreach ($reader->rows() as $unused) {
            ++$count;
        }

        return $count;
    }
}
