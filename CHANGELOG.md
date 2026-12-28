# Changelog

All notable changes to `pushery/tax-audit-export-for-laravel` are documented here. The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/), and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

A release carries only the sections that have an entry, in this order: `### ⚠️ Breaking`, `### ✨ Added`, `### 🔧 Changed`, `### ⚡ Performance`, `### 🐛 Fixed`, `### 🔒 Security`, `### 🧹 Deprecated`, `### 🗑️ Removed` and `### 📚 Documentation`.

## [0.5.1] - 2026-12-28

### 🔒 Security

- **The reader follows no symbolic link out of the directory of an export.** An `index.xml` and the file of a table are read only as regular files, and a link is refused with an `UnreadableExport`. An application that links its own files into the directory of an export copies them there instead, or links the directory.

## [0.5.0] - 2026-12-18

### ✨ Added

- **`Csv`, `Index` and `Dtd` are public again.** 0.4.0 marked them internal, and an application that writes the files of an export in a shape `Export` does not take calls them: records appended to several open files in one pass over its data, or the `index.xml` and the document type definition handed on as strings. They are now kept as API like `Export`, which writes its files with the same three classes, and the page on the format of the files shows them.

## [0.4.0] - 2026-12-15

### 🔧 Changed

- **The classes that write the CSV files, the `index.xml` and the document type definition are marked internal.** No page names them and no public signature hands one out, so they are free to change; `Export`, `Table`, `Column` and `ColumnType` stay the public surface.

### 🗑️ Removed

- **The package ships no translation catalog and no `tax-audit-export-lang` tag**, and `LanguageFallbackLoader` no longer wraps the application's translation loader. The package writes no text to translate: its exception messages are English, and the seven catalogs were empty. A copy published under `lang/vendor/tax-audit-export` is read by nothing and can be deleted.

### 📚 Documentation

- **The configuration page names the last fallback of the supplier name**, `Laravel` where `APP_NAME` is empty as well, and `tax-audit-export.reader.encodings`, which reads no environment variable. The reader page names the same setting, the arguments of `Reader::open()` and `$reader->supplier`.
- **The start page names the `json` extension the package requires**, says once what it needs, and says what an `InvalidDefinition` names: the export as a whole, a table or a field. It names what `writeTo()` returns and how an export names its data medium.
- **The page on columns and types says which files an export that stops leaves behind**: none it created, a document type definition it wrote over, and a table's file that was there already refuses the export.
- **The testing page names `IndexValidator::isValid()`.**

## [0.3.1] - 2026-12-05

### 📚 Documentation

- **The documentation has a page for each topic.** The start page keeps what the package does, what it needs, how it is installed and how an export is written, and links five pages: columns and types, the format of the files with the document type definition, reading an export, testing, and the configuration.

## [0.3.0] - 2026-11-28

### ⚠️ Breaking

- **Every record ends with a carriage return and a line feed, and a carriage return or a line feed alone stays in a text.** A file ended its records with a line feed, and the `index.xml` declared it, while the document type definition names a carriage return and a line feed as its default and the references of the DSFinV-K state them for every table. Files and `index.xml` now follow the definition. A text with a carriage return or a line feed alone is written as given, so the order data of a till, which separates its positions with a carriage return, can go into an export unchanged. Only a carriage return followed by a line feed in a text is refused with an `InvalidDefinition` that names the column, because an import reads that pair as the end of a record.

### 🔧 Changed

- **`Reader` splits records at the record delimiter the description states.** It split every file at a line feed, so a line feed in a text cut its record in two. It now splits at a carriage return and a line feed where the `index.xml` states them, or where it names no record delimiter, and at a line feed where it states one, as an export written by an earlier version does.

## [0.2.0] - 2026-11-26

### ⚠️ Breaking

- **A text with a line break is refused instead of written with a space in its place.** `Csv` turned a line feed or a carriage return in a text into a space, which changed the value without a word. It now refuses the text with an `InvalidDefinition` that names the column and leaves the value out, because the `index.xml` declares a line feed as the end of a record. The application decides what such a text becomes before it hands the row over.

### 🔧 Changed

- **A data supplier may have an empty name.** `DataSupplier` refused an empty name, which the document type definition allows. It now takes it and the `index.xml` holds an empty `Name`, so an export does not fail for a business that has not entered its name yet. The reader reads such a description back with an empty name and still refuses one without the element.

### 📚 Documentation

- **The requirements name the versions the package is tested on.** PHP 8.4.27, 8.5.x and 8.6.x, PostgreSQL 18.7 and MySQL 8.4.13, in the README and on the start page of the documentation.

## [0.1.0] - 2026-11-20

### ✨ Added

- **An export for a tax audit after the description standard of the GoBD.** `Export` writes a CSV file for each table, the `index.xml` that describes them and the document type definition `gdpdu-01-09-2004.dtd` into a directory of its own. The definition ships byte for byte as the BZSt publishes it in the package of the DSFinV-K 2.4. Each record is written as it arrives, so a table may come from a source that loads it in chunks and yields arrays, such as a query's `lazyById()` with each row mapped to the columns of the table. A query's `cursor()` is none, since it yields objects and the database driver buffers its whole result. A directory that holds an export already, a directory or a file the export cannot create or write, and a file a full disk or an exhausted quota stops partway are refused with an `UnwritableExport`, an exception of its own beside the reader's `UnreadableExport`. An export that stops partway, at a refused value, a failed write or an exception of its rows, removes the files and directories it created, so the next attempt can write into the same directory.
- **Tables and columns as values.** `Table` names its file, its columns in the order of the header line, the first as its key unless the table is built with `keyed: false`, as the tables of the DSFinV-K are, and the tables whose keys it carries. `Column::text()` takes a greatest length, `Column::numeric()` the number of decimals. A definition the description cannot carry, such as a column twice, a reference to a table that is not exported or has no key, or a table written to `index.xml` or to the file of the definition, is refused before the first file is written. File names are compared without the case of their letters. A file name holds ASCII letters, digits, points, hyphens and underscores and begins with a letter or a digit, so one with a path, an umlaut or a line break is refused. A column name that is a whole number, such as `2024`, is refused, since PHP keeps it as an integer when it keys a row.
- **Every value held to its column.** A number has no more decimals than the accuracy of its column, and a column without one holds whole numbers. A number given as a string with a line break, at its end as well, is refused, since a line feed in the file ends the record. A text is no longer than the greatest length of its column, counted in characters. A value its column cannot hold is refused with an `InvalidDefinition` that names the column. A text keeps its first character, so the files are read through an import that follows the `index.xml` and never opened directly in a spreadsheet, which takes a text that begins with `=`, `+`, `-` or `@` for a formula.
- **A reader that goes through the `index.xml` alone.** `Reader` takes the tables, their columns and types, and the delimiters, the first record and the encoding of each file from the description, holds the `index.xml` it parses and the longest record it takes, counted without its line end, to a limit each, and reads a table written in `UTF8` or in `ANSI`, refusing any other encoding even where the configured list names it. A table is read by its name, so a description that names two tables alike is refused when the reader opens it. An `index.xml` the reader cannot read, such as an empty one or one that names a column delimiter of two bytes, a record delimiter other than a line feed or a carriage return and a line feed, or a table the export would refuse to write, is refused with an `UnreadableExport`.
- **A validator for test suites.** `Testing\IndexValidator` checks an `index.xml` against the definition and returns a message for every place it departs from it.
- **Settings for the data supplier and the reader.** `ExportSettings` reads the supplier and the limits of the reader from `config/tax-audit-export.php` and starts an export or a reader with them. It reads them once in each request or queued job, so under Octane and in a long-running queue worker a supplier set for one request or job is the one its export names. A supplier name left empty, such as `TAX_AUDIT_EXPORT_SUPPLIER_NAME=` with nothing after it, names the application, the value of `app.name`.

[Unreleased]: https://github.com/pushery/tax-audit-export-for-laravel/compare/v0.5.1...HEAD
[0.5.1]: https://github.com/pushery/tax-audit-export-for-laravel/compare/v0.5.0...v0.5.1
[0.5.0]: https://github.com/pushery/tax-audit-export-for-laravel/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/pushery/tax-audit-export-for-laravel/compare/v0.3.1...v0.4.0
[0.3.1]: https://github.com/pushery/tax-audit-export-for-laravel/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/pushery/tax-audit-export-for-laravel/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/pushery/tax-audit-export-for-laravel/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/pushery/tax-audit-export-for-laravel/releases/tag/v0.1.0
