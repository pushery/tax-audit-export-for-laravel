<?php

declare(strict_types=1);

namespace Pushery\TaxAuditExport;

/**
 * The format every file of an export is written in, and the one its `index.xml` states: UTF-8, a comma
 * between the fields, a double quote around a text, a carriage return and a line feed after every record,
 * a point before the decimals, and a header line an import skips.
 *
 * The standard wants the decimal and the grouping symbol both or neither, and neither would mean its
 * defaults, a comma before the decimals. So both are stated, and a number is written without grouping.
 *
 * A carriage return and a line feed is the record delimiter the document type definition names as its
 * default, and the one the references of the DSFinV-K state for every table. With it, a carriage return or
 * a line feed alone in a text ends no record, even for an import that does not read a text encapsulator
 * across the end of a line.
 *
 * @internal
 */
final class CsvFormat
{
    public const string DELIMITER = ',';

    public const string ENCLOSURE = '"';

    public const string LINE_END = "\r\n";

    public const string DECIMAL_SYMBOL = '.';

    public const string DIGIT_GROUPING_SYMBOL = ',';

    /** The first record that holds data: the line after the header. */
    public const int FIRST_RECORD = 2;
}
