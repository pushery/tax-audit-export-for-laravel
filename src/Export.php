<?php

declare(strict_types=1);

namespace Pushery\TaxAuditExport;

use Closure;
use Pushery\TaxAuditExport\Exceptions\UnwritableExport;
use Throwable;

/**
 * An export for a tax audit, written into a directory of its own: a CSV file for each table, the
 * `index.xml` that describes them and the document type definition it declares.
 *
 * The description is built before the first file is written, so a definition it refuses leaves
 * everything as it was. The directory must not exist yet or be empty. One that is there has to be
 * readable and cannot be the working directory of the process. The export is built beside it, in
 * `<directory>.partial`, and moved onto it once the `index.xml` is written, so whoever reads the directory
 * sees a whole export or none. A lock on `<directory>.lock` keeps a second export into the same directory
 * out while one runs, so the file system has to give locks on files, for a new directory as for one that
 * is there.
 *
 * The files hold names and turnover, so only the user who runs the export may read them: a file is created
 * with the mode `0600` and a directory with `0700`, and an empty directory that stood in the place of the
 * export hands its mode on to it.
 *
 * The rows of a table are written one record at a time, so a table larger than the memory of the process
 * can be exported from a source that loads it in chunks and yields arrays, such as a query's `lazyById()`
 * with each row mapped to the columns of the table. A query's `cursor()` is none: it yields objects, and
 * the database driver buffers its whole result.
 *
 * An export that stops, at a value its column cannot hold, at a write that fails or at an exception of its
 * rows, removes what it built and the directories it created before the exception goes on. Only a process
 * that ends without cleaning up, killed or stopped by a fatal error, leaves `<directory>.partial` and
 * `<directory>.lock` behind, and the next export into the same directory by the same user clears them. Both
 * names beside the directory belong to the export.
 */
final class Export
{
    /** @var list<array{Table, iterable<array<string, int|float|string|null>>}> */
    private array $tables = [];

    public function __construct(
        private readonly DataSupplier $supplier,
        private readonly string $media = 'Datenüberlassung',
    ) {}

    /**
     * @param  iterable<array<string, int|float|string|null>>  $rows
     */
    public function add(Table $table, iterable $rows): self
    {
        $this->tables[] = [$table, $rows];

        return $this;
    }

    /**
     * Writes the export into the directory, which is created where it does not exist and has to be empty
     * where it does. A link to an empty directory is followed, and the export replaces the directory the
     * link leads to. What stands in the way, such as a directory that holds files or another export being
     * written into it, is named by an `UnwritableExport`, and an export that stops leaves nothing of itself.
     *
     * @return list<string> the paths written, under the directory as it was given, the `index.xml` last
     */
    public function writeTo(string $directory): array
    {
        $directory = rtrim($directory, '/');
        $index = Index::describe($this->supplier, array_map(static fn (array $entry): Table => $entry[0], $this->tables), $this->media);

        // A directory that is there is named by its real path, so the export is built beside the directory
        // itself, not beside a link that leads to it. A stream wrapper has no real path and keeps its name.
        $target = is_dir($directory) ? (realpath($directory) ?: $directory) : $directory;
        $this->refuseOccupied($target);

        $parents = $this->createParents($target);

        try {
            $this->whileLocked($target, function () use ($target, $index): void {
                $this->build($target, $index);
            });
        } catch (Throwable $stopped) {
            $this->removeDirectories($parents);

            throw $stopped;
        }

        $files = [...array_map(static fn (array $entry): string => $entry[0]->file, $this->tables), Dtd::FILE, Index::FILE];

        return array_map(static fn (string $file): string => $directory.'/'.$file, $files);
    }

    /**
     * Refuses a directory that is not the export's own, one that holds files or cannot be listed, the
     * working directory of the process and a path that is no directory.
     */
    private function refuseOccupied(string $target): void
    {
        if (is_file($target.'/'.Index::FILE)) {
            throw UnwritableExport::because($target, 'it holds an index.xml already, and an export is written into a directory of its own');
        }

        if (is_dir($target)) {
            $real = realpath($target);

            // The export takes the place of the directory, so a process that stands in it would be left
            // in a removed one, where no relative path leads to the export.
            if ($real !== false && $real === realpath('.')) {
                throw UnwritableExport::because($target, 'it is the working directory of the process, and the finished export takes the place of its directory');
            }

            $entries = @scandir($target);

            if ($entries === false) {
                throw UnwritableExport::because($target, 'it cannot be read, so nothing says that it is empty');
            }

            if (array_diff($entries, ['.', '..']) !== []) {
                throw UnwritableExport::because($target, 'it holds files already, and an export is written into a directory of its own');
            }
        } elseif (file_exists($target) || is_link($target)) {
            throw UnwritableExport::because($target, 'it is no directory');
        }
    }

    /**
     * Creates the directories above the export that are missing and returns them, the deepest first.
     *
     * @return list<string>
     */
    private function createParents(string $target): array
    {
        $parent = dirname($target);
        $missing = $this->missingDirectories($parent);

        if (! is_dir($parent) && ! @mkdir($parent, 0o700, true) && ! is_dir($parent)) {
            $this->removeDirectories($missing);

            throw UnwritableExport::because($target, 'the directory cannot be created');
        }

        return $missing;
    }

    /**
     * Runs the work while the lock of the directory is held. The lock is a file of its own beside the
     * directory, so it can be taken before the directory is there, and it is removed once the work ends. A
     * process that ends gives its lock up by itself. On a file system that gives no lock the work does not
     * run, and a lock file this call created is removed again.
     *
     * @param  Closure(): void  $work
     */
    private function whileLocked(string $target, Closure $work): void
    {
        $path = $target.'.lock';
        $created = ! file_exists($path);
        // A link here is not followed, so the export changes nothing that it did not create.
        $handle = is_link($path) ? false : @fopen($path, 'cb');

        if ($handle === false) {
            throw UnwritableExport::because($path, 'the file cannot be created');
        }

        $locked = flock($handle, LOCK_EX | LOCK_NB, $wouldBlock);

        // A lock that another export holds would block. One that fails without saying so is one the file
        // system does not give.
        if (! $locked && $wouldBlock !== 1) {
            fclose($handle);

            if ($created) {
                @unlink($path);
            }

            throw UnwritableExport::because($target, 'the file system gives no lock on a file, so the export cannot keep a second one out');
        }

        clearstatcache();
        $open = fstat($handle);
        $named = @stat($path);

        // An export removes its lock file before it gives the lock up. A lock on a removed file keeps
        // nobody out, so the file that was locked has to be the one still at the path.
        if (! $locked || $open === false || $named === false || [$open['dev'], $open['ino']] !== [$named['dev'], $named['ino']]) {
            fclose($handle);

            throw UnwritableExport::because($target, 'another export is being written into it');
        }

        @chmod($path, 0o600);

        try {
            $work();
        } finally {
            @unlink($path);
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Builds the export in `<directory>.partial` and moves it onto the directory. Whatever stops it takes
     * what it built with it.
     */
    private function build(string $target, string $index): void
    {
        // Looked at again under the lock, since another export may have finished in the meantime.
        $this->refuseOccupied($target);

        $partial = $target.'.partial';

        // No export builds there while the lock is held, so what stands there was left by one that ended
        // without a chance to clean up.
        if ((file_exists($partial) || is_link($partial)) && ! $this->removePartial($partial)) {
            throw UnwritableExport::because($partial, 'the directory cannot be removed');
        }

        if (! @mkdir($partial, 0o700)) {
            throw UnwritableExport::because($partial, 'the directory cannot be created');
        }

        // The umask applies to the mode of mkdir(), so the mode is set once more.
        @chmod($partial, 0o700);

        try {
            foreach ($this->tables as [$table, $rows]) {
                $this->writeFile($partial.'/'.$table->file, $this->lines($table, $rows));
            }

            $this->writeFile($partial.'/'.Dtd::FILE, [Dtd::contents()]);
            $this->writeFile($partial.'/'.Index::FILE, [$index]);
            $this->moveTo($partial, $target);
        } catch (Throwable $stopped) {
            $this->removePartial($partial);

            throw $stopped;
        }
    }

    /**
     * Creates a file of the export, readable by its owner alone, and writes it. A write that stores fewer
     * bytes than it was given, as on a full disk or an exhausted quota, stops the export, and so does a
     * flush the file system refuses, which is where a stream that buffers its writes reports a failed one.
     *
     * @param  iterable<string>  $lines
     */
    private function writeFile(string $path, iterable $lines): void
    {
        $handle = @fopen($path, 'xb');

        if ($handle === false) {
            throw UnwritableExport::because($path, 'the file cannot be created');
        }

        // Set before the first byte is written. A file system without permissions refuses it, which does
        // not stop the export.
        @chmod($path, 0o600);

        try {
            foreach ($lines as $line) {
                if (@fwrite($handle, $line) !== strlen($line)) {
                    throw UnwritableExport::because($path, 'the file cannot be written');
                }
            }

            if (! @fflush($handle)) {
                throw UnwritableExport::because($path, 'the file cannot be written');
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * The lines of a table's file: its header, then a record for each row. `fwrite()` returns `false`
     * for a failed write and the count it stored for a short one, and neither is the length of the line
     * it was given, which is how the caller tells a stopped write.
     *
     * @param  iterable<array<string, int|float|string|null>>  $rows
     * @return iterable<int, string>
     */
    private function lines(Table $table, iterable $rows): iterable
    {
        yield Csv::header($table);

        foreach ($rows as $row) {
            yield Csv::record($table, $row);
        }
    }

    /**
     * Moves the finished export onto its directory. An empty directory there hands its mode on to the
     * export and makes way for it, and stands there again with that mode where the export cannot be moved.
     */
    private function moveTo(string $partial, string $target): void
    {
        clearstatcache();
        $mode = is_dir($target) ? (int) fileperms($target) & 0o7777 : null;

        if ($mode !== null) {
            @chmod($partial, $mode);

            if (! @rmdir($target)) {
                throw UnwritableExport::because($target, 'the finished export cannot be moved there');
            }
        }

        if (! @rename($partial, $target)) {
            if ($mode !== null) {
                @mkdir($target, $mode);
                @chmod($target, $mode);
            }

            throw UnwritableExport::because($target, 'the finished export cannot be moved there');
        }
    }

    /**
     * Removes the directory an export builds in, with its files, and says whether it is gone. Nothing is
     * removed through a link, and a directory inside it is none of an export's, so both stay as they are.
     */
    private function removePartial(string $partial): bool
    {
        if (is_link($partial) || ! is_dir($partial)) {
            return false;
        }

        $entries = array_map(
            static fn (string $entry): string => $partial.'/'.$entry,
            array_values(array_diff(@scandir($partial) ?: [], ['.', '..'])),
        );

        if (array_any($entries, static fn (string $entry): bool => is_dir($entry) && ! is_link($entry))) {
            return false;
        }

        // A mode handed on from the directory it was to replace may keep its owner from writing into it.
        @chmod($partial, 0o700);

        foreach ($entries as $entry) {
            @unlink($entry);
        }

        return @rmdir($partial);
    }

    /**
     * The directories that creating this one makes, the deepest first: the directory itself and each
     * parent up to the first that exists.
     *
     * @return list<string>
     */
    private function missingDirectories(string $directory): array
    {
        $missing = [];

        for ($path = $directory; $path !== dirname($path) && ! file_exists($path); $path = dirname($path)) {
            $missing[] = $path;
        }

        return $missing;
    }

    /**
     * Removes directories an export created, the deepest first. One that holds something else by now is
     * not empty, so it stays, with what it holds.
     *
     * @param  list<string>  $directories
     */
    private function removeDirectories(array $directories): void
    {
        foreach ($directories as $directory) {
            @rmdir($directory);
        }
    }
}
