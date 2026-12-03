<?php

declare(strict_types=1);

namespace Jensderond\PhpstanCraftcms\Collector;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\FileNode;

/**
 * Collects a marker for every analysed file.
 *
 * PHPStan only runs rules on CollectedDataNode when some collector collected
 * something. The Twig template rules need to run on every analysis, also when
 * the analysed code has no controllers, so this makes sure there is data.
 *
 * @implements Collector<FileNode, true>
 */
final class AnalysedFileCollector implements Collector
{
    public function getNodeType(): string
    {
        return FileNode::class;
    }

    public function processNode(Node $node, Scope $scope): bool
    {
        return true;
    }
}
