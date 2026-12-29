<?php

declare(strict_types=1);

namespace Pushery\TaxAuditExport;

use DOMDocument;
use DOMElement;
use DOMEntityReference;
use DOMNode;
use DOMXPath;
use Generator;
use Pushery\TaxAuditExport\Exceptions\InvalidDefinition;
use Pushery\TaxAuditExport\Exceptions\UnreadableExport;

/**
 * Reads an export the way an import does: through its `index.xml` alone. The tables, their columns and
 * types come from the description, never from the classes that wrote it, and so do the column delimiter,
 * the text encapsulator, the record delimiter, the range of records and the encoding of each file. So a
 * test that reads an export back proves what the description says of them. What the description says and
 * the reader cannot read that way, it refuses.
 *
 * Records are split at the record delimiter the description states, a carriage return and a line feed or a
 * line feed alone, and nowhere else: a carriage return or a line feed alone inside a record stays in it, as
 * it does for an import that splits a file at its record delimiter before it reads a text encapsulator.
 * Under a line feed, a carriage return before it is dropped. A description that states another record
 * delimiter is refused. A value comes back as the text the file holds, a date included, so the decimal and
 * the grouping symbol are not read. A table that skips bytes at the start of its file is refused, and so is
 * a table of fixed length, which names none of the columns the reader takes.
 *
 * The reader follows no symbolic link, since an export from someone else could point at a file outside its
 * directory. The directory itself may be a link.
 */
final readonly class Reader
{
    /** The encoding elements of the description standard, the default first: a table that names none is ANSI. */
    private const array ENCODINGS = ['ANSI', 'Macintosh', 'OEM', 'UTF16', 'UTF7', 'UTF8'];

    /** The encodings the reader decodes: `UTF8` as it stands, `ANSI` from Windows-1252. */
    private const array DECODED = ['UTF8', 'ANSI'];

    /** The record delimiters the reader splits at: a line feed alone, or a carriage return and a line feed. */
    private const array RECORD_DELIMITERS = ["\n", "\r\n"];

    /** The three bytes a file in UTF-8 may begin with, which belong to no value. */
    private const string BYTE_ORDER_MARK = "\xEF\xBB\xBF";

    /**
     * @param  array<string, array{table: Table, delimiter: non-empty-string, enclosure: non-empty-string, recordDelimiter: string, from: int, to: int|null, encoding: string}>  $tables
     * @param  positive-int  $maxRecordBytes
     */
    private function __construct(
        private string $directory,
        public DataSupplier $supplier,
        private array $tables,
        private int $maxRecordBytes,
    ) {}

    /**
     * @param  list<string>  $encodings  the encoding elements a table may declare, out of the two the
     *                                   reader decodes: `UTF8` is read as it stands, `ANSI` is converted
     *                                   from Windows-1252, and any other is refused even where it is listed
     * @param  int  $maxIndexBytes  the largest `index.xml` the reader parses; a larger one is refused
     *                              before it is read whole
     */
    public static function open(string $directory, int $maxRecordBytes = ExportSettings::MAX_RECORD_BYTES, array $encodings = ExportSettings::ENCODINGS, int $maxIndexBytes = ExportSettings::MAX_INDEX_BYTES): self
    {
        $directory = rtrim($directory, '/');
        $path = $directory.'/'.Index::FILE;
        // One byte past the limit is read to tell a larger file from one that ends at it, so the limit
        // stays below the largest integer.
        $maxIndexBytes = min(max(1, $maxIndexBytes), PHP_INT_MAX - 1);
        self::refuseLink($path);
        $xml = is_file($path) ? @file_get_contents($path, false, null, 0, $maxIndexBytes + 1) : false;

        if ($xml === false) {
            throw UnreadableExport::because($path, 'there is no index.xml to read');
        }

        if (strlen($xml) > $maxIndexBytes) {
            throw UnreadableExport::because($path, sprintf('it is longer than %d bytes', $maxIndexBytes));
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        // An empty string is no document either, and loadXML() answers it with a ValueError, not with false.
        $loaded = $xml !== '' && $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            throw UnreadableExport::because($path, 'it is no XML document');
        }

        self::refuseEntities($document, $path);

        $xpath = new DOMXPath($document);
        // The name may be empty, as the document type definition allows, but the element has to be there.
        $supplierName = self::rawOptional($xpath, '/DataSet/DataSupplier/Name');

        // A description may leave the data supplier out altogether. One it names carries the element Name,
        // and a document other than a DataSet is no description.
        if ($supplierName === null && (self::elements($xpath, '/DataSet') === [] || self::elements($xpath, '/DataSet/DataSupplier') !== [])) {
            throw UnreadableExport::because($path, 'the element /DataSet/DataSupplier/Name is missing');
        }

        $supplier = new DataSupplier(
            trim($supplierName ?? ''),
            self::optional($xpath, '/DataSet/DataSupplier/Location'),
            self::optional($xpath, '/DataSet/DataSupplier/Comment'),
        );

        $tables = [];

        foreach (self::elements($xpath, '/DataSet/Media/Table') as $element) {
            try {
                $entry = self::table($xpath, $element, $path);
            } catch (InvalidDefinition $refused) {
                // A table and its columns are built with the rules an export is written by, so a description
                // that breaks one cannot be read the way it says.
                throw UnreadableExport::because($path, $refused->getMessage(), $refused);
            }

            // The list narrows the two encodings the reader decodes and adds none, since a text in another
            // one would come back as the bytes of the file.
            if (! in_array($entry['encoding'], self::DECODED, true)) {
                throw UnreadableExport::because($path, sprintf('the table of "%s" is written in %s, which the reader cannot decode', $entry['table']->file, $entry['encoding']));
            }

            if (! in_array($entry['encoding'], $encodings, true)) {
                throw UnreadableExport::because($path, sprintf('the table of "%s" is written in %s, which the reader does not take', $entry['table']->file, $entry['encoding']));
            }

            // A table is read by its name, so of two tables with one name only the last could be read.
            if (isset($tables[$entry['table']->name])) {
                throw UnreadableExport::because($path, sprintf('it describes two tables named "%s"', $entry['table']->name));
            }

            $tables[$entry['table']->name] = $entry;
        }

        // rows() reads up to two bytes past the record limit, so the limit stays two below the largest integer.
        return new self($directory, $supplier, $tables, min(max(1, $maxRecordBytes), PHP_INT_MAX - 2));
    }

    /**
     * The tables the description names, in its order.
     *
     * @return list<Table>
     */
    public function tables(): array
    {
        return array_values(array_map(static fn (array $entry): Table => $entry['table'], $this->tables));
    }

    /**
     * The records of a table, each keyed by the names of its columns as the description lists them, in
     * the order of the file. A value is the text the file holds; an empty field reads as an empty string,
     * and so does an empty record of a table with one column.
     *
     * @return Generator<int, array<string, string>>
     */
    public function rows(string $table): Generator
    {
        $entry = $this->tables[$table] ?? throw UnreadableExport::because($this->directory.'/'.Index::FILE, sprintf('it describes no table "%s"', $table));
        $path = $this->directory.'/'.$entry['table']->file;
        self::refuseLink($path);
        $handle = is_file($path) ? @fopen($path, 'rb') : false;

        if ($handle === false) {
            throw UnreadableExport::because($path, 'the file the description names is not there');
        }

        $names = $entry['table']->header();
        $line = 0;

        try {
            if ($entry['encoding'] === 'UTF8' && fread($handle, strlen(self::BYTE_ORDER_MARK)) !== self::BYTE_ORDER_MARK) {
                rewind($handle);
            }

            // A record is read up to the record delimiter of its table, which is not kept, and at most two
            // bytes past the limit, so a longer record is read far enough to be told from one at the limit.
            // Under a line feed alone, one of the two is for a carriage return before it, which is dropped.
            // Where fgets() with a length would hold the whole limit for every record, stream_get_line()
            // holds what it found, so a short record costs its own length under any limit.
            // Nothing behind the last record of the range is read.
            while (($entry['to'] === null || $line < $entry['to']) && ($read = stream_get_line($handle, $this->maxRecordBytes + 2, $entry['recordDelimiter'])) !== false) {
                $line++;
                $record = $entry['recordDelimiter'] === "\n" ? rtrim($read, "\r") : $read;

                if (strlen($read) > $this->maxRecordBytes + 1 || strlen($record) > $this->maxRecordBytes) {
                    throw UnreadableExport::because($path, sprintf('record %d is longer than %d bytes', $line, $this->maxRecordBytes));
                }

                // An empty record of a table with one column holds its value, which is empty. Under more
                // columns it holds none of them and is passed over.
                if ($line < $entry['from'] || ($record === '' && count($names) > 1)) {
                    continue;
                }

                if ($entry['encoding'] === 'UTF8' && ! mb_check_encoding($record, 'UTF-8')) {
                    throw UnreadableExport::because($path, sprintf('record %d is not the UTF-8 the description says it is', $line));
                }

                $fields = $this->fields($record, $entry['delimiter'], $entry['enclosure'], $path, $line);

                if (count($fields) !== count($names)) {
                    throw UnreadableExport::because($path, sprintf('record %d holds %d fields, the description names %d columns', $line, count($fields), count($names)));
                }

                yield array_combine($names, array_map(
                    static fn (string $field): string => $entry['encoding'] === 'ANSI' ? mb_convert_encoding($field, 'UTF-8', 'Windows-1252') : $field,
                    $fields,
                ));
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * The fields of a record. A field that begins with the text encapsulator is a text up to the next single
     * one, two of them standing for one, and only the column delimiter or the end of the record may follow
     * it. Any other field is the record up to the next column delimiter, as it stands.
     *
     * @param  non-empty-string  $delimiter
     * @param  non-empty-string  $enclosure
     * @return non-empty-list<string>
     */
    private function fields(string $record, string $delimiter, string $enclosure, string $path, int $line): array
    {
        // Without an encapsulator the delimiters alone split a record.
        if (! str_contains($record, $enclosure)) {
            return explode($delimiter, $record);
        }

        $fields = [];
        $length = strlen($record);
        $at = 0;

        while (true) {
            if ($at < $length && $record[$at] === $enclosure) {
                $field = '';

                // $at stands on the encapsulator that opens the text, or on the second of two that stand for one.
                do {
                    $end = strpos($record, $enclosure, $at + 1);

                    if ($end === false) {
                        throw UnreadableExport::because($path, sprintf('record %d holds a text that is not closed', $line));
                    }

                    $field .= substr($record, $at + 1, $end - $at - 1);
                    $at = $end + 1;
                    $doubled = $at < $length && $record[$at] === $enclosure;
                    $field .= $doubled ? $enclosure : '';
                } while ($doubled);
            } else {
                $field = substr($record, $at, strcspn($record, $delimiter, $at));
                $at += strlen($field);
            }

            $fields[] = $field;

            if ($at === $length) {
                return $fields;
            }

            // A field without an encapsulator ends at the delimiter, so only a quoted one can go on.
            if ($record[$at] !== $delimiter) {
                throw UnreadableExport::because($path, sprintf('record %d holds a text that goes on behind its closing quote', $line));
            }

            $at++;
        }
    }

    /** Refuses a file of the export that is a symbolic link, whether or not its target is there. */
    private static function refuseLink(string $path): void
    {
        if (is_link($path)) {
            throw UnreadableExport::because($path, 'it is a symbolic link, and the reader reads the files of the export alone');
        }
    }

    /**
     * @return array{table: Table, delimiter: non-empty-string, enclosure: non-empty-string, recordDelimiter: string, from: int, to: int|null, encoding: string}
     */
    private static function table(DOMXPath $xpath, DOMElement $element, string $path): array
    {
        $file = self::text($xpath, 'URL', $path, $element);

        if (self::elements($xpath, 'SkipNumBytes', $element) !== []) {
            throw UnreadableExport::because($path, sprintf('the table of "%s" skips bytes at its start, which the reader does not take', $file));
        }

        $keys = self::elements($xpath, 'VariableLength/VariablePrimaryKey', $element);
        $described = self::elements($xpath, 'VariableLength/VariablePrimaryKey | VariableLength/VariableColumn', $element);

        // The first column alone is the key of a table, so a second one, or one further back, would be read
        // as a plain column.
        if (count($keys) > 1) {
            throw UnreadableExport::because($path, sprintf('the key of the table of "%s" is more than one column, which the reader does not take', $file));
        }

        if ($keys !== [] && $described[0]->nodeName !== 'VariablePrimaryKey') {
            throw UnreadableExport::because($path, sprintf('the table of "%s" names a key column behind another column', $file));
        }

        $columns = [];

        foreach ($described as $column) {
            $name = self::text($xpath, 'Name', $path, $column);
            $description = self::optional($xpath, 'Description', $column);

            if (self::elements($xpath, 'Numeric', $column) !== []) {
                if (self::elements($xpath, 'Numeric/ImpliedAccuracy', $column) !== []) {
                    throw UnreadableExport::because($path, sprintf('a column of the table of "%s" writes its decimals without a decimal symbol, which the reader does not take', $file));
                }

                $accuracy = self::rawOptional($xpath, 'Numeric/Accuracy', $column);
                $accuracy = $accuracy === null ? null : self::whole($accuracy, 0, $path, sprintf('an accuracy of the table of "%s" is no whole number from 0', $file));
                $columns[] = Column::numeric($name, $description === '' ? $name : $description, $accuracy);

                continue;
            }

            // A greatest length of 0 goes on to the column, which refuses it and names itself.
            $maxLength = self::rawOptional($xpath, 'MaxLength', $column);
            $maxLength = $maxLength === null ? null : self::whole($maxLength, 0, $path, sprintf('a greatest length of the table of "%s" is no whole number from 1', $file));
            $columns[] = Column::text($name, $description === '' ? $name : $description, $maxLength);
        }

        if ($columns === []) {
            throw UnreadableExport::because($path, sprintf('the table of "%s" names no column', $file));
        }

        $references = array_map(
            static fn (DOMElement $reference): string => trim($reference->textContent),
            self::elements($xpath, 'VariableLength/ForeignKey/References', $element),
        );

        $name = self::optional($xpath, 'Name', $element);
        $description = self::optional($xpath, 'Description', $element);

        $outOfRange = sprintf('the range of the table of "%s" is no whole number from 1', $file);
        $from = self::rawOptional($xpath, 'Range/From', $element);
        $from = $from === null ? 1 : self::whole($from, 1, $path, $outOfRange);
        $to = self::rawOptional($xpath, 'Range/To', $element);
        $to = $to === null ? null : self::whole($to, 1, $path, $outOfRange);
        $length = self::rawOptional($xpath, 'Range/Length', $element);
        $length = $length === null ? null : self::whole($length, 1, $path, $outOfRange);
        // The range ends at To, or after as many records as Length says, the record at From the first.
        $to ??= $length === null ? null : $from + min($length - 1, PHP_INT_MAX - $from);

        $delimiter = self::rawOptional($xpath, 'VariableLength/ColumnDelimiter', $element) ?? ';';
        // A table that names no text encapsulator has the quotation mark of the standard.
        $enclosure = self::rawOptional($xpath, 'VariableLength/TextEncapsulator', $element);
        $enclosure = $enclosure === null ? '"' : trim($enclosure);

        $delimiter = self::symbol($delimiter, 'column delimiter', $file, $path);
        $enclosure = self::symbol($enclosure, 'text encapsulator', $file, $path);

        if ($delimiter === $enclosure) {
            throw UnreadableExport::because($path, sprintf('the column delimiter of the table of "%s" is its text encapsulator', $file));
        }

        // rows() splits records at this delimiter and nowhere else. A description that names no record
        // delimiter states the default of the standard, a carriage return and a line feed.
        $recordDelimiter = self::rawOptional($xpath, 'VariableLength/RecordDelimiter', $element) ?? "\r\n";

        if (! in_array($recordDelimiter, self::RECORD_DELIMITERS, true)) {
            throw UnreadableExport::because($path, sprintf('the record delimiter of the table of "%s" is neither a line feed nor a carriage return and a line feed', $file));
        }

        // A table without a VariablePrimaryKey names every column as a VariableColumn and has no key.
        $keyed = $keys !== [];

        return [
            'table' => new Table($file, $name === '' ? $file : $name, $description === '' ? $file : $description, $columns, $references, $keyed),
            'delimiter' => $delimiter,
            'enclosure' => $enclosure,
            'recordDelimiter' => $recordDelimiter,
            'from' => $from,
            'to' => $to,
            'encoding' => self::encoding($xpath, $element),
        ];
    }

    /**
     * A symbol that splits the records of a table, refused unless it is one byte. An empty symbol, two
     * characters, a character UTF-8 writes in two bytes, or the white space of an indented element around a
     * delimiter is therefore refused before a record is read.
     *
     * @return non-empty-string
     */
    private static function symbol(string $value, string $symbol, string $file, string $path): string
    {
        if (strlen($value) !== 1) {
            throw UnreadableExport::because($path, sprintf('the %s of the table of "%s" is %d bytes long, not one', $symbol, $file, strlen($value)));
        }

        return $value;
    }

    /**
     * A number the description states, refused with the reason unless it is a whole number, written in
     * digits, of at least the least one, that an integer holds. An element that holds nothing is no number.
     */
    private static function whole(string $text, int $least, string $path, string $reason): int
    {
        $digits = trim($text);
        $number = (int) $digits;

        // A number too large for an integer does not come back from one with the same digits. \z rather
        // than $, which also matches before a final line feed.
        if (preg_match('/^\d+\z/', $digits) !== 1 || ltrim($digits, '0') !== ltrim((string) $number, '0') || $number < $least) {
            throw UnreadableExport::because($path, $reason);
        }

        return $number;
    }

    /**
     * Refuses a description that names an entity of its own. libxml is not asked to replace entities, so each
     * stays in the tree as a reference, while the five of XML and a character given by its number are text.
     */
    private static function refuseEntities(DOMNode $node, string $path): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMEntityReference) {
                throw UnreadableExport::because($path, 'it names an entity, which a description never needs');
            }

            // libxml refuses a document nested more than a few hundred elements deep, which bounds this.
            if ($child instanceof DOMElement) {
                self::refuseEntities($child, $path);
            }
        }
    }

    /** The encoding a table declares, or ANSI, the one the standard assumes when it names none. */
    private static function encoding(DOMXPath $xpath, DOMElement $element): string
    {
        foreach (self::ENCODINGS as $encoding) {
            if (self::elements($xpath, $encoding, $element) !== []) {
                return $encoding;
            }
        }

        return self::ENCODINGS[0];
    }

    /**
     * @return list<DOMElement>
     */
    private static function elements(DOMXPath $xpath, string $query, ?DOMElement $context = null): array
    {
        $nodes = $xpath->query($query, $context);
        $elements = [];

        if ($nodes !== false) {
            foreach ($nodes as $node) {
                if ($node instanceof DOMElement) {
                    $elements[] = $node;
                }
            }
        }

        return $elements;
    }

    private static function text(DOMXPath $xpath, string $query, string $path, ?DOMElement $context = null): string
    {
        $text = self::optional($xpath, $query, $context);

        if ($text === '') {
            throw UnreadableExport::because($path, sprintf('the element %s is missing or empty', $query));
        }

        return $text;
    }

    private static function optional(DOMXPath $xpath, string $query, ?DOMElement $context = null): string
    {
        return trim(self::rawOptional($xpath, $query, $context) ?? '');
    }

    /** The text of the first element the query finds, untrimmed, because a delimiter may be a space. */
    private static function rawOptional(DOMXPath $xpath, string $query, ?DOMElement $context = null): ?string
    {
        $elements = self::elements($xpath, $query, $context);

        return $elements === [] ? null : $elements[0]->textContent;
    }
}
