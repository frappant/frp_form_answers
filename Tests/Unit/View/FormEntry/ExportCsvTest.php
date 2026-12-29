<?php

declare(strict_types=1);

namespace Frappant\FrpFormAnswers\Tests\Unit\View\FormEntry;

use Frappant\FrpFormAnswers\Domain\Model\FormEntryDemand;
use Frappant\FrpFormAnswers\View\FormEntry\ExportCsv;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * A visitor decides what an answer looks like. A spreadsheet must show it as
 * text and never calculate it.
 */
final class ExportCsvTest extends UnitTestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function formulas(): array
    {
        return [
            'equals sign' => ['=1+1'],
            'plus' => ['+1+1'],
            'minus' => ['-1+1'],
            'at sign' => ['@SUM(1,2)'],
            'full-width equals sign' => ['＝1+1'],
            'after a tab' => ["\t=1+1"],
            'after a carriage return' => ["\r=1+1"],
            'after a line feed' => ["\n=1+1"],
            'after a space' => [' =1+1'],
            'in quotes' => ['"=1+1"'],
            'in apostrophes' => ["'=1+1'"],
            'between commas' => ['x,=1+1,y'],
            'between semicolons' => ['x;=1+1;y'],
            'between tabs' => ["x\t=1+1\ty"],
            'on a line of its own' => ["x\n=1+1\ny"],
            'on a line of its own, Windows' => ["x\r\n=1+1\r\ny"],
            'after a comma and a space' => ['x, =1+1, y'],
            'after a comma, in quotes' => ['x,"=1+1&",y'],
            'after a comma, in apostrophes' => ["x,'=1+1',y"],
            'after several separators' => ['x,;,=1+1'],
            'several' => ["x,+1+1;-1+1\t@SUM(1,2)\n=1+1"],
        ];
    }

    /**
     * Every combination the export form offers, read with every separator it
     * offers. A spreadsheet takes quotes as the text separator, unless it is
     * told to take the one of the export.
     */
    #[Test]
    #[DataProvider('formulas')]
    public function noReaderFindsAFormula(string $value): void
    {
        foreach (['komma', 'semikolon', 'tab'] as $delimiter) {
            foreach (['double' => ['"'], 'single' => ['"', "'"]] as $enclosure => $readEnclosures) {
                $content = $this->export([['uid', $value], [$value, 'end']], $delimiter, $enclosure);
                foreach ([',', ';', "\t"] as $readDelimiter) {
                    foreach ($readEnclosures as $readEnclosure) {
                        foreach ($this->read($content, $readDelimiter, $readEnclosure) as $cell) {
                            self::assertDoesNotMatchRegularExpression(
                                '/^\s*([=+\-@]|＝)/',
                                $cell,
                                json_encode([$delimiter, $enclosure, $readDelimiter, $readEnclosure, $content], JSON_THROW_ON_ERROR),
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function neutralizedValues(): array
    {
        return [
            'at the start' => ['=1+1', "'=1+1"],
            'phone number' => ['+41 31 000 00 00', "'+41 31 000 00 00"],
            'behind a separator' => ['x,=1+1,y', "x,'=1+1,y"],
            'on a line of its own' => ["x\n=1+1\ny", "x\n'=1+1\ny"],
        ];
    }

    #[Test]
    #[DataProvider('neutralizedValues')]
    public function apostropheIsPutRightInFrontOfTheFormula(string $value, string $expected): void
    {
        self::assertSame(['uid', $expected], $this->read($this->export([['uid', $value]], 'semikolon', 'double'), ';', '"'));
    }

    /**
     * An apostrophe that is the text separator too has to be doubled in the
     * file. A single one would be gone when the file is split elsewhere.
     */
    #[Test]
    public function apostropheAsTextSeparatorTakesTwo(): void
    {
        self::assertSame(["x,''=1+1,y"], $this->read($this->export([['x,=1+1,y']], 'semikolon', 'single'), ';', "'"));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function harmlessValues(): array
    {
        return [
            'signs inside the text' => ['1 + 1 = 2, a-b; name@example.com'],
            'quotes and apostrophes' => ['She said "yes", it\'s fine'],
            'several lines' => ["First line\nSecond line\n\tThird line"],
            'umlauts' => ['Zürich, Genève'],
            'only separators' => [',;,'],
            'empty' => [''],
        ];
    }

    #[Test]
    #[DataProvider('harmlessValues')]
    public function harmlessValueStaysAsItIs(string $value): void
    {
        foreach (['double' => '"', 'single' => "'"] as $enclosure => $readEnclosure) {
            $rows = [['uid', $value, 'end']];
            self::assertSame($rows[0], $this->read($this->export($rows, 'semikolon', $enclosure), ';', $readEnclosure));
        }
    }

    /**
     * The value comes from a visitor, so its size must not decide how long an
     * export takes.
     */
    #[Test]
    public function longRunOfLineBreaksIsExportedAsItIs(): void
    {
        $value = 'x' . str_repeat("\n", 500000) . 'y';

        self::assertSame("uid;\"$value\"\n", $this->export([['uid', $value]], 'semikolon', 'double'));
    }

    /**
     * @param list<list<string>> $rows
     */
    private function export(array $rows, string $delimiter, string $enclosure): string
    {
        $demand = new FormEntryDemand();
        $demand->setDelimiter($delimiter);
        $demand->setEnclosure($enclosure);

        return (new ExportCsv())->assign('rows', $rows)->assign('formEntryDemand', $demand)->render();
    }

    /**
     * The cells a spreadsheet makes of the file.
     *
     * @return list<string>
     */
    private function read(string $content, string $delimiter, string $enclosure): array
    {
        $reader = new Csv();
        $reader->setDelimiter($delimiter)->setEnclosure($enclosure);
        $cells = [];
        foreach ($reader->loadSpreadsheetFromString($content)->getActiveSheet()->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $cells[] = (string)$cell->getValue();
            }
        }

        return $cells;
    }
}
