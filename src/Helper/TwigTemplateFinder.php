<?php

declare(strict_types=1);

namespace Jensderond\PhpstanCraftcms\Helper;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Lists the Twig templates under a set of directories.
 */
final class TwigTemplateFinder
{
    /**
     * @param  list<string>  $directories
     * @return list<string> Real paths of every `.twig` file, directories that do not exist skipped,
     *                      each file once also when directories overlap or are listed twice
     */
    public static function find(array $directories): array
    {
        $files = [];

        foreach ($directories as $directory) {
            if (! is_dir($directory)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory),
            );

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if ($file->getExtension() !== 'twig') {
                    continue;
                }

                $realPath = $file->getRealPath();

                if ($realPath !== false) {
                    $files[$realPath] = $realPath;
                }
            }
        }

        return array_values($files);
    }
}
