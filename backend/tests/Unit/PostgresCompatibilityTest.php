<?php

declare(strict_types=1);

namespace tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * SEDERG_PAY targets PostgreSQL 17. MySQL-only SQL syntax must not leak into
 * runtime code or migrations; the only exception is the schema translator
 * that intentionally maps MySQL tokens to PostgreSQL during migrations.
 */
final class PostgresCompatibilityTest extends TestCase
{
    /** @var list<string> */
    private const MYSQL_ONLY_PATTERNS = [
        '/\bUTC_TIMESTAMP\s*\(/i',
        '/\bON\s+DUPLICATE\s+KEY\s+UPDATE\b/i',
        '/\bLAST_INSERT_ID\s*\(/i',
        '/\bGROUP_CONCAT\s*\(/i',
        '/\bDATE_FORMAT\s*\(/i',
        '/\bIFNULL\s*\(/i',
        '/\bNOW\s*\(\s*\)/i',
        '/\bCURDATE\s*\(/i',
        '/\bUNIX_TIMESTAMP\s*\(/i',
        '/\bLIMIT\s+\d+\s*,\s*\d+/i',
    ];

    public function testRuntimeCodeAndMigrationsUsePostgresSqlOnly(): void
    {
        $backend = dirname(__DIR__, 2);
        $directories = ['src', 'controllers', 'commands', 'migrations'];
        $violations = [];

        foreach ($directories as $directory) {
            $path = $backend . DIRECTORY_SEPARATOR . $directory;
            if (!is_dir($path)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS)
            );
            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                if ($file->getFilename() === 'TidbPgSchema.php') {
                    continue;
                }
                $contents = file_get_contents($file->getPathname());
                if ($contents === false) {
                    continue;
                }
                foreach (self::MYSQL_ONLY_PATTERNS as $pattern) {
                    if (preg_match($pattern, $contents) === 1) {
                        $relative = substr($file->getPathname(), strlen($backend) + 1);
                        $violations[] = $relative . ' matches ' . $pattern;
                    }
                }
            }
        }

        self::assertSame([], $violations, "MySQL-only SQL found in PostgreSQL codebase:\n" . implode("\n", $violations));
    }
}
