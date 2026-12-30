<?php

declare(strict_types=1);

namespace Jul6Art\CoreBundle\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * AssetMapper compiles every file of the directory this bundle declares to it (3.18), and resolves an import by the
 * exact name of the file: `../i18n/registry`, which webpack completes, stopped the whole `asset-map:compile`.
 */
#[CoversNothing]
final class AssetImportsSourceTest extends TestCase
{
    public function testARelativeImportNamesItsFileWithItsExtension(): void
    {
        $assets = \dirname(__DIR__, 2).'/assets';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($assets, \FilesystemIterator::SKIP_DOTS));
        $imports = 0;

        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if ('js' !== $file->getExtension()) {
                continue;
            }
            preg_match_all("/^(?:import|export)\\b[^;]*?from '(\\.[^']+)'/m", (string) file_get_contents($file->getPathname()), $matches);
            foreach ($matches[1] as $import) {
                ++$imports;
                self::assertFileExists($file->getPath().'/'.$import, $file->getFilename());
            }
        }

        self::assertGreaterThan(0, $imports, 'The guard reads nothing: its pattern no longer matches.');
    }
}
