<?php

declare(strict_types=1);

namespace Pushery\TaxAuditExport\Exceptions;

use RuntimeException;

/**
 * An export that cannot be written into its directory: the directory holds an export or other files
 * already, it cannot be listed, it is the working directory of the process, the path is no directory, the
 * file system gives no lock on a file, another export is being written into it, or a file or a directory
 * of the export cannot be created, written, moved or removed. Named with the path and what stood in the
 * way.
 */
final class UnwritableExport extends RuntimeException
{
    public static function because(string $path, string $reason): self
    {
        return new self(sprintf('%s: %s', $path, $reason));
    }
}
